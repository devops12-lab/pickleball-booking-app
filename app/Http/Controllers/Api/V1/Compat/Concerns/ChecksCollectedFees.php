<?php

namespace App\Http\Controllers\Api\V1\Compat\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The checks on money a host collected on site, shared by sessions and
 * tournaments. The using class must also use `ApiResponse`.
 */
trait ChecksCollectedFees
{
    private function paymentError(Request $request, float $owed, string $nothingOwed): ?JsonResponse
    {
        if ($owed <= 0.004) {
            return $this->errorResponse(message: $nothingOwed, code: Response::HTTP_CONFLICT);
        }

        $errors = [];
        $amount = $request->input('amount');

        if (! is_numeric($amount) || (float) $amount <= 0) {
            $errors['amount'][] = 'Enter the amount you collected.';
        } elseif ((float) $amount > round($owed, 2)) {
            $errors['amount'][] = 'Only ₱'.number_format($owed, 2).' is owed.';
        }

        if (! in_array((string) $request->input('method'), ['cash', 'gcash_at_venue', 'maya_at_venue', 'card_at_venue', 'other'], true)) {
            $errors['method'][] = 'Choose how they paid.';
        }

        if ($errors !== []) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: $errors,
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        return null;
    }
}
