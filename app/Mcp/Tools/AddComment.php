<?php

namespace App\Mcp\Tools;

use App\Actions\Issues\AddComment as AddOneComment;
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

#[Name('add_comment')]
#[Description('Adds a comment to an issue, under your name, and changes nothing else. To comment on a change you\'re making, give comment to update_issue instead. The same comment sent again within '.AddOneComment::REPEAT_MINUTES.' minutes isn\'t added twice.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class AddComment extends HubTool
{
    use ActsAsCaller;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'issue' => $schema->string()->description("The issue's id, such as HUB-12.")->required(),
            'body' => $schema->string()->description('The comment, in Markdown.')->required(),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $issue = $this->issue($request, 'issue');
        $body = $this->givenText($request, 'body') ?? throw $this->refusal('Give body: the comment, in Markdown.');

        $comment = app(AddOneComment::class)->handle($this->actor($request), $issue, $body, once: true);

        return $this->reply(
            $comment->wasRecentlyCreated ? "Comment added to {$issue->identifier()}." : "Already there: you added this comment to {$issue->identifier()} a moment ago.",
            [
                'id' => $comment->id,
                'issue' => $issue->identifier(),
                'url' => route('issues.show', $issue->identifier()),
                'created_at' => $comment->created_at?->toIso8601ZuluString(),
                'added' => $comment->wasRecentlyCreated,
            ],
        );
    }
}
