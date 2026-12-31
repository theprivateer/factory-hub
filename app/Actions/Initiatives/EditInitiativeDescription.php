<?php

namespace App\Actions\Initiatives;

use App\Actions\Markdown\ApplyDescriptionEdit;
use App\Contracts\Actor;
use App\Enums\DescriptionEdit;
use App\Models\Initiative;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes an initiative's description, whole or in part, for a caller that sends only the change (ApplyDescriptionEdit).
 * It's saved through UpdateInitiative, which keeps it as a version with whoever made it (a person or a program). The name
 * and summary stay as they are.
 */
class EditInitiativeDescription
{
    public function __construct(
        private UpdateInitiative $updateInitiative,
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
    public function handle(Actor $actor, Initiative $initiative, DescriptionEdit $edit, string $text, ?string $anchor = null, ?int $version = null): array
    {
        [$text, $anchor] = $this->applyDescriptionEdit->arguments($edit, $text, $anchor, $version);

        $result = DB::transaction(function () use ($actor, $initiative, $edit, $text, $anchor, $version): array {
            $locked = Initiative::query()->whereKey($initiative->getKey())->lockForUpdate()->firstOrFail();
            $current = $locked->currentDescriptionVersion();
            $new = $this->applyDescriptionEdit->handle($edit, $locked->description, $current, $text, $anchor, $version);

            // The fingerprint and the other texts are read under the lock, so they can't be out of date.
            $this->updateInitiative->handle($actor, $locked, $locked->textFingerprint(), $locked->name, $locked->summary, $new);
            $left = $locked->currentDescriptionVersion();

            return ['changed' => $left !== $current, 'version' => $left];
        }, attempts: 3);

        $initiative->refresh();

        return $result;
    }
}
