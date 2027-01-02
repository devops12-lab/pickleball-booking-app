<?php

namespace App\Support\Compat;

use Closure;

/**
 * Answers already worked out while one list of sessions is prepared. Sessions on
 * a list often share a host or venue, so each question is asked once. Make a new
 * one for each list and never keep it, so a change is seen by the next request.
 */
final class SessionListMemo
{
    /** @var array<string, mixed> */
    private array $answers = [];

    /**
     * @template T
     *
     * @param  Closure(): T  $answer
     * @return T
     */
    public function once(string $question, Closure $answer): mixed
    {
        if (! array_key_exists($question, $this->answers)) {
            $this->answers[$question] = $answer();
        }

        return $this->answers[$question];
    }
}
