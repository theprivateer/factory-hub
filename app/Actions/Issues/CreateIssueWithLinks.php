<?php

namespace App\Actions\Issues;

use App\Actions\People\FindOrAddPerson;
use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Enums\IssueLinkType;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/**
 * Makes an issue with its links, for whoever asks (a person or a program), and finds or adds its reporter by email: all of
 * it, or none when any part is refused.
 *
 * It's for callers outside Hub, which may have to ask twice. One that gives a key of its own for the issue gets the same
 * issue back each time.
 */
class CreateIssueWithLinks
{
    /**
     * The most labels a caller can name for a new issue.
     */
    public const int MAX_LABELS = 20;

    /**
     * The longest key, name or address a caller can give, in characters.
     */
    public const int MAX_SHORT_TEXT = 255;

    /**
     * Only for making creation keys. Changing it would forget every key already used.
     */
    private const string KEY_NAMESPACE = '5d0c6f0e-0f0b-4c55-9a53-6f2b8f6f3c1e';

    public function __construct(
        private CreateIssue $createIssue,
        private LinkIssues $linkIssues,
        private FindOrAddPerson $findOrAddPerson,
    ) {}

    /**
     * @param  list<Label>  $labels
     * @param  list<array{type: IssueLinkType, issue: Issue}>  $links  each named from the new issue's end
     * @param  string|null  $reporterEmail  without one, it's the person asking or, for a program, the configured admin
     * @param  string|null  $reporterName  only for someone who isn't in Hub yet
     * @param  string|null  $key  the caller's own text for this one issue
     * @return array{issue: Issue, created: bool, personAdded: bool} the issue with its project, reporter, initiative,
     *                                                               labels.group, parent.project and links
     *
     * @throws ValidationException
     */
    public function handle(
        Actor $actor,
        Project $project,
        string $title,
        ?string $description = null,
        IssueStatus $status = IssueStatus::Triage,
        IssuePriority $priority = IssuePriority::None,
        ?Initiative $initiative = null,
        ?Issue $parent = null,
        array $labels = [],
        array $links = [],
        #[\SensitiveParameter] ?string $reporterEmail = null,
        #[\SensitiveParameter] ?string $reporterName = null,
        ?string $key = null,
    ): array {
        self::ensureReporterIsNamed($reporterEmail, $reporterName);

        if ($key !== null && trim($key) === '') {
            throw ValidationException::withMessages([
                'key' => "key can't be blank. Give your own text for this one issue, such as a report's number, or leave it out.",
            ]);
        }

        $creationKey = $key === null ? null : $this->creationKey($actor, $key);

        // Locks are taken in the order everything else takes them: project, issues, people. After a deadlock it's all tried
        // again, so everything is read again inside, and only ids are taken from what was given.
        return DB::transaction(function () use ($actor, $project, $title, $description, $status, $priority, $initiative, $parent, $labels, $links, $reporterEmail, $reporterName, $creationKey): array {
            $project = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();

            // Before the reporter, so that asking again adds nobody.
            $made = $creationKey === null ? null : Issue::query()->where('creation_key', $creationKey)->first();

            if ($made !== null) {
                $this->ensureSameIssue($made, $project, $title);

                return ['issue' => $this->read($made->id), 'created' => false, 'personAdded' => false];
            }

            $locked = Issue::lockTogether([$parent?->id, ...array_map(fn (array $link): int => $link['issue']->id, $links)]);
            $lockedFor = fn (Issue $named): Issue => $locked->get($named->id)
                ?? throw (new ModelNotFoundException)->setModel(Issue::class, [$named->id]);

            ['person' => $reporter, 'added' => $personAdded] = $this->reporter($actor, $reporterEmail, $reporterName);

            $issue = $this->createIssue->handle(
                actor: $actor,
                project: $project,
                reporter: $reporter,
                title: $title,
                description: $description,
                status: $status,
                priority: $priority,
                initiative: $initiative === null ? null : Initiative::query()->findOrFail($initiative->id),
                parent: $parent === null ? null : $lockedFor($parent),
                labels: $this->readLabels($labels),
                creationKey: $creationKey,
            );

            // The key was used in another project meanwhile, which this project's lock doesn't stop. Refused in here, so
            // that a person just added is undone.
            if (! $issue->wasRecentlyCreated) {
                throw $this->keyTaken($issue);
            }

            foreach ($links as $link) {
                $this->link($actor, $issue, $link['type'], $lockedFor($link['issue']));
            }

            return ['issue' => $this->read($issue->id), 'created' => true, 'personAdded' => $personAdded];
        }, attempts: 3);
    }

