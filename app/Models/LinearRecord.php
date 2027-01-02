<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What something in Linear became in Hub, by its Linear id, so that `linear:import` finds it again. Several Linear ids
 * can point at one record. A row can outlive its record, which then counts as no match. Written by the import only.
 *
 * An initiative's is `<project id>/<team id>`, as a project in several of Linear's teams becomes an initiative in each, and
 * only one points at it. An issue's is its own id in Linear, which stays the same when it moves to another team. A link's is
 * the relation's, and only for a link the import made: that's how it knows which ones it can remove, and their rows go with
 * them.
 *
 * @property int $id
 * @property string $linear_id
 * @property string $record_type
 * @property int $record_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['linear_id', 'record_type', 'record_id'])]
class LinearRecord extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'record_id' => 'integer',
        ];
    }

    /**
     * The ids of the records of one kind that Linear's ids point to.
     *
     * @param  class-string<Model>  $model
     * @return array<string, int> by Linear id
     */
    public static function idsOf(string $model): array
    {
        return static::query()
            ->where('record_type', (new $model)->getMorphClass())
            ->pluck('record_id', 'linear_id')
            ->all();
    }

    /**
     * Point Linear's ids at a record. One that already does isn't touched.
     *
     * @param  list<string>  $linearIds
     */
    public static function remember(array $linearIds, Model $record): void
    {
        foreach ($linearIds as $linearId) {
            static::query()->updateOrCreate(
                ['linear_id' => $linearId],
                ['record_type' => $record->getMorphClass(), 'record_id' => $record->getKey()],
            );
        }
    }

    /**
     * Point one Linear id at a record, and no other. Otherwise something that had gone from Linear, and came back after
     * another took its record, could take it again.
     */
    public static function rememberOnly(string $linearId, Model $record): void
    {
        static::remember([$linearId], $record);

        static::query()
            ->where('record_type', $record->getMorphClass())
            ->where('record_id', $record->getKey())
            ->where('linear_id', '!=', $linearId)
            ->delete();
    }
}
