<?php

namespace App\Http\Resources;

use App\Models\Label;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection as BaseCollection;

/**
 * The labels to choose from, by group, and those in none. It takes them as ListLabelsToChoose gives them.
 *
 * @property-read BaseCollection<int, Collection<int, Label>> $resource
 */
class LabelListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $groups = [];
        $ungrouped = [];

        foreach ($this->resource as $labels) {
            $group = $labels->first()?->group;

            if ($group === null) {
                $ungrouped = $this->named($labels);

                continue;
            }

            $groups[] = [
                'name' => $group->name,
                'type' => $group->type->value,
                'description' => $group->description,
                'labels' => $this->named($labels),
            ];
        }

        return ['groups' => $groups, 'ungrouped' => $ungrouped];
    }

    /**
     * @param  Collection<int, Label>  $labels
     * @return list<array{name: string, description: string|null}>
     */
    private function named(Collection $labels): array
    {
        return array_values($labels->map(fn (Label $label): array => [
            'name' => $label->name,
            'description' => $label->description,
        ])->all());
    }
}
