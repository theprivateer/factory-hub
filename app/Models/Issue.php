<?php

namespace App\Models;

use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Enums\IssueLinkType;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Enums\StatusType;
use App\Models\Concerns\HasActor;
use Carbon\CarbonImmutable;
use Database\Factories\IssueFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * An issue: numbered in its project (HUB-5), with a reporter (the person it came from; there's no assignee), a status,
 * a priority, labels, and optionally an initiative and a parent. Its actor is whoever made it, a person or a program.
 *
 * `project_id` and `number` are set only by CreateIssue, from Project::allocateIssueNumber(). Status changes go
 * through recordStatus(), which keeps each one with its actor and sets `started_at` and `completed_at`.
 *
 * The description is changed only by ChangeIssueDescription (PatchIssueDescription and EditIssueDescription use it), which
 * keeps every version through recordDescription(). It isn't fillable, and setting it and saving would skip the history,
 * so don't.
 *
 * The title, priority, reporter, initiative, labels, links and parent are changed by actions, which keep each change with
 * its actor through recordChange(). One that needs several issues locks them together first, with lockTogether().
 *
 * `search` is a column Postgres generates from the title and description, for SearchIssues. It's never written or shown.
 *
 * @property int $id
 * @property int $project_id
 * @property int $number
 * @property string $title
 * @property string|null $description
 * @property IssueStatus $status
 * @property IssuePriority $priority
 * @property int $reporter_id
 * @property int|null $initiative_id
 * @property int|null $parent_id
 * @property string|null $creation_key A UUID set only by CreateIssue, so that asking twice for one issue makes one
 * @property string $actor_type
 * @property int $actor_id
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Project $project
 * @property-read User $reporter
 * @property-read Initiative|null $initiative
 * @property-read Issue|null $parent
 * @property-read Collection<int, Issue> $children
 * @property-read Collection<int, Comment> $comments
 * @property-read Collection<int, Label> $labels
 * @property-read Collection<int, IssueStatusChange> $statusChanges
 * @property-read Collection<int, IssueChange> $fieldChanges
 * @property-read Collection<int, DescriptionVersion> $descriptionVersions
 * @property-read DescriptionVersion|null $latestDescriptionVersion
 * @property-read Collection<int, IssueLink> $outgoingLinks
 * @property-read Collection<int, IssueLink> $incomingLinks
 */
#[Fillable(['title', 'status', 'priority', 'reporter_id', 'initiative_id', 'parent_id'])]
#[Hidden(['search'])]
class Issue extends Model
{
    /** @use HasFactory<IssueFactory> */
    use HasActor, HasFactory;

    /**
     * The longest branch name Linear makes, in characters, counting `feature/` and the identifier.
     */
    public const int BRANCH_NAME_MAX = 60;

    /**
     * The biggest number the `number` column holds: Postgres's `integer` limit.
     */
    public const int NUMBER_MAX = 2_147_483_647;

    /**
     * A new issue starts in Triage, with no priority.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'triage',
        'priority' => 0,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'status' => IssueStatus::class,
            'priority' => IssuePriority::class,
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * The branch name Linear gives an issue: `feature/<key>-<number>-<slug>`, at most 60 characters in all.
     *
     * The slug is the title in plain ASCII and lower case, with everything but letters, digits, spaces, dashes and
     * underscores deleted (not turned into dashes), and each run of spaces and dashes made one dash. A title with
     * nothing left becomes `issue`. A name that's too long is cut at the last dash that keeps it within the limit, or,
     * when not even the first word fits, at the limit.
     */
    public static function branchNameFor(string $key, int $number, string $title): string
    {
        $slug = Str::lower(Str::ascii($title));
        $slug = (string) preg_replace('/[^a-z0-9 _-]/', '', $slug);
        $slug = trim((string) preg_replace('/[ -]+/', '-', $slug), '-');

        if ($slug === '') {
            $slug = 'issue';
        }

        $prefix = 'feature/'.Str::lower($key).'-'.$number.'-';
        $name = $prefix.$slug;

        if (strlen($name) <= self::BRANCH_NAME_MAX) {
            return $name;
        }

        $lastDash = strrpos(substr($name, 0, self::BRANCH_NAME_MAX + 1), '-');

        if ($lastDash !== false && $lastDash >= strlen($prefix)) {
            return substr($name, 0, $lastDash);
        }

        return substr($name, 0, self::BRANCH_NAME_MAX);
    }

    /**
     * A title as it's stored and compared: trimmed, and without null bytes, because Postgres refuses them.
     */
    public static function normaliseTitle(string $title): string
    {
        return trim(str_replace("\0", '', $title));
    }

    /**
     * A description as it's stored and compared: `\n` line endings, the ends trimmed, and null when blank. Spaces
     * inside the text are left, since two at the end of a line are a line break in Markdown. Null bytes go, because
     * Postgres refuses them. The editor's script (`markdownEditor` in app.js) follows the same rule.
     */
    public static function normaliseDescription(?string $description): ?string
    {
        $description = trim(str_replace("\0", '', self::normaliseLineEndings($description ?? '')));

        return $description === '' ? null : $description;
    }

    /**
     * Text with `\r\n` and `\r` made `\n`.
     */
    public static function normaliseLineEndings(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * The issue's identifier, such as `HUB-5`.
     */
    public function identifier(): string
    {
        return $this->project->key.'-'.$this->number;
    }

    /**
     * The issue's branch name, from its current title. It isn't stored, so it follows the title when it's renamed, as
     * Linear's does; the factory finds an issue from the `feature/<key>-<number>-` part.
     */
    public function branchName(): string
    {
        return self::branchNameFor($this->project->key, $this->number, $this->title);
    }

    /**
     * Move the issue to a status, keep the change with its actor, and save the issue. A new issue's first status is
     * recorded as a change from nothing. Reaching a started status for the first time sets `started_at`, which then
     * stays; Done sets `completed_at`, and moving out of it clears it.
     *
     * Call it inside a transaction, with the issue row locked if it already exists.
     */
    public function recordStatus(IssueStatus $status, Actor $actor): void
    {
        $from = $this->exists ? $this->status : null;
        $now = now();

        $this->status = $status;

        if ($status->type() === StatusType::Started && $this->started_at === null) {
            $this->started_at = $now;
        }

        $this->completed_at = $status === IssueStatus::Done ? ($this->completed_at ?? $now) : null;

        $this->save();

        $change = new IssueStatusChange([
            'from_status' => $from,
            'to_status' => $status,
        ]);
        $change->setActor($actor);
        $change->setAttribute('created_at', $now);

        $this->statusChanges()->save($change);
    }

    /**
     * Save the description and keep it as the next version, with its actor and the issue's `updated_at` as its time.
     * The caller cleans the text up with normaliseDescription() and leaves out one that hasn't changed.
     *
     * Call it inside a transaction, with the issue row locked if it already exists.
     */
    public function recordDescription(?string $description, Actor $actor): void
    {
        $this->description = $description;
        $this->save();

        $version = new DescriptionVersion([
            'version' => $this->currentDescriptionVersion() + 1,
            'body' => $description,
        ]);
        $version->setActor($actor);
        $version->setAttribute('created_at', $this->updated_at);

        $this->descriptionVersions()->save($version);
    }

    /**
     * Keep a change to a field with its actor, and the issue's `updated_at` as its time. The values are as people read
     * them. The caller saves the change itself first, and leaves out one that changes nothing.
     *
     * Call it inside a transaction, with the issue row locked.
     */
    public function recordChange(IssueField $field, ?string $old, ?string $new, Actor $actor): void
    {
        $change = new IssueChange([
            'field' => $field,
            'old_value' => $old,
            'new_value' => $new,
        ]);
        $change->setActor($actor);
        $change->setAttribute('created_at', $this->updated_at);

        $this->fieldChanges()->save($change);
    }

    /**
     * Keep a link added or removed as a change on both issues, each naming it from its own end. The type is from this
     * issue's end. Touch both issues first, since recordChange() takes its time from `updated_at`.
     *
     * Call it inside a transaction, with both issue rows locked.
     */
    public function recordLinkChange(IssueLinkType $type, Issue $other, bool $added, Actor $actor): void
    {
        foreach ([[$this, $type, $other], [$other, $type->inverse(), $this]] as [$issue, $kind, $linked]) {
            $link = $kind->label().' '.$linked->identifier();

            $issue->recordChange(IssueField::Link, $added ? null : $link, $added ? $link : null, $actor);
        }
    }

    /**
     * Lock several issues for a change, in one query and in id order, so two changes to the same issues can't deadlock.
     * An id with no issue, or null, is left out.
     *
     * Call it inside a transaction, before changing anything.
     *
     * @param  array<int, int|null>  $ids
     * @return Collection<int, Issue> by id, with their projects
     */
    public static function lockTogether(array $ids): Collection
    {
        return self::query()
            ->whereKey(array_values(array_unique(array_filter($ids))))
            ->with('project')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (self $issue): int => $issue->id);
    }

    /**
     * Refuse a change when the issue has left the status it was shown in, so an out-of-date page can't undo a move.
     *
     * Call it inside a transaction, on the row lockTogether() gave.
     *
     * @throws ValidationException with `status`
     */
    public function ensureStillIn(IssueStatus $shown): void
    {
        if ($this->status !== $shown) {
            throw ValidationException::withMessages([
                'status' => "{$this->identifier()} is already in {$this->status->label()}, so it wasn't moved.",
            ]);
        }
    }

    /**
     * The id of the issue another is a duplicate of, or null. It's to lock that issue along with the rest, so read the
     * link again once they're locked.
     */
    public static function originalIdOf(int $issueId): ?int
    {
        return IssueLink::query()
            ->where(['issue_id' => $issueId, 'type' => IssueLinkType::DuplicateOf])
            ->first()
            ?->related_issue_id;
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
     * Who's working on it: whoever last moved it to In Progress, or null if nobody has.
     */
    public function lastMovedToInProgressBy(): ?Actor
    {
        $actor = $this->statusChanges()
            ->where('to_status', IssueStatus::InProgress)
            ->reorder('id', 'desc')
            ->first()
            ?->actor;

        return $actor instanceof Actor ? $actor : null;
    }

    /**
     * The project the issue is numbered in.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The person the issue came from.
     *
     * @return BelongsTo<User, $this>
     */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    /**
     * The initiative the issue belongs to, if any.
     *
     * @return BelongsTo<Initiative, $this>
     */
    public function initiative(): BelongsTo
    {
        return $this->belongsTo(Initiative::class);
    }

    /**
     * The issue this one is a sub-issue of, if any.
     *
     * @return BelongsTo<Issue, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Issue::class, 'parent_id');
    }

    /**
     * The issue's sub-issues.
     *
     * @return HasMany<Issue, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Issue::class, 'parent_id');
    }

    /**
     * The issue's comments, oldest first; those written in the same second are in the order they were added.
     *
     * @return HasMany<Comment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Every version of the issue's description, oldest first.
     *
     * @return HasMany<DescriptionVersion, $this>
     */
    public function descriptionVersions(): HasMany
    {
        return $this->hasMany(DescriptionVersion::class)->orderBy('version');
    }

    /**
     * The current version of the description. An editor takes both the text and the version number from this one row
     * when it opens the description, and gives the number to ChangeIssueDescription with the edit. Null for an issue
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
     * than the other, or the issue's own when it has no versions.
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

    /**
     * The issue's labels.
     *
     * @return BelongsToMany<Label, $this>
     */
    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(Label::class)->withTimestamps(updatedAt: false);
    }

    /**
     * The links stored from this issue: its related ones with a higher id, what it blocks and what it duplicates,
     * oldest first.
     *
     * @return HasMany<IssueLink, $this>
     */
    public function outgoingLinks(): HasMany
    {
        return $this->hasMany(IssueLink::class, 'issue_id')->orderBy('id');
    }

    /**
     * The links stored to this issue: its related ones with a lower id, what blocks it and what duplicates it, oldest
     * first.
     *
     * @return HasMany<IssueLink, $this>
     */
    public function incomingLinks(): HasMany
    {
        return $this->hasMany(IssueLink::class, 'related_issue_id')->orderBy('id');
    }

    /**
     * Remove the link to the issue this one is a duplicate of, if it has one, touching both and keeping the change on
     * both with its actor. The status is left to the caller, which holds the locks of this issue and its original.
     */
    public function removeOriginalLink(Actor $actor): void
    {
        $link = $this->outgoingLinks()->where('type', IssueLinkType::DuplicateOf)->first();

        if ($link === null) {
            return;
        }

        $original = $link->relatedIssue;

        $link->delete();
        $this->touch();
        $original->touch();
        $this->recordLinkChange(IssueLinkType::DuplicateOf, $original, added: false, actor: $actor);
    }

    /**
     * The issues this one has a kind of link to, named from this issue's end (BlockedBy gives what blocks it), oldest
     * link first. It reads `outgoingLinks` and `incomingLinks`, so a screen can eager load them.
     *
     * @return Collection<int, Issue>
     */
    public function issuesLinkedAs(IssueLinkType $type): Collection
    {
        $links = collect([
            ...($type->isStored() ? $this->outgoingLinks->where('type', $type)->all() : []),
            ...($type->inverse()->isStored() ? $this->incomingLinks->where('type', $type->inverse())->all() : []),
        ]);

        return new Collection($links->sortBy('id')->map(
            fn (IssueLink $link): Issue => $link->issue_id === $this->id ? $link->relatedIssue : $link->issue,
        )->values()->all());
    }

    /**
     * Find an issue by its identifier, such as `HUB-5`, in any case. Null when it isn't `KEY-<number>` or there's no
     * such issue, including a number too big for the column, which Postgres would refuse to compare.
     */
    public static function findByIdentifier(string $identifier): ?self
    {
        $parts = self::identifierParts($identifier);

        if ($parts === null) {
            return null;
        }

        [$key, $number] = $parts;

        return static::query()
            ->where('number', $number)
            ->whereRelation('project', 'key', $key)
            ->first();
    }

    /**
     * Find several issues by their identifiers at once, as findByIdentifier() finds one, each with its project. They're
     * keyed by identifier as Hub writes it, and one with no issue isn't there.
     *
     * @param  list<string>  $identifiers
     * @param  list<string>  $columns  with `project_id` and `number`, which the key is made from
     * @return Collection<string, Issue>
     */
    public static function findManyByIdentifier(array $identifiers, array $columns = ['*']): Collection
    {
        $numbers = [];

        foreach ($identifiers as $identifier) {
            $parts = self::identifierParts($identifier);

            if ($parts !== null) {
                $numbers[$parts[0]][] = $parts[1];
            }
        }

        if ($numbers === []) {
            return new Collection;
        }

        return self::query()
            ->where(function (Builder $query) use ($numbers): void {
                foreach ($numbers as $key => $wanted) {
                    $query->orWhere(fn (Builder $issue) => $issue->whereIn('number', $wanted)->whereRelation('project', 'key', $key));
                }
            })
            ->with('project')
            ->get($columns)
            ->keyBy(fn (self $issue): string => $issue->identifier());
    }

    /**
     * An identifier's project key and number. Null when it isn't `KEY-<number>`, or the number is too big for the column.
     *
     * @return array{string, int}|null
     */
    private static function identifierParts(string $identifier): ?array
    {
        if (preg_match('/^([a-z][a-z0-9]*)-([0-9]+)\z/i', $identifier, $matches) !== 1) {
            return null;
        }

        // A string of digits past PHP's own limit casts to PHP_INT_MAX, so it's caught here too.
        $number = (int) $matches[2];

        return $number > self::NUMBER_MAX ? null : [Project::normaliseKey($matches[1]), $number];
    }

    /**
     * The issue's status changes, oldest first.
     *
     * @return HasMany<IssueStatusChange, $this>
     */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(IssueStatusChange::class)->orderBy('id');
    }

    /**
     * The changes to the issue's other fields, oldest first. It isn't called `changes`, which Eloquent already uses.
     *
     * @return HasMany<IssueChange, $this>
     */
    public function fieldChanges(): HasMany
    {
        return $this->hasMany(IssueChange::class)->orderBy('id');
    }
}
