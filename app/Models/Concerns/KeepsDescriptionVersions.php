<?php

namespace App\Models\Concerns;

use App\Contracts\Actor;
use App\Models\DescriptionVersion;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * For a model whose `description` keeps every version with its actor: an issue or an initiative. The description isn't
 * fillable, and setting it and saving would skip the history, so it's changed only through recordDescription(), and by
 * the import from Linear, which sets an issue's itself and keeps the version with keepDescriptionVersion().
 *
 * @mixin Model
 */
trait KeepsDescriptionVersions
{
    /**
     * Save the description and keep it as the next version, with its actor and the model's `updated_at` as its time.
     * The caller cleans the text up with Issue::normaliseDescription() and leaves out one that hasn't changed.
     *
     * Call it inside a transaction, with the model's row locked if it already exists. The text is marked sensitive to keep
     * it out of a logged error's trace.
     */
    public function recordDescription(#[\SensitiveParameter] ?string $description, Actor $actor): void
    {
        $this->description = $description;
        $this->save();

        $this->keepDescriptionVersion($description, $actor, $this->updated_at ?? now());
    }

    /**
     * Keep a description that's been saved as the next version, with its actor and time. It's for recordDescription() and
     * the import from Linear, which saves an issue with Linear's times.
     *
     * Call it inside a transaction, with the model's row locked if it already existed.
     */
    public function keepDescriptionVersion(#[\SensitiveParameter] ?string $body, Actor $actor, CarbonInterface $at): void
    {
        $version = new DescriptionVersion([
            'version' => $this->currentDescriptionVersion() + 1,
            'body' => $body,
        ]);
        $version->setActor($actor);
        $version->setAttribute('created_at', $at);

        $this->descriptionVersions()->save($version);
    }

    /**
     * The current version number of the description: the highest there is, or 0 with none. It queries each time, so
     * it's right under the lock. It's for code holding the lock, not for editors: they take the number with the text
     * from `latestDescriptionVersion`.
     */
    public function currentDescriptionVersion(): int
    {
        return (int) $this->descriptionVersions()->max('version');
    }

    /**
     * Every version of the description, oldest first.
     *
     * @return HasMany<DescriptionVersion, $this>
     */
    public function descriptionVersions(): HasMany
    {
        return $this->hasMany(DescriptionVersion::class)->orderBy('version');
    }

    /**
     * The current version of the description. An issue's editor takes both the text and the version number from this one
     * row when it opens the description, and gives the number to ChangeIssueDescription with the edit. Null for a model
     * with no versions, which is at version 0.
     *
     * @return HasOne<DescriptionVersion, $this>
     */
    public function latestDescriptionVersion(): HasOne
    {
        return $this->hasOne(DescriptionVersion::class)->latestOfMany('version');
    }

    /**
     * The description to show beside `latestDescriptionVersion`'s number: that same row's text, so neither can be newer
     * than the other, or the model's own when it has no versions.
     */
    public function latestDescription(): ?string
    {
        return $this->latestDescriptionVersion === null ? $this->description : $this->latestDescriptionVersion->body;
    }

    /**
     * The description's text as it was at a version. Null when that version had none, or there's no such version.
     */
    public function descriptionAt(int $version): ?string
    {
        return $this->descriptionVersions()->where('version', $version)->first()?->body;
    }
}
