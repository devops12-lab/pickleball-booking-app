<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Api\V1\Compat\Concerns\AuthorizesPlatformAdmin;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\LegalDocument;
use App\Services\Legal\LegalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Super Admin management of the privacy policy and terms: draft, edit,
 * publish versions, and inspect the acceptance history. Drafts are editable;
 * published versions are immutable history.
 */
class AdminLegalController extends Controller
{
    use ApiResponse, AuthorizesPlatformAdmin;

    public function __construct(private readonly LegalService $legal) {}

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        $type = trim((string) $request->query('type', ''));

        if ($type !== '' && ! in_array($type, LegalDocument::TYPES, true)) {
            return $this->validationError(['type' => ['Choose a document type.']]);
        }

        $rows = LegalDocument::query()
            ->withCount('acceptances')
            ->when($type !== '', fn ($query) => $query->where('type', $type))
            ->orderBy('type')
            ->orderByDesc('version')
            ->get()
            ->map(fn (LegalDocument $document): array => $this->row($document, full: false))
            ->all();

        return $this->successResponse(data: $rows);
    }

    public function show(LegalDocument $document): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        return $this->successResponse(data: $this->row($document->loadCount('acceptances'), full: true));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        $type = trim((string) $request->input('type', ''));

        if (! in_array($type, LegalDocument::TYPES, true)) {
            return $this->validationError(['type' => ['Choose a document type.']]);
        }

        $validated = $this->validateBody($request);

        // A new document starts at the version after the latest one of its type.
        $nextVersion = (int) LegalDocument::query()->where('type', $type)->max('version') + 1;

        $document = LegalDocument::create([
            'type' => $type,
            'version' => $nextVersion,
            'title' => $validated['title'],
            'content' => $this->legal->sanitize($validated['content']),
            'status' => 'draft',
            'created_by' => $request->user()->id,
        ]);

        return $this->successResponse(
            data: $this->row($document, full: true),
            message: 'Draft created.',
            code: Response::HTTP_CREATED,
        );
    }

    public function update(Request $request, LegalDocument $document): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        if ($document->status === 'published') {
            return $this->errorResponse(
                message: 'Published versions are history. Create a new version instead.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $validated = $this->validateBody($request);

        $document->update([
            'title' => $validated['title'],
            'content' => $this->legal->sanitize($validated['content']),
        ]);

        return $this->successResponse(data: $this->row($document->refresh(), full: true), message: 'Draft updated.');
    }

    public function publish(Request $request, LegalDocument $document): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        if ($document->status === 'published') {
            return $this->errorResponse(
                message: 'This version is already published.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $effective = trim((string) $request->input('effective_at', ''));

        if ($effective !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $effective) !== 1) {
            return $this->validationError(['effective_at' => ['Use YYYY-MM-DD.']]);
        }

        $published = $this->legal->publish($document, $effective !== '' ? $effective : null);

        return $this->successResponse(
            data: $this->row($published, full: true),
            message: 'Version '.$published->version.' published.',
        );
    }

    public function acceptances(Request $request, LegalDocument $document): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        $rows = $document->acceptances()
            ->with('user:id,name,email')
            ->orderByDesc('accepted_at')
            ->limit(200)
            ->get()
            ->map(fn ($acceptance): array => [
                'user' => [
                    'id' => (string) $acceptance->user_id,
                    'name' => (string) ($acceptance->user?->name ?? 'Deleted'),
                    'email' => (string) ($acceptance->user?->email ?? ''),
                ],
                'context' => $acceptance->context,
                'accepted_at' => $acceptance->accepted_at->toISOString(),
            ])
            ->all();

        return $this->successResponse(data: $rows);
    }

    /**
     * @return array{title: string, content: string}
     */
    private function validateBody(Request $request): array
    {
        $title = trim((string) $request->input('title', ''));
        $content = (string) $request->input('content', '');
        $errors = [];

        if (mb_strlen($title) < 3 || mb_strlen($title) > 200) {
            $errors['title'] = ['Give the document a title.'];
        }

        if (mb_strlen(strip_tags($content)) < 50) {
            $errors['content'] = ['The document body is too short.'];
        }

        if (mb_strlen($content) > 500_000) {
            $errors['content'] = ['Keep the document under 500 KB.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['title' => $title, 'content' => $content];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(LegalDocument $document, bool $full): array
    {
        $row = [
            'id' => (string) $document->id,
            'type' => $document->type,
            'version' => $document->version,
            'title' => $document->title,
            'status' => $document->status,
            'effective_at' => $document->effective_at?->toDateString(),
            'published_at' => $document->published_at?->toISOString(),
            'acceptance_count' => (int) ($document->acceptances_count ?? 0),
            'created_at' => $document->created_at?->toISOString(),
        ];

        if ($full) {
            $row['content'] = $document->content;
        }

        return $row;
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function validationError(array $errors): JsonResponse
    {
        return $this->errorResponse(
            message: 'The given data was invalid.',
            errors: $errors,
            code: Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
