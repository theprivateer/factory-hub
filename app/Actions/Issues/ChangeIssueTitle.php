<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Models\Issue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Renames an issue, keeping the change with whoever made it (a person or a program). The title is trimmed, and has the
 * same limits as in CreateIssue. The same title again changes nothing.
 */
class ChangeIssueTitle
{
    /**
     * @throws ValidationException
     */
    public function handle(Actor $actor, Issue $issue, string $title): Issue
    {
        // Postgres refuses a null byte in text.
        $title = trim(str_replace("\0", '', $title));

        Validator::make(['title' => $title], ['title' => ['required', 'string', 'max:255']])->validate();

        DB::transaction(function () use ($actor, $issue, $title): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();
            $old = $locked->title;

            if ($old === $title) {
                return;
            }

            $locked->title = $title;
            $locked->save();
            $locked->recordChange(IssueField::Title, $old, $title, $actor);
        }, attempts: 3);

        return $issue->refresh();
    }
}
