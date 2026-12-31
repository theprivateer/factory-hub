<?php

namespace App\Mcp\Tools;

use App\Actions\Labels\ListLabelsToChoose;
use App\Http\Resources\LabelListResource;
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
        $data = (new LabelListResource(app(ListLabelsToChoose::class)->handle([])))->resolve();
        ['groups' => $groups, 'ungrouped' => $ungrouped] = $data;
        $count = count($ungrouped) + array_sum(array_map(fn (array $group): int => count($group['labels']), $groups));

        $where = array_filter([
            $groups === [] ? null : 'in '.$this->counted(count($groups), 'group'),
            $ungrouped === [] ? null : 'on their own',
        ]);

        return $this->reply(
            $count === 0 ? 'No labels.' : $this->counted($count, 'label').', '.implode(' and ', $where).'.',
            $data,
        );
    }
}
