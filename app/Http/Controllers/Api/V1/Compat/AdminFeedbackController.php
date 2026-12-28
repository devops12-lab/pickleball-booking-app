<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Http\Controllers\Api\V1\Compat\Concerns\AuthorizesPlatformAdmin;
use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\Feedback;
use App\Models\User;
use App\Services\FeedbackService;
use App\Support\Compat\FeedbackView;
use App\Support\Compat\NotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Admin's feedback inbox: totals, search and filters, priority,
 * assignment, private notes and the status workflow.
 */
class AdminFeedbackController extends Controller
{
    use ApiResponse, AuthorizesPlatformAdmin;

    private const PAGE_SIZE = 20;

    public function __construct(private FeedbackService $feedback) {}

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(Feedback::STATUSES)],
            'category' => ['nullable', Rule::in(Feedback::CATEGORIES)],
            'priority' => ['nullable', Rule::in(Feedback::PRIORITIES)],
            'role' => ['nullable', Rule::in(Feedback::ROLES)],
            'rating' => ['nullable', 'integer', 'between:1,5'],
            'assigned' => ['nullable', 'in:me,none'],
            'archived' => ['nullable', 'in:only,include'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
        ], ['to.after_or_equal' => 'End the range on or after its start.']);

        $rows = $this->filtered($input, (int) $request->user()->id)
            ->with(['user', 'assignee'])
            ->withCount('attachments')
            ->orderByDesc('id')
            ->paginate(self::PAGE_SIZE, ['*'], 'page', (int) ($input['page'] ?? 1));

        return $this->successResponse(
            data: collect($rows->items())->map(fn (Feedback $row): array => FeedbackView::row($row))->all(),
            meta: ['page' => $rows->currentPage(), 'pages' => $rows->lastPage(), 'total' => $rows->total()],
        );
    }

    /** Totals for the top of the inbox. Archived feedback is left out. */
    public function summary(): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        $open = Feedback::query()->whereNull('archived_at');
        $byStatus = (clone $open)->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $byCategory = (clone $open)->toBase()->selectRaw('category, count(*) as total')->groupBy('category')->pluck('total', 'category');

        return $this->successResponse(data: [
            'total' => (int) $byStatus->sum(),
            'by_status' => collect(Feedback::STATUSES)->mapWithKeys(fn (string $status): array => [$status => (int) ($byStatus[$status] ?? 0)])->all(),
            'by_category' => collect(Feedback::CATEGORIES)->mapWithKeys(fn (string $category): array => [$category => (int) ($byCategory[$category] ?? 0)])->all(),
            'average_rating' => ($average = (clone $open)->whereNotNull('rating')->avg('rating')) === null ? null : round((float) $average, 1),
            'rated' => (clone $open)->whereNotNull('rating')->count(),
        ]);
    }

    public function show(string $feedback): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        $row = ctype_digit($feedback) ? Feedback::query()->find($feedback) : null;

        return $row === null ? $this->missing() : $this->successResponse(data: FeedbackView::detail($row));
    }

    public function update(Request $request, string $feedback): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        $row = ctype_digit($feedback) ? Feedback::query()->find($feedback) : null;

        if ($row === null) {
            return $this->missing();
        }

        $input = $request->validate([
            'status' => ['sometimes', Rule::in(Feedback::STATUSES)],
            'priority' => ['sometimes', Rule::in(Feedback::PRIORITIES)],
            'assigned_to' => ['sometimes', 'nullable', 'integer'],
            'archived' => ['sometimes', 'boolean'],
        ]);

        // Feedback is assigned to Admins only.
        if (($input['assigned_to'] ?? null) !== null && ! in_array((int) $input['assigned_to'], NotificationService::systemAdmins(), true)) {
            return $this->validationError(['assigned_to' => ['Assign it to an Admin.']]);
        }

        $saved = $this->feedback->update($row, $request->user(), $input);

        return $this->successResponse(data: FeedbackView::detail($saved), message: 'Feedback saved.');
    }

    public function addNote(Request $request, string $feedback): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        $row = ctype_digit($feedback) ? Feedback::query()->find($feedback) : null;

        if ($row === null) {
            return $this->missing();
        }

        $input = $request->validate(['body' => ['required', 'string', 'max:2000']], [
            'body.required' => 'Write the note first.',
            'body.max' => 'Keep the note under 2,000 characters.',
        ]);
        $this->feedback->addNote($row, $request->user(), trim($input['body']));

        return $this->successResponse(data: FeedbackView::detail($row->refresh()), message: 'Note added.', code: Response::HTTP_CREATED);
    }

    /** Admins feedback can be assigned to. */
    public function assignees(): JsonResponse
    {
        if ($denied = $this->denyUnlessPlatformAdmin()) {
            return $denied;
        }

        return $this->successResponse(data: User::query()
            ->whereIn('id', NotificationService::systemAdmins())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (User $user): array => ['id' => (string) $user->id, 'name' => (string) $user->name])
            ->all());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return Builder<Feedback>
     */
    private function filtered(array $input, int $adminId): Builder
    {
        $search = mb_strtolower(trim((string) ($input['q'] ?? '')));

        return Feedback::query()
            ->when($search !== '', fn (Builder $q): Builder => $q->where(fn (Builder $match): Builder => $match
                ->whereRaw('LOWER(subject) LIKE ?', ['%'.$search.'%'])
                ->orWhereRaw('LOWER(message) LIKE ?', ['%'.$search.'%'])
                ->orWhereHas('user', fn (Builder $user): Builder => $user
                    ->whereRaw('LOWER(name) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(email) LIKE ?', ['%'.$search.'%']))))
            ->when($input['status'] ?? null, fn (Builder $q, string $value): Builder => $q->where('status', $value))
            ->when($input['category'] ?? null, fn (Builder $q, string $value): Builder => $q->where('category', $value))
            ->when($input['priority'] ?? null, fn (Builder $q, string $value): Builder => $q->where('priority', $value))
            ->when($input['role'] ?? null, fn (Builder $q, string $value): Builder => $q->where('submitter_role', $value))
            ->when($input['rating'] ?? null, fn (Builder $q, mixed $value): Builder => $q->where('rating', (int) $value))
            ->when(($input['assigned'] ?? null) === 'me', fn (Builder $q): Builder => $q->where('assigned_to', $adminId))
            ->when(($input['assigned'] ?? null) === 'none', fn (Builder $q): Builder => $q->whereNull('assigned_to'))
            ->when($input['from'] ?? null, fn (Builder $q, string $value): Builder => $q->where('created_at', '>=', $this->manilaDay($value)))
            ->when($input['to'] ?? null, fn (Builder $q, string $value): Builder => $q->where('created_at', '<', $this->manilaDay($value)->addDay()))
            ->when(
                $input['archived'] ?? null,
                fn (Builder $q, string $value): Builder => $value === 'only' ? $q->whereNotNull('archived_at') : $q,
                fn (Builder $q): Builder => $q->whereNull('archived_at'),
            );
    }

    /** The start of a Manila day, in the time the database stores. */
    private function manilaDay(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, 'Asia/Manila')->startOfDay()->setTimezone(config('app.timezone'));
    }

    private function missing(): JsonResponse
    {
        return $this->errorResponse("This feedback doesn't exist.", code: Response::HTTP_NOT_FOUND);
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function validationError(array $errors): JsonResponse
    {
        return $this->errorResponse('The given data was invalid.', errors: $errors, code: Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
