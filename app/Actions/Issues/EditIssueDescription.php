<?php

namespace App\Actions\Issues;

use App\Actions\Markdown\ApplyDescriptionEdit;
use App\Contracts\Actor;
use App\Enums\DescriptionEdit;
use App\Models\Issue;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes an issue's description, whole or in part, for a caller that sends only the change (ApplyDescriptionEdit). It's
 * kept as a version through ChangeIssueDescription, with whoever made it (a person or a program).
 */
class EditIssueDescription
{
    public function __construct(
        private ChangeIssueDescription $changeIssueDescription,
        private ApplyDescriptionEdit $applyDescriptionEdit,
    ) {}

    /**
     * The version is the one the change was made from. It's needed to replace everything, and otherwise only checked
     * when it's given.
     *
     * @return array{changed: bool, version: int} the version is the one this left, even if someone has changed it since
     *
     * @throws ValidationException
     */
    public function handle(Actor $actor, Issue $issue, DescriptionEdit $edit, string $text, ?string $anchor = null, ?int $version = null): array
    {
        [$text, $anchor] = $this->applyDescriptionEdit->arguments($edit, $text, $anchor, $version);

        $result = DB::transaction(function () use ($actor, $issue, $edit, $text, $anchor, $version): array {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();
            $current = $locked->currentDescriptionVersion();
            $new = $this->applyDescriptionEdit->handle($edit, $locked->description, $current, $text, $anchor, $version, 'Shorten the text, or put some of it in a comment.');

            $this->changeIssueDescription->handle($actor, $locked, $current, $new);
            $left = $locked->currentDescriptionVersion();

            return ['changed' => $left !== $current, 'version' => $left];
        }, attempts: 3);

        $issue->refresh();

        return $result;
    }
}
