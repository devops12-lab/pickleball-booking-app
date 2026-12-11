<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Services\ErrorLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ingestion endpoint for error reports coming from the CourtFlex frontend
 * apps (window.onerror, unhandledrejection, and React error boundaries).
 * Public so errors on a fresh page load still get captured; heavily
 * throttled so a crashing client cannot flood the error store.
 */
class ErrorReportController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly ErrorLogService $errors) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'level' => ['sometimes', 'string', 'max:20'],
            'exception_class' => ['sometimes', 'nullable', 'string', 'max:255'],
            'file' => ['sometimes', 'nullable', 'string', 'max:500'],
            'line' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'stack' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'url' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'request_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'context' => ['sometimes', 'nullable', 'array', 'max:25'],
        ]);

        $log = $this->errors->captureFrontend($validated, $request);

        return $this->successResponse(
            data: ['public_id' => $log?->public_id],
            message: 'Error report received.',
            code: Response::HTTP_CREATED,
        );
    }
}
