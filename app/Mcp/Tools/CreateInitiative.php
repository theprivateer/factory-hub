<?php

namespace App\Mcp\Tools;

use App\Actions\Initiatives\CreateInitiative as CreateOneInitiative;
use App\Enums\InitiativeStatus;
use App\Http\Resources\InitiativeSummaryResource;
use App\Mcp\Concerns\ActsAsCaller;
use App\Models\Initiative;
use App\Models\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('create_initiative')]
#[Description('Makes an initiative in a project, with its summary, status and description. A project\'s initiatives have different names, ignoring capitals, so the same call sent again makes no second one: it\'s refused, saying which initiative has the name. update_initiative changes one, and edit_description its description.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class CreateInitiative extends HubTool
{
    use ActsAsCaller;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description("The project's key, such as HUB.")->required(),
            'name' => $schema->string()->description('The name, up to 255 characters.')->required(),
            'summary' => $schema->string()->description('One line that says what it is, up to 255 characters.'),
            'status' => $schema->string()
                ->enum($this->statusNames(InitiativeStatus::cases()))
                ->description('Backlog unless given.'),
            'description' => $schema->string()->description('The description, in Markdown.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $actor = $this->actor($request);
        $project = $this->project($request) ?? throw $this->refusal("Give project: a project's key, such as HUB. Use list_projects to see them.");
        $name = $this->givenText($request, 'name') ?? throw $this->refusal('Give name: a few words that say what the initiative is.');
        $status = $request->get('status');

        try {
            $initiative = app(CreateOneInitiative::class)->handle(
                actor: $actor,
                project: $project,
                name: $name,
                summary: $this->givenText($request, 'summary'),
                status: $status === null ? InitiativeStatus::Backlog : $this->statusNamed($status, InitiativeStatus::cases()),
                description: $this->givenText($request, 'description'),
            );
        } catch (ValidationException $refusal) {
            // Looked up here, outside the action's transaction: a failed statement ends a Postgres transaction.
            throw $this->namingTheOneThere($refusal, $project, $name);
        }

        return $this->reply(
            "Created initiative {$initiative->id} in {$project->key}: {$initiative->name}.",
            [
                ...(new InitiativeSummaryResource($initiative))->resolve(),
                'description_version' => $initiative->currentDescriptionVersion(),
            ],
        );
    }

    /**
     * A refusal of a name that's taken, saying which initiative has it, so that a call sent again after a lost answer
     * finds what it made. Any other refusal comes back as it was.
     */
    private function namingTheOneThere(ValidationException $refusal, Project $project, string $name): ValidationException
    {
        $errors = $refusal->errors();
        $there = isset($errors['name']) ? Initiative::findByName($project, Initiative::normaliseTexts($name, null, null)['name']) : null;

        if ($there === null) {
            return $refusal;
        }

        $errors['name'] = [Initiative::nameTakenMessage($project, $there->name)." It's initiative {$there->id}: read it with get_initiative before you change it."];

        return ValidationException::withMessages($errors);
    }
}
