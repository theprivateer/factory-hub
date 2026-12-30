<?php

namespace App\Mcp\Tools;

use App\Actions\Initiatives\ChangeInitiative;
use App\Enums\InitiativeStatus;
use App\Http\Resources\InitiativeSummaryResource;
use App\Mcp\Concerns\ActsAsCaller;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('update_initiative')]
#[Description('Changes an initiative\'s name, summary and status. Give only what should change. Everything in a call happens together, or none of it when any part is refused. The reply lists what changed, and nothing when it was all so already. edit_description changes the description.')]
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class UpdateInitiative extends HubTool
{
    use ActsAsCaller;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description("The initiative's id, such as 3.")->required(),
            'name' => $schema->string()->description('A new name, up to 255 characters.'),
            'summary' => $schema->string()->description('A new summary of one line, up to 255 characters. An empty one removes it. Leaving it out, or giving null, keeps it.'),
            'status' => $schema->string()
                ->enum($this->statusNames(InitiativeStatus::cases()))
                ->description('The status to move it to.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $initiative = $this->initiative($request, 'id');
        $name = $this->givenText($request, 'name');
        $summary = $this->givenText($request, 'summary');
        $status = $request->get('status') === null ? null : $this->statusNamed($request->get('status'), InitiativeStatus::cases());

        if ($name === null && $summary === null && $status === null) {
            throw $this->refusal('Give something to change as well as the id: name, summary or status.');
        }

        ['initiative' => $updated, 'changes' => $changes] = app(ChangeInitiative::class)
            ->handle($this->actor($request), $initiative, $name, $summary, $status);

        $done = $changes === [] ? 'nothing to change, as it was all so already.' : implode('. ', $changes).'.';

        return $this->reply(
            "Initiative {$updated->id}: {$done}",
            [...(new InitiativeSummaryResource($updated->load('project')))->resolve(), 'changes' => $changes],
        );
    }
}