    /**
     * Refuse a blank address, which isn't the same as none, and a name with no address. No refusal repeats either, since
     * the name could be an address too. handle() does this; a caller can do it sooner, to refuse in its own order.
     *
     * @throws ValidationException
     */
    public static function ensureReporterIsNamed(#[\SensitiveParameter] ?string $email, #[\SensitiveParameter] ?string $name): void
    {
        if ($email !== null && User::normaliseEmail($email) === '') {
            throw ValidationException::withMessages(['reporter_email' => "reporter_email can't be blank. Leave it out for the usual reporter."]);
        }

        if ($name !== null && $email === null) {
            throw ValidationException::withMessages(['reporter_name' => 'reporter_name needs reporter_email, which is how Hub finds a person. Give both, or neither.']);
        }
    }

    /**
     * A UUID of the caller's key and who they are, so two callers never share one.
     */
    private function creationKey(Actor $actor, string $key): string
    {
        return Uuid::uuid5(self::KEY_NAMESPACE, "{$actor->getMorphClass()}:{$actor->getKey()}:{$key}")->toString();
    }

    /**
     * Refuse a key that has made something else, which would lose what's asked for now. The title can have been changed
     * since, so the first one counts too.
     *
     * @throws ValidationException
     */
    private function ensureSameIssue(Issue $made, Project $project, string $title): void
    {
        $firstTitle = $made->fieldChanges()->where('field', IssueField::Title)->first()?->old_value;

        if ($made->project_id !== $project->id || ! in_array(Issue::normaliseTitle($title), [$made->title, $firstTitle], true)) {
            throw $this->keyTaken($made);
        }
    }

    private function keyTaken(Issue $made): ValidationException
    {
        return ValidationException::withMessages([
            'key' => "That key has already made {$made->identifier()}. If this is the same issue, it's there already. If not, give another key.",
        ]);
    }

    /**
     * @return array{person: User, added: bool} the person locked
     *
     * @throws ValidationException
     */
    private function reporter(Actor $actor, #[\SensitiveParameter] ?string $email, #[\SensitiveParameter] ?string $name): array
    {
        if ($email !== null) {
            return $this->findOrAddPerson->handle($actor, $email, $name);
        }

        if ($actor instanceof User) {
            return ['person' => User::lockReporter($actor), 'added' => false];
        }

        $person = $this->findOrAddPerson->find((string) config('hub.admin.email'))
            ?? throw ValidationException::withMessages(['reporter' => 'Hub has no default reporter for programs. Give reporter_email.']);

        return ['person' => $person, 'added' => false];
    }

    /**
     * @param  list<Label>  $labels
     * @return Collection<int, Label>
     */
    private function readLabels(array $labels): Collection
    {
        return Label::query()->with('group')->whereKey(array_column($labels, 'id'))->orderBy('name')->get();
    }

    /**
     * @throws ValidationException
     */
    private function link(Actor $actor, Issue $issue, IssueLinkType $type, Issue $other): void
    {
        try {
            $this->linkIssues->handle($actor, $issue, $type, $other);
        } catch (ValidationException) {
            // All it can refuse for a new issue is a loop, and its message has the number that's about to be given back.
            throw ValidationException::withMessages([
                'link' => "These links go round in a loop: this issue can't both block {$other->identifier()} and be blocked by it, directly or through other issues.",
            ]);
        }
    }

    /**
     * What a reply shows, in queries that don't grow with the issue's links or labels.
     */
    private function read(int $id): Issue
    {
        $summary = fn ($query) => $query->select(['id', 'project_id', 'number', 'title', 'status']);

        return Issue::query()
            ->select(['id', 'project_id', 'number', 'title', 'status', 'priority', 'reporter_id', 'initiative_id', 'parent_id'])
            ->with([
                'project',
                'reporter',
                'initiative' => fn ($query) => $query->select(['id', 'name', 'status']),
                'parent' => $summary,
                'parent.project',
                'labels' => fn ($query) => $query->orderBy('name'),
                'labels.group',
                'outgoingLinks.relatedIssue' => $summary,
                'outgoingLinks.relatedIssue.project',
                'incomingLinks.issue' => $summary,
                'incomingLinks.issue.project',
            ])
            ->findOrFail($id);
    }
}
