<?php

namespace App\Mcp\Tools;

use App\Actions\Initiatives\EditInitiativeDescription;
use App\Actions\Issues\EditIssueDescription;
use App\Enums\DescriptionEdit;
use App\Mcp\Concerns\ActsAsCaller;
use App\Models\Initiative;
use App\Models\Issue;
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

#[Name('edit_description')]
#[Description('Changes part of the description of an issue or an initiative, leaving the rest exactly as it was, or replaces it all. Give issue or initiative. Read it with get_issue or get_initiative first. append, insert_before and insert_after add a block of its own, with a blank line each side. To change some words, or add an item inside a list or table, use replace_text. Use replace_all only when most of it changes. Every version is kept.')]
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class EditDescription extends HubTool
{
    use ActsAsCaller;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'issue' => $schema->string()->description("The issue's id, such as HUB-12. Give this or initiative."),
            'initiative' => $schema->integer()->description("The initiative's id, such as 3. Give this or issue."),
            'action' => $schema->string()
                ->enum(array_column(DescriptionEdit::cases(), 'value'))
                ->description('append adds at the end. insert_before and insert_after add above or below the line the anchor is on. replace_text swaps the anchor for the text, adding no spaces. replace_all swaps the whole description.')
                ->required(),
            'text' => $schema->string()->description('The new text, in Markdown. Empty deletes, with replace_text and replace_all.')->required(),
            'anchor' => $schema->string()->description('For insert_before, insert_after and replace_text: text from the description that appears in it once, copied exactly.'),
            'version' => $schema->integer()->description('description_version from get_issue or get_initiative. replace_all needs it. With the others it\'s optional, and the edit is refused if the description has changed since.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $edited = $this->edited($request);
        $edit = $this->edit($request);
        $text = $this->givenText($request, 'text')
            ?? throw $this->refusal('Give text: the new text, in Markdown. With replace_text and replace_all, an empty text deletes.');
        $anchor = $this->givenText($request, 'anchor');
        $from = $this->wholeNumber($request, 'version', "isn't a version. Use description_version from get_issue or get_initiative, a number such as 4.");
        $actor = $this->actor($request);

        if ($edited instanceof Issue) {
            ['changed' => $changed, 'version' => $version] = app(EditIssueDescription::class)->handle($actor, $edited, $edit, $text, $anchor, $from);
            [$called, $id, $url] = [$edited->identifier(), $edited->identifier(), route('issues.show', $edited->identifier())];
        } else {
            ['changed' => $changed, 'version' => $version] = app(EditInitiativeDescription::class)->handle($actor, $edited, $edit, $text, $anchor, $from);
            [$called, $id, $url] = ["Initiative {$edited->id}", $edited->id, route('initiatives.show', $edited->id)];
        }

        return $this->reply(
            $changed
                ? "{$called}'s description is changed. It's now at version {$version}."
                : "{$called}'s description already says that, so nothing was changed. It's at version {$version}.",
            [
                'id' => $id,
                'url' => $url,
                'changed' => $changed,
                'description_version' => $version,
            ],
        );
    }

    /**
     * The issue or the initiative whose description is to be edited: exactly one of them is given.
     *
     * @throws ValidationException
     */
    private function edited(Request $request): Issue|Initiative
    {
        $issue = $request->get('issue') !== null;
        $initiative = $request->get('initiative') !== null;

        if ($issue === $initiative) {
            throw $this->refusal($issue
                ? 'Give issue or initiative, not both.'
                : 'Give issue or initiative: the id of what to edit, such as HUB-12 or 3.');
        }

        return $issue ? $this->issue($request, 'issue') : $this->initiative($request, 'initiative');
    }

    /**
     * @throws ValidationException
     */
    private function edit(Request $request): DescriptionEdit
    {
        $given = $request->get('action');
        $names = implode(', ', array_column(DescriptionEdit::cases(), 'value'));

        if ($given === null) {
            throw $this->refusal("Give action: one of {$names}.");
        }

        return (is_string($given) ? DescriptionEdit::tryFrom($given) : null)
            ?? throw $this->refusal("\"{$this->repeated($given)}\" isn't an action. The actions are {$names}.");
    }
}
