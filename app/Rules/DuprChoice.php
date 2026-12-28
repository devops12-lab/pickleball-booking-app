<?php

namespace App\Rules;

use App\Services\OpenPlay\DuprService;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/** An event can be DUPR-rated only while DUPR is connected, and only when its results count. */
class DuprChoice implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    /** @param  array<string, mixed>  $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        if (! DuprService::isAvailable()) {
            $fail("DUPR isn't connected to CourtFlex yet, so results can't be sent there.");
        } elseif (array_key_exists('is_ranked', $this->data) && ! filter_var($this->data['is_ranked'], FILTER_VALIDATE_BOOLEAN)) {
            $fail('Casual results are never sent to DUPR. Count results toward rankings first.');
        }
    }
}
