<?php

namespace App\Mcp\Tools;

use App\Actions\Initiatives\ListInitiatives as ListProjectInitiatives;
use App\Enums\InitiativeStatus;
use App\Http\Resources\InitiativeSummaryResource;
use App\Models\Initiative;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_initiatives')]
#[Description('Initiatives, without their descriptions, which get_initiative gives. Completed and Canceled ones are left out unless statuses asks for them.')]
#[IsReadOnly]
class ListInitiatives extends HubTool
{
    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description("A project's key, such as HUB, for its initiatives only."),
            'statuses' => $schema->array()
                ->items($schema->string()->enum(array_map(fn (InitiativeStatus $status): string => $status->label(), InitiativeStatus::cases())))
                ->description('Only these statuses.'),
            'cursor' => $schema->string()->description('next_cursor from the last page, for the next one.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $project = $this->project($request);
        $statuses = $this->statuses($request, InitiativeStatus::cases());
        $page = app(ListProjectInitiatives::class)->handle($statuses, $project, page: $this->cursor($request) ?? 1);
        $next = $this->nextCursor($page->hasMorePages() ? $page->currentPage() + 1 : null);

        return $this->reply(
            $this->counted($page->total(), 'initiative').'.'.($next === null ? '' : self::MORE),
            [
                'total' => $page->total(),
                'initiatives' => array_map(fn (Initiative $initiative): array => (new InitiativeSummaryResource($initiative))->resolve(), $page->items()),
                'next_cursor' => $next,
            ],
        );
    }
}
