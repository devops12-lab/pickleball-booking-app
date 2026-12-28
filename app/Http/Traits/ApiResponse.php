<?php

namespace App\Http\Traits;

use App\Support\PlainErrorMessage;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

trait ApiResponse
{
    /**
     * Send a standardized success JSON response.
     */
    public function successResponse(
        mixed $data = [],
        string $message = 'Operation completed successfully.',
        int $code = Response::HTTP_OK,
        mixed $meta = null
    ): JsonResponse {
        $response = [
            'success' => true,
            'message' => $message,
            'data' => $data,
        ];

        if ($meta !== null) {
            $response['meta'] = $meta;
        }

        return response()->json($response, $code);
    }

    /**
     * Send a standardized error JSON response.
     */
    public function errorResponse(
        string $message = 'Unable to complete the request.',
        mixed $errors = [],
        int $code = Response::HTTP_BAD_REQUEST
    ): JsonResponse {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => $errors,
        ], $code);
    }

    /**
     * Explain a caught exception to the user. Anything our own code did not
     * write for people, such as a database error, is rethrown so it gets
     * logged and answered with a plain message.
     */
    protected function exceptionResponse(Throwable $exception, int $code, mixed $errors = []): JsonResponse
    {
        $message = PlainErrorMessage::fromApp($exception);

        if ($message === null) {
            throw $exception;
        }

        return $this->errorResponse($message, $errors, $code);
    }
}
