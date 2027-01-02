<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Models\Court;
use App\Models\FeedPost;
use App\Models\GameMatch;
use App\Models\OpenPlaySession;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

#[Signature('addresses:fill')]
#[Description('Give every session, court, booking, match, player and post without a public address one')]
class FillPublicAddressesCommand extends Command
{
    private const int BATCH = 500;

    /** @var list<class-string<Model>> */
    private const array RECORDS = [
        OpenPlaySession::class, Court::class, Booking::class, GameMatch::class, User::class, FeedPost::class,
    ];

    public function handle(): int
    {
        foreach (self::RECORDS as $model) {
            $this->components->twoColumnDetail(class_basename($model), (string) $this->fill($model));
        }

        return self::SUCCESS;
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function fill(string $model): int
    {
        $column = $model::publicAddressColumn();
        $table = (new $model)->getTable();
        $filled = 0;

        $model::query()
            ->withoutGlobalScopes()
            ->when($model === Court::class, fn ($query) => $query->with('tenant'))
            ->where(fn ($query) => $query->whereNull($column)->orWhere($column, ''))
            ->chunkById(self::BATCH, function (Collection $records) use ($column, $table, &$filled): void {
                DB::transaction(function () use ($records, $column, $table, &$filled): void {
                    foreach ($records as $record) {
                        // Straight to the table: this isn't a change to the record, so its
                        // "last updated" stays, and nobody is notified. The check on the
                        // column keeps an address that was given in the meantime.
                        $filled += DB::table($table)
                            ->where('id', $record->getKey())
                            ->where(fn ($query) => $query->whereNull($column)->orWhere($column, ''))
                            ->update([$column => $record->newPublicAddress()]);
                    }
                });
            });

        return $filled;
    }
}
