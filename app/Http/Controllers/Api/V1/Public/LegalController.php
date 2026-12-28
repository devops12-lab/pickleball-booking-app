<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\LegalDocument;
use App\Services\Legal\LegalService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Published legal documents for the public pages: no auth, no drafts, no
 * admin metadata — just what the reader needs.
 */
class LegalController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly LegalService $legal) {}

    public function show(string $type): JsonResponse
    {
        if (! in_array($type, LegalDocument::TYPES, true)) {
            return $this->errorResponse(
                message: 'Unknown legal document.',
                code: Response::HTTP_NOT_FOUND,
            );
        }

        $document = $this->legal->published($type);

        if ($document === null) {
            return $this->errorResponse(
                message: 'This document has not been published yet.',
                code: Response::HTTP_NOT_FOUND,
            );
        }

        return $this->successResponse(data: [
            'type' => $document->type,
            'version' => $document->version,
            'title' => $document->title,
            'content' => $document->content,
            'effective_at' => $document->effective_at?->toDateString(),
            'published_at' => $document->published_at?->toISOString(),
        ]);
    }
}
