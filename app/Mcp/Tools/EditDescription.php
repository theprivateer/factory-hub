<?php

namespace App\Mcp\Tools;

use App\Actions\Issues\EditIssueDescription;
use App\Enums\DescriptionEdit;
use App\Mcp\Concerns\ActsAsCaller;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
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
#[Description('Changes part of an issue\'s description, leaving the rest exactly as it was, or replaces it all. Read it with get_issue first. append, insert_before and insert_after add a block of its own, with a blank line each side. To change some words, or add an item inside a list or table, use replace_text. Use replace_all only when most of it changes. Every version is kept.')]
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
            'issue' => $schema->string()->description("The issue's id, such as HUB-12.")->required(),
            'action' => $schema->string()
                ->enum(array_column(DescriptionEdit::cases(), 'value'))
                ->description('append adds at the end. insert_before and insert_after add above or below the line the anchor is on. replace_text swaps the anchor for the text, adding no spaces. replace_all swaps the whole description.')
                ->required(),
            'text' => $schema->string()->description('The new text, in Markdown. Empty deletes, with replace_text and replace_all.')->required(),
            'anchor' => $schema->string()->description('For insert_before, insert_after and replace_text: text from the description that appears in it once, copied exactly.'),
            'version' => $schema->integer()->description('description_version from get_issue. replace_all needs it. With the others it\'s optional, and the edit is refused if the description has changed since.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $issue = $this->issue($request, 'issue');
        $edit = $this->edit($request);
        $text = $this->givenText($request, 'text')
            ?? throw $this->refusal('Give text: the new text, in Markdown. With replace_text and replace_all, an empty text deletes.');

        ['changed' => $changed, 'version' => $version] = app(EditIssueDescription::class)->handle(
            $this->actor($request),
            $issue,
            $edit,
            $text,
            $this->givenText($request, 'anchor'),
            $this->version($request),
        );

        return $this->reply(
            $changed
                ? "{$issue->identifier()}'s description is changed. It's now at version {$version}."
                : "{$issue->identifier()}'s description already says that, so nothing was changed. It's at version {$version}.",
            [
                'id' => $issue->identifier(),
                'url' => route('issues.show', $issue->identifier()),
                'changed' => $changed,
                'description_version' => $version,
            ],
        );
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

    /**
     * @throws ValidationException
     */
    private function version(Request $request): ?int
    {
        $given = $request->get('version');

        if ($given === null) {
            return null;
        }

        $version = is_string($given) ? Str::trim($given) : $given;

        if ((! is_int($version) && ! is_string($version)) || preg_match('/\A[0-9]{1,9}\z/', (string) $version) !== 1) {
            throw $this->refusal("\"{$this->repeated($given)}\" isn't a version. Use description_version from get_issue, a number such as 4.");
        }

        return (int) $version;
    }
}
