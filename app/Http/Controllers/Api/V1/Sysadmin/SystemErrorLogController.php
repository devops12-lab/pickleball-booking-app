<?php

namespace App\Http\Controllers\Api\V1\Sysadmin;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\ErrorLog;
use App\Services\ErrorLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SystemErrorLogController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly ErrorLogService $errors) {}

    /**
     * Paginated error list with source/level/search/time filters plus a
     * header summary used by the panel.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 25), 1), 100);
        $filters = $request->only(['source', 'level', 'search', 'from', 'to']);

        $query = ErrorLog::query()
            ->with('user:id,name,email')
            ->latest('occurred_at')
            ->latest('id');

        $this->errors->applyFilters($query, $filters);

        $logs = $query->paginate($perPage);

        return $this->successResponse(
            data: [
                'items' => collect($logs->items())->map(fn (ErrorLog $log): array => [
                    'id' => $log->id,
                    'public_id' => $log->public_id,
                    'source' => $log->source,
                    'level' => $log->level,
                    'message' => $log->message,
                    'exception_class' => $log->exception_class,
                    'file' => $log->file,
                    'line' => $log->line,
                    'url' => $log->url,
                    'user' => $log->user?->only(['id', 'name', 'email']),
                    'occurred_at' => $log->occurred_at?->toISOString(),
                ])->all(),
                'pagination' => [
                    'current_page' => $logs->currentPage(),
                    'last_page' => $logs->lastPage(),
                    'per_page' => $logs->perPage(),
                    'total' => $logs->total(),
                ],
                'stats' => $this->errors->stats(),
            ],
            message: 'Error logs retrieved.'
        );
    }

    /**
     * Full detail of one error, including the (redacted) stack trace.
     */
    public function show(ErrorLog $errorLog): JsonResponse
    {
        $errorLog->load('user:id,name,email');

        return $this->successResponse(
            data: $this->detailPayload($errorLog),
            message: 'Error log retrieved.'
        );
    }

    /**
     * Delete a single error entry.
     */
    public function destroy(ErrorLog $errorLog): JsonResponse
    {
        $errorLog->delete();

        return $this->successResponse(
            data: ['deleted' => true],
            message: "Error {$errorLog->public_id} deleted."
        );
    }

    /**
     * Clear (bulk delete) error entries matching the current filters.
     * Without filters this clears everything, so it requires the
     * explicit `confirm` flag as a seatbelt.
     */
    public function clear(Request $request): JsonResponse
    {
        $request->validate([
            'source' => ['sometimes', 'in:backend,frontend'],
            'level' => ['sometimes', 'string', 'max:20'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'confirm' => ['accepted'],
        ]);

        $filters = $request->only(['source', 'level', 'from', 'to']);
        $deleted = $this->errors->clear($filters);

        return $this->successResponse(
            data: ['deleted_count' => $deleted],
            message: $deleted === 0
                ? 'No error entries matched the clear filters.'
                : sprintf('Cleared %d error entr%s.', $deleted, $deleted === 1 ? 'y' : 'ies')
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function detailPayload(ErrorLog $log): array
    {
        return [
            'id' => $log->id,
            'public_id' => $log->public_id,
            'source' => $log->source,
            'level' => $log->level,
            'message' => $log->message,
            'exception_class' => $log->exception_class,
            'file' => $log->file,
            'line' => $log->line,
            'stack_trace' => $log->stack_trace,
            'url' => $log->url,
            'http_method' => $log->http_method,
            'ip_address' => $log->ip_address,
            'user_agent' => $log->user_agent,
            'user' => $log->user?->only(['id', 'name', 'email']),
            'request_id' => $log->request_id,
            'context' => $log->context,
            'occurred_at' => $log->occurred_at?->toISOString(),
            'created_at' => $log->created_at?->toISOString(),
        ];
    }
}
