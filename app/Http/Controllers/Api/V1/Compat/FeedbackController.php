<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Feedback;
use App\Models\FeedbackAttachment;
use App\Models\User;
use App\Services\FeedbackService;
use App\Support\Compat\FeedbackView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Feedback for the people who send it: players, owners, staff and
 * organizers. Each person sees only their own, without Admin notes.
 */
class FeedbackController extends Controller
{
    use ApiResponse;

    private const PAGE_SIZE = 20;

    private const MAX_SCREENSHOTS = 3;

    public function __construct(private FeedbackService $feedback) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $rows = Feedback::query()
            ->with(['attachments', 'statusChanges'])
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->paginate(self::PAGE_SIZE);

        return $this->successResponse(
            data: collect($rows->items())->map(fn (Feedback $row): array => FeedbackView::mine($row))->all(),
            meta: [
                'page' => $rows->currentPage(),
                'pages' => $rows->lastPage(),
                'total' => $rows->total(),
                'roles' => FeedbackService::rolesOf($user),
            ],
        );
    }

    public function show(Request $request, string $feedback): JsonResponse
    {
        $row = ctype_digit($feedback)
            ? Feedback::query()->where('user_id', $request->user()->id)->find($feedback)
            : null;

        return $row === null
            ? $this->errorResponse("This feedback isn't available.", code: Response::HTTP_NOT_FOUND)
            : $this->successResponse(data: FeedbackView::mine($row));
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $roles = FeedbackService::rolesOf($user);

        if ($roles === []) {
            return $this->errorResponse('Feedback is for players, venue owners, staff and organizers.', code: Response::HTTP_FORBIDDEN);
        }

        $input = $request->validate([
            'category' => ['required', Rule::in(Feedback::CATEGORIES)],
            'subject' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:5000'],
            'rating' => ['nullable', 'integer', 'between:1,5'],
            'as' => ['nullable', Rule::in(Feedback::ROLES)],
            'module_reference' => ['nullable', 'string', 'max:200'],
            'app_version' => ['nullable', 'string', 'max:40'],
            'platform' => ['nullable', Rule::in(Feedback::PLATFORMS)],
            'screenshots' => ['nullable', 'array', 'max:'.self::MAX_SCREENSHOTS],
            'screenshots.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
        ], [
            'category.required' => 'Pick what this is about.',
            'subject.required' => 'Add a short subject.',
            'subject.max' => 'Keep the subject under 150 characters.',
            'message.required' => 'Tell us what happened or what you would like.',
            'message.max' => 'Keep it under 5,000 characters.',
            'rating.between' => 'Rate from 1 to 5 stars.',
            'screenshots.max' => 'Add up to '.self::MAX_SCREENSHOTS.' screenshots.',
            'screenshots.*.image' => 'Screenshots must be JPG, PNG or WebP images.',
            'screenshots.*.mimes' => 'Screenshots must be JPG, PNG or WebP images.',
            'screenshots.*.max' => 'Keep each screenshot under 5 MB.',
            'screenshots.*.dimensions' => 'One of the screenshots is too large.',
        ]);

        $role = $input['as'] ?? $roles[0];

        if (! in_array($role, $roles, true)) {
            throw ValidationException::withMessages(['as' => "Your account isn't a {$role}."]);
        }

        $feedback = $this->feedback->submit($user, [
            'submitter_role' => $role,
            'category' => $input['category'],
            'subject' => $this->clean($input['subject'], 'subject'),
            'message' => $this->clean($input['message'], 'message'),
            'rating' => $input['rating'] ?? null,
            'module_reference' => isset($input['module_reference']) ? trim($input['module_reference']) : null,
            'app_version' => $input['app_version'] ?? null,
            'platform' => $input['platform'] ?? null,
        ], array_values($request->file('screenshots', [])));

        return $this->successResponse(
            data: FeedbackView::mine($feedback->refresh()),
            message: "Thanks. We've received your feedback.",
            code: Response::HTTP_CREATED,
        );
    }

    /**
     * A screenshot, for the person who sent it or an Admin. Never cached by
     * browsers, proxies or the app's offline store.
     */
    public function attachment(Request $request, string $attachment): StreamedResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $file = ctype_digit($attachment) ? FeedbackAttachment::query()->with('feedback')->find($attachment) : null;
        $isAllowed = $file !== null
            && ($user->isAdmin() || (int) $file->feedback?->user_id === (int) $user->id);

        if (! $isAllowed || ! Storage::disk(FeedbackAttachment::DISK)->exists($file->path)) {
            return $this->errorResponse("This screenshot isn't available.", code: Response::HTTP_NOT_FOUND);
        }

        return Storage::disk(FeedbackAttachment::DISK)->response($file->path, 'screenshot', [
            'Content-Type' => $file->mime,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="screenshot"',
        ]);
    }

    private function clean(string $text, string $field): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/[^\P{C}\n]/u', '', $text);
        $text = trim((string) preg_replace("/\n{3,}/", "\n\n", $text));

        if ($text === '') {
            throw ValidationException::withMessages([$field => 'Write something first.']);
        }

        return $text;
    }
}
