<?php

namespace App\Models\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A name for the record's page address, so links don't show its number.
 *
 * It is set once, when the record is made, and stays the same when the record is
 * renamed, so shared links keep working. The number still opens every page. An
 * address is not a secret: every route checks who may see the record.
 */
trait HasPublicAddress
{
    /** The page's place in the player app, such as "/sessions". */
    abstract public static function publicSection(): string;

    /** The column that holds the address. */
    abstract public static function publicAddressColumn(): string;

    /** An address nobody has. Never only digits, because those are read as a number. */
    abstract public function newPublicAddress(): string;

    protected static function bootHasPublicAddress(): void
    {
        static::creating(function (Model $record): void {
            if (blank($record->getAttributes()[static::publicAddressColumn()] ?? null)) {
                $record->setAttribute(static::publicAddressColumn(), $record->newPublicAddress());
            }
        });
    }

    /** The address, or the number for a record that has none yet. */
    public function publicAddress(): string
    {
        return (string) (($this->getAttributes()[static::publicAddressColumn()] ?? null) ?: $this->getKey());
    }

    public function publicPath(): string
    {
        return static::publicSection().'/'.$this->publicAddress();
    }

    /** The page of a record when only its number is at hand. */
    public static function publicPathFor(int|string|null $id): string
    {
        $record = $id === null ? null : static::query()
            ->withoutGlobalScopes()
            ->select([(new static)->getKeyName(), static::publicAddressColumn()])
            ->find($id);

        return $record?->publicPath() ?? static::publicSection().'/'.$id;
    }

    /**
     * Find a record by its address or its number.
     */
    public static function findByAddress(string $address): ?static
    {
        return static::query()
            ->where(ctype_digit($address) ? (new static)->getKeyName() : static::publicAddressColumn(), $address)
            ->first();
    }

    /**
     * Resolve the route binding by either numeric ID or public address.
     */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        $field ??= ctype_digit((string) $value) ? $this->getRouteKeyName() : static::publicAddressColumn();

        return $this->resolveRouteBindingQuery($this, $value, $field)->first();
    }

    protected static function randomAddress(string $prefix): string
    {
        return $prefix.'-'.Str::lower(Str::random(12));
    }

    /** Readable words and a short random end, as in "friday-dinks-x7k9qp". */
    protected static function namedAddress(string $words): string
    {
        $words = rtrim(Str::limit(Str::slug($words), 80, ''), '-');

        return ($words === '' ? 'open' : $words).'-'.Str::lower(Str::random(6));
    }
}
