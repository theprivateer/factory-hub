<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Models\Comment;
use App\Models\Issue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Adds a comment to an issue, by a person or a program. The body is Markdown, kept exactly as given
 * but for null bytes.
 *
 * Every new comment updates the issue's `updated_at`, whoever wrote it, so that anything watching for changes (the
 * factory) notices it. Programs' comments are no exception.
 */
class AddComment
{
    /**
     * @throws ValidationException
     */
    public function handle(Actor $actor, Issue $issue, string $body): Comment
    {
        // Postgres refuses a null byte in text.
        $body = str_replace("\0", '', $body);

        Validator::make(
            ['body' => $body],
            ['body' => ['required', 'string']],
            ['body.required' => "A comment can't be blank."],
        )->validate();

        $comment = DB::transaction(function () use ($actor, $issue, $body): Comment {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();

            $comment = new Comment(['body' => $body]);
            $comment->setActor($actor);
            $locked->comments()->save($comment);
            $locked->touch();

            return $comment;
        });

        $issue->refresh();

        return $comment;
    }
}
