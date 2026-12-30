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
 *
 * A program may send a comment again after its answer was lost. With `$once`, the same text from the same actor within
 * REPEAT_MINUTES gives back the comment that's there, whose `wasRecentlyCreated` is false, and changes nothing.
 */
class AddComment
{
    public const int REPEAT_MINUTES = 10;

    /**
     * @throws ValidationException
     */
    public function handle(Actor $actor, Issue $issue, string $body, bool $once = false): Comment
    {
        // Postgres refuses a null byte in text.
        $body = str_replace("\0", '', $body);

        Validator::make(
            ['body' => $body],
            ['body' => ['required', 'string']],
            ['body.required' => "A comment can't be blank."],
        )->validate();

        $comment = DB::transaction(function () use ($actor, $issue, $body, $once): Comment {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();
            $there = $once ? $this->alreadyAdded($actor, $locked, $body) : null;

            if ($there !== null) {
                return $there;
            }

            $comment = new Comment(['body' => $body]);
            $comment->setActor($actor);
            $locked->comments()->save($comment);
            $locked->touch();

            return $comment;
        });

        $issue->refresh();

        return $comment;
    }

    private function alreadyAdded(Actor $actor, Issue $issue, string $body): ?Comment
    {
        return $issue->comments()
            ->where('actor_type', $actor->getMorphClass())
            ->where('actor_id', $actor->getKey())
            ->where('created_at', '>=', now()->subMinutes(self::REPEAT_MINUTES))
            ->where('body', $body)
            ->reorder('id', 'desc')
            ->first();
    }
}
