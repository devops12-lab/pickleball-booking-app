<?php

namespace App\Support\OpenPlay;

use App\Models\MatchResultAudit;
use BackedEnum;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Provides state-machine guard validation and audit logging for Open Play models.
 *
 * Models using this trait must define a `stateColumn()` method returning the column name
 * and a `stateEnumClass()` method returning the enum FQCN.
 */
trait HasStateMachine
{
    /**
     * Transition the model to a new state with guard validation.
     *
     * @throws InvalidArgumentException When the transition is not allowed.
     */
    public function transitionTo(BackedEnum $newState, ?int $actorId = null, ?string $notes = null): void
    {
        $column = $this->stateColumn();
        $currentValue = $this->getAttribute($column);
        $enumClass = $this->stateEnumClass();

        $currentState = $currentValue instanceof BackedEnum
            ? $currentValue
            : $enumClass::from($currentValue);

        if ($currentState === $newState) {
            // Persist the state when it was derived from legacy columns only,
            // so queries on the state column can see the participant.
            if ($this->getRawOriginal($column) !== $newState->value) {
                $this->setAttribute($column, $newState);
                $this->save();
            }

            return;
        }

        if (! $currentState->canTransitionTo($newState)) {
            throw new InvalidArgumentException(
                "Cannot transition {$column} from '{$currentState->value}' to '{$newState->value}' on "
                .static::class." #{$this->getKey()}."
            );
        }

        $previousState = $currentState->value;

        $this->setAttribute($column, $newState);
        $this->syncLegacyColumns($newState);
        $this->save();

        $this->recordStateTransitionAudit($previousState, $newState->value, $actorId, $notes);
    }

    /**
     * Move the model to a new state by walking through every allowed
     * intermediate transition. Use when callers cannot assume the current
     * state is the immediate predecessor of the target state.
     *
     * @throws InvalidArgumentException When no valid path exists.
     */
    public function transitionThroughTo(BackedEnum $newState, ?int $actorId = null, ?string $notes = null): void
    {
        $column = $this->stateColumn();
        $currentValue = $this->getAttribute($column);
        $enumClass = $this->stateEnumClass();

        $currentState = $currentValue instanceof BackedEnum
            ? $currentValue
            : $enumClass::from($currentValue);

        if ($currentState === $newState) {
            return;
        }

        $path = $this->stateTransitionPath($currentState, $newState);

        if ($path === null) {
            throw new InvalidArgumentException(
                "Cannot transition {$column} from '{$currentState->value}' to '{$newState->value}' on "
                .static::class." #{$this->getKey()}."
            );
        }

        $lastIndex = count($path) - 1;

        foreach ($path as $index => $state) {
            $this->transitionTo($state, $actorId, $index === $lastIndex ? $notes : null);
        }
    }

    /**
     * Find the shortest sequence of allowed transitions between two states.
     *
     * @return list<BackedEnum>|null States to enter, excluding the start state.
     */
    private function stateTransitionPath(BackedEnum $from, BackedEnum $to): ?array
    {
        $queue = [[$from]];
        $seen = [$from->value => true];

        while ($queue !== []) {
            $path = array_shift($queue);
            $node = $path[count($path) - 1];

            foreach ($node->allowedTransitions() as $next) {
                if (isset($seen[$next->value])) {
                    continue;
                }

                $nextPath = [...$path, $next];

                if ($next === $to) {
                    return array_slice($nextPath, 1);
                }

                $seen[$next->value] = true;
                $queue[] = $nextPath;
            }
        }

        return null;
    }

    /**
     * Sync legacy columns when transitioning state.
     * Override in models that maintain backward-compatible columns.
     */
    protected function syncLegacyColumns(BackedEnum $newState): void
    {
        // Default no-op. Models override as needed.
    }

    /**
     * Record an audit trail entry for the state transition.
     */
    protected function recordStateTransitionAudit(
        string $previousState,
        string $newState,
        ?int $actorId,
        ?string $notes,
    ): void {
        // The audit trail is secondary: a failed insert must not roll back the
        // state change or the transaction that contains it.
        try {
            MatchResultAudit::query()->create([
                'entity_type' => $this->auditEntityType(),
                'entity_id' => $this->getKey(),
                'actor_id' => $actorId,
                'action' => 'state_transition',
                'previous_state' => ['state' => $previousState],
                'new_state' => ['state' => $newState],
                'notes' => $notes,
            ]);
        } catch (Throwable $e) {
            Log::warning('State transition audit could not be recorded', [
                'model' => static::class,
                'id' => $this->getKey(),
                'from' => $previousState,
                'to' => $newState,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The entity type identifier for audit records.
     */
    protected function auditEntityType(): string
    {
        return str_replace('\\', '_', strtolower(class_basename(static::class)));
    }

    /**
     * The database column holding the state value.
     */
    abstract protected function stateColumn(): string;

    /**
     * The backed enum class used for state values.
     *
     * @return class-string<BackedEnum>
     */
    abstract protected function stateEnumClass(): string;
}
