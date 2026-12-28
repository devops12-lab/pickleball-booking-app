<?php

namespace App\Support\OpenPlay;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Throwable;

/**
 * A model was asked to move to a state it can't reach from where it is.
 * The message holds internal names, so it is for logs and not for users.
 * Users see userMessage() instead.
 */
class InvalidStateTransitionException extends InvalidArgumentException
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?string $subject = null,
        private readonly ?string $currentState = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function between(Model $model, string $column, BackedEnum $from, BackedEnum $to): self
    {
        return new self(
            "Cannot transition {$column} from '{$from->value}' to '{$to->value}' on "
            .$model::class." #{$model->getKey()}.",
            subject: class_basename($model),
            currentState: (string) $from->value,
        );
    }

    /**
     * What stopped the change, in plain words.
     */
    public function userMessage(): string
    {
        return match ($this->subject.':'.$this->currentState) {
            'OpenPlayMatch:completed' => 'This match has already ended.',
            'OpenPlayMatch:cancelled', 'OpenPlayMatch:voided' => 'This match was cancelled.',
            'OpenPlayMatch:in_progress' => 'This match is already being played.',
            'OpenPlayMatch:awaiting_confirmation' => 'This match is over and waiting for its result to be confirmed.',
            'OpenPlaySession:completed', 'OpenPlaySession:completing' => 'This session has already ended.',
            'OpenPlaySession:cancelled' => 'This session was cancelled.',
            'OpenPlayParticipant:withdrawn', 'OpenPlayParticipant:checked_out' => 'This player has already left the session.',
            'OpenPlayParticipant:playing', 'OpenPlayParticipant:on_court' => 'This player is in a match right now. Finish that match first.',
            'OpenPlayParticipant:waitlisted' => 'This player is still on the waitlist.',
            'OpenPlayParticipant:registered' => "This player hasn't checked in yet.",
            'OpenPlayCourtAllocation:maintenance' => 'This court is closed for maintenance.',
            'OpenPlayCourtAllocation:in_play' => 'A match is being played on this court. Finish it first.',
            default => "That step isn't available right now. Refresh to see the latest status, then try again.",
        };
    }
}
