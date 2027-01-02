<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * What something in Linear became in Hub, by its Linear id, so that `linear:import` finds it again. Several Linear ids
 * can point at one record. A row can outlive its record, which then counts as no match. Written by the import only.
 *
 * @property int $id
 * @property string $linear_id
 * @property string $record_type
 * @property int $record_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $record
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
     * What it became in Hub.
     *
     * @return MorphTo<Model, $this>
     */
    public function record(): MorphTo
    {
        return $this->morphTo();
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
}
