<?php

namespace App\Mcp\Tools;

use App\Actions\Labels\ListLabelsToChoose;
use App\Models\Label;
use Illuminate\Database\Eloquent\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_labels')]
#[Description('The labels that can be added to an issue, by group, with what each is for. An issue takes one label from a pick_one group, and any number from a pick_any group. Retired labels are left out.')]
#[IsReadOnly]
class ListLabels extends HubTool
{
    protected function answer(Request $request): ResponseFactory
    {
        $groups = [];
        $ungrouped = [];
        $count = 0;

        foreach (app(ListLabelsToChoose::class)->handle([]) as $labels) {
            $group = $labels->first()?->group;
            $count += $labels->count();

            if ($group === null) {
                $ungrouped = $this->labels($labels);

                continue;
            }

            $groups[] = [
                'name' => $group->name,
                'type' => $group->type->value,
                'description' => $group->description,
                'labels' => $this->labels($labels),
            ];
        }

        $where = array_filter([
            $groups === [] ? null : 'in '.$this->counted(count($groups), 'group'),
            $ungrouped === [] ? null : 'on their own',
        ]);

        return $this->reply(
            $count === 0 ? 'No labels.' : $this->counted($count, 'label').', '.implode(' and ', $where).'.',
            ['groups' => $groups, 'ungrouped' => $ungrouped],
        );
    }

    /**
     * @param  Collection<int, Label>  $labels
     * @return list<array{name: string, description: string|null}>
     */
    private function labels(Collection $labels): array
    {
        return array_values($labels->map(fn (Label $label): array => [
            'name' => $label->name,
            'description' => $label->description,
        ])->all());
    }
}
