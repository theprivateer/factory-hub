<?php

namespace App\Actions\Linear;

use App\Actions\Labels\EnsureLabelsCanBeAdded;
use App\Contracts\Actor;
use App\Enums\IssueField;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Label;
use App\Models\LinearRecord;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Brings Linear's issues into Hub with their numbers, and everything about them but their parents and links, which
 * ImportIssueLinks does once they're all there. Archived ones come too, and those in Linear's trash are left out.
 *
 * Each is the issue it became before, by its id in Linear only, or else a new one. Every one is compared with Linear's on
 * every run, and only what differs is written, as Linear's `updatedAt` doesn't move with every change.
 *
 * It writes with the models rather than Hub's own actions, which give the next number and today's times, so it keeps their
 * rules itself: a number is one issue's, an initiative is in the issue's project, a pick-one group gives one label, and what
 * changes in an issue Hub had before is in its history, by the admin at the time of the run.
 *
 * @phpstan-import-type LinearLabel from LinearApi
 * @phpstan-import-type LinearIssue from LinearApi
 *
 * @phpstan-type Maker 'caitlin'|'capture'|'admin'
 * @phpstan-type Wanted array{
 *     project: Project,
 *     identifier: string,
 *     attributes: array<string, mixed>,
 *     initiative: Initiative|null,
 *     labels: array<int, string>,
 *     maker: Maker,
 *     reporterFrom: 'label'|'footer'|'default',
 * }
 */
class ImportIssues
{
    /** How many of Hub's issues are in memory at once. */
    private const int CHUNK = 200;

    /** The programs that can have made an issue, by their names in Hub. */
    private const array PROGRAMS = ['caitlin' => 'Caitlin', 'capture' => 'Capture processor'];

    /** The label on a report sent through Caitlin. This or the footer is enough, as neither is sure to be there. */
    private const string REPORT_LABEL = 'user-reported';

    private const string CAPTURE_LABEL = 'voice-memo';

    private const array TIMES = ['created_at', 'updated_at', 'started_at', 'completed_at'];

    public function __construct(
        private FindReporters $reporters,
        private ImportLabels $labels,
        private ImportIssueLinks $links,
        private EnsureLabelsCanBeAdded $ensureLabelsCanBeAdded,
    ) {}

    /**
     * Call it in a transaction that's rolled back if the report has problems, with every project and issue locked.
     *
     * @param  User  $admin  who makes the changes, and the issues that no program made
     * @param  list<LinearIssue>  $all
     * @param  array<string, Project>  $projects  by the team's id in Linear
     * @param  list<LinearLabel>  $linearLabels
     * @param  array<string, Label|null>  $labels  by the label's id in Linear, null for one that was left out
     * @param  array<string, array<int, Initiative>>  $initiatives  by the project's id in Linear, then by the id of Hub's
     * @return array<string, Issue> by the issue's id in Linear: those in this run, with their projects and only the columns
     *                              `id`, `project_id`, `number`, `status` and `parent_id`. A new one's `wasRecentlyCreated`
     *                              is true
     */
    public function handle(User $admin, array $all, array $projects, array $linearLabels, array $labels, array $initiatives, ImportReport $report): array
    {
        $at = CarbonImmutable::now();
        $inHub = Issue::query()->toBase()->orderBy('id')->get(['id', 'project_id', 'number'])->keyBy('id')->all();
        // A row can outlive its issue, which is then made again.
        $remembered = array_filter(LinearRecord::idsOf(Issue::class), fn (int $id): bool => isset($inHub[$id]));

        $taken = $this->taken($all, $projects, $report);
        $this->noteLeftBehind($all, $taken, $remembered, $inHub, $report);

        $programs = array_map(Program::findByName(...), self::PROGRAMS);
        $wanted = $this->wanted($admin, $taken, $projects, $linearLabels, $labels, $initiatives, $remembered, $programs, $report);
        [$existing, $new] = $this->placed($wanted, $remembered, $inHub, $report);

        foreach (array_chunk($existing, self::CHUNK) as $ids) {
            $issues = $this->inHub(array_map(fn (string $id): int => $remembered[$id], $ids));

            foreach ($ids as $id) {
                $this->bringInLine($issues[$remembered[$id]], $wanted[$id], $admin, $programs, $at, $report);
            }
        }

        $made = [];

        foreach ($new as $id) {
            $issue = $this->make($wanted[$id], $admin, $programs, $at, $report);
            LinearRecord::remember([$id], $issue);
            $made[$id] = $issue->id;
        }

        $this->raiseCounters($all, $projects, $report);

        return $this->broughtIn([...array_intersect_key($remembered, array_flip($existing)), ...$made], $made);
    }

    /**
     * The issues Hub takes, the oldest first, so that Hub's ids follow.
     *
     * @param  list<LinearIssue>  $all
     * @param  array<string, Project>  $projects
     * @return array<string, LinearIssue> by id
     */
    private function taken(array $all, array $projects, ImportReport $report): array
    {
        $taken = [];
        $order = [];

        foreach ($all as $issue) {
            $reason = match (true) {
                $issue['trashed'] === true => "in Linear's trash",
                ! isset($projects[$issue['team']['id']]) => "the team isn't among those Linear gave",
                default => null,
            };

            if ($reason !== null) {
                $report->skipIssue($this->identifier($issue), $reason);

                continue;
            }

            $taken[$issue['id']] = $issue;
            $order[$issue['id']] = [CarbonImmutable::parse($issue['createdAt'])->getPreciseTimestamp(3), $issue['id']];
        }

        uksort($taken, fn (string $one, string $other): int => $order[$one] <=> $order[$other]);

        return $taken;
    }

    /**
     * Say which issues an earlier run brought in that this one leaves as they are.
     *
     * @param  list<LinearIssue>  $all
     * @param  array<string, LinearIssue>  $taken
     * @param  array<string, int>  $remembered
     * @param  array<int, stdClass>  $inHub
     */
    private function noteLeftBehind(array $all, array $taken, array $remembered, array $inHub, ImportReport $report): void
    {
        $left = array_diff_key($remembered, $taken);

        if ($left === []) {
            return;
        }

        $given = array_column($all, 'trashed', 'id');
        $keys = Project::query()->pluck('key', 'id');

        foreach ($left as $linearId => $id) {
            $report->noteIssue("{$keys[$inHub[$id]->project_id]}-{$inHub[$id]->number}", match (true) {
                ! array_key_exists($linearId, $given) => "not in Linear any more, or the key can't see it. Left as it is.",
                $given[$linearId] === true => "in Linear's trash now. Left as it is.",
                default => "in a team that isn't among those Linear gave. Left as it is.",
            });
        }
    }

    /**
     * Each issue as Hub should have it, without those that break a rule of Hub's.
     *
     * @param  array<string, LinearIssue>  $taken
     * @param  array<string, Project>  $projects
     * @param  list<LinearLabel>  $linearLabels
     * @param  array<string, Label|null>  $labels
     * @param  array<string, array<int, Initiative>>  $initiatives
     * @param  array<string, int>  $remembered
     * @param  array<'caitlin'|'capture', Program|null>  $programs
     * @return array<string, Wanted>
     */
    private function wanted(User $admin, array $taken, array $projects, array $linearLabels, array $labels, array $initiatives, array $remembered, array $programs, ImportReport $report): array
    {
        $identifiers = array_map(fn (array $issue): string => "{$projects[$issue['team']['id']]->key}-{$issue['number']}", $taken);
        $reporterNames = $this->labels->reporterNames($linearLabels);
        $reporters = $this->reporters->handle($admin, $taken, $reporterNames, $identifiers, $report);
        $labelNames = array_map(fn (string $name): string => mb_strtolower(trim($name)), array_column($linearLabels, 'name', 'id'));
        $labels = $this->labelsById($labels);
        $duplicates = $this->links->duplicates($taken, $remembered);
        $missing = [];
        $wanted = [];

        foreach ($taken as $id => $issue) {
            $identifier = $identifiers[$id];
            $project = $projects[$issue['team']['id']];
            $title = Issue::normaliseTitle($issue['title']);
            $status = $this->status($issue);
            $issueLabels = $this->labelsOf($issue, $labels, $reporterNames, $identifier, $report);
            $reporter = $reporters[$id] ?? null;
            $isRefused = $issueLabels === null || $reporter === null;

            if ($title === '' || mb_strlen($title) > 255) {
                $report->refuseIssue('the title is empty or longer than 255 characters.', $identifier);
                $isRefused = true;
            }

            if ($status === null) {
                $report->refuseIssue("Hub has no status \"{$issue['state']['name']}\" ({$issue['state']['type']}).", $identifier);
                $isRefused = true;
            }

            if ($isRefused) {
                continue;
            }

            if ($status === IssueStatus::Duplicate && ! isset($duplicates[$id])) {
                $report->noteIssue($identifier, 'a duplicate in Linear, but not of an issue that Hub has, so it became Canceled.');
                $status = IssueStatus::Canceled;
            }

            $initiative = $issue['project'] === null ? null : $initiatives[$issue['project']['id']][$project->id] ?? null;

            if ($issue['project'] !== null && $initiative === null) {
                $report->noteIssue($identifier, "its project in Linear isn't an initiative here, so it has none.");
            }

            $maker = $this->maker(array_intersect_key($labelNames, array_flip($issue['labelIds'])), $reporter['hasFooter']);

            if ($maker === 'caitlin' && $reporter['from'] === 'default') {
                $report->noteIssue($identifier, "a report from Caitlin that names nobody, so it's from you.");
            }

            if ($maker !== 'admin' && $programs[$maker] === null && ! isset($remembered[$id])) {
                $missing[$maker] = self::PROGRAMS[$maker];
            }

            $wanted[$id] = [
                'project' => $project,
                'identifier' => $identifier,
                'attributes' => [
                    'project_id' => $project->id,
                    'number' => $issue['number'],
                    'title' => $title,
                    'description' => $this->description($issue),
                    'status' => $status,
                    'priority' => IssuePriority::from($issue['priority']),
                    'reporter_id' => $reporter['person']->id,
                    'initiative_id' => $initiative?->id,
                    'created_at' => $this->time($issue['createdAt']),
                    'updated_at' => $this->time($issue['updatedAt']),
                    'started_at' => $this->time($issue['startedAt']),
                    'completed_at' => $this->time($issue['completedAt']),
                ],
                'initiative' => $initiative,
                'labels' => $issueLabels,
                'maker' => $maker,
                'reporterFrom' => $reporter['from'],
            ];
        }

        foreach ($missing as $name) {
            // Not made here: if it's there under another name, there would be two.
            $report->refuseAll("Hub has no program called {$name}. Make it with program:create.");
        }

        return $missing === [] ? $wanted : array_intersect_key($wanted, $remembered);
    }

    /**
     * Put each in the place of its project and number: first those that have moved, each once nothing holds its new number,
     * then the rest of those Hub has, and then the new ones. One whose number another issue keeps is refused.
     *
     * @param  array<string, Wanted>  $wanted
     * @param  array<string, int>  $remembered
     * @param  array<int, stdClass>  $inHub
     * @return array{list<string>, list<string>} ids in Linear, of those Hub has and of the new ones, in the order to save them
     */
    private function placed(array $wanted, array $remembered, array $inHub, ImportReport $report): array
    {
        $places = array_map(fn (stdClass $issue): string => "{$issue->project_id}/{$issue->number}", $inHub);
        $holders = array_flip($places);
        $wantedPlaces = array_map(fn (array $issue): string => "{$issue['attributes']['project_id']}/{$issue['attributes']['number']}", $wanted);

        $existing = array_intersect_key($wantedPlaces, $remembered);
        $moving = array_filter($existing, fn (string $place, string $id): bool => $places[$remembered[$id]] !== $place, ARRAY_FILTER_USE_BOTH);
        $staying = array_diff_key($existing, $moving);
        $moved = [];

        do {
            $free = array_filter($moving, fn (string $place): bool => ! isset($holders[$place]));

            foreach ($free as $id => $place) {
                // Two can want the same one.
                if (! isset($holders[$place])) {
                    unset($holders[$places[$remembered[$id]]], $moving[$id]);
                    $holders[$place] = $remembered[$id];
                    $moved[] = $id;
                }
            }
        } while ($free !== [] && $moving !== []);

        $new = [];

        foreach (array_diff_key($wantedPlaces, $existing) as $id => $place) {
            if (isset($holders[$place])) {
                $moving[$id] = $place;
            } else {
                $holders[$place] = 0;
                $new[] = $id;
            }
        }

        foreach (array_keys($moving) as $id) {
            $report->refuseIssue('Hub already has another issue with this number.', $wanted[$id]['identifier']);
        }

        return [[...$moved, ...array_keys($staying)], $new];
    }

    /**
     * Hub's issues, with their labels. `search` is left out, as it's as long as the text.
     *
     * @param  list<int>  $ids
     * @return array<int, Issue> by id
     */
    private function inHub(array $ids): array
    {
        return Issue::query()
            ->select(['id', 'project_id', 'number', 'title', 'description', 'status', 'priority', 'reporter_id', 'initiative_id', 'parent_id', 'actor_type', 'actor_id', ...self::TIMES])
            ->with(['project', 'labels', 'initiative:id,name'])
            ->whereKey($ids)
            ->orderBy('id')
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * Write what differs from Linear, and keep it in the issue's history. Who made it stays.
     *
     * @param  Wanted  $wanted
     * @param  array<'caitlin'|'capture', Program|null>  $programs
     */
    private function bringInLine(Issue $issue, array $wanted, User $admin, array $programs, CarbonImmutable $at, ImportReport $report): void
    {
        $report->countReporter($wanted['reporterFrom']);
        $report->countMaker($this->makerOf($issue, $programs));

        $before = $issue->identifier();
        [$title, $status, $priority, $reporterId, $initiative] = [$issue->title, $issue->status, $issue->priority, $issue->reporter_id, $issue->initiative];

        $issue->forceFill($wanted['attributes']);
        $changed = $issue->getDirty();

        // Otherwise today's date goes over Linear's. It comes after the rest, as `created_at` and `updated_at` are compared
        // as times only while it's on.
        $issue->timestamps = false;
        $issue->save();

        $fields = [];

        if (isset($changed['project_id']) || isset($changed['number'])) {
            $report->moveIssue($before, $wanted['identifier']);
            $fields[] = 'number';
        }

        if (isset($changed['title'])) {
            $issue->recordChange(IssueField::Title, $title, $issue->title, $admin, $at);
            $fields[] = 'title';
        }

        if (array_key_exists('description', $changed)) {
            $issue->keepDescriptionVersion($issue->description, $admin, $at);
            $fields[] = 'description';
        }

        if (isset($changed['status'])) {
            $issue->keepStatusChange($status, $issue->status, $admin, $at);
            $fields[] = 'status';
        }

        if (isset($changed['priority'])) {
            $issue->recordChange(IssueField::Priority, $priority->label(), $issue->priority->label(), $admin, $at);
            $fields[] = 'priority';
        }

        if (isset($changed['reporter_id'])) {
            $names = User::query()->whereKey([$reporterId, $issue->reporter_id])->pluck('name', 'id');
            $issue->recordChange(IssueField::Reporter, $names[$reporterId], $names[$issue->reporter_id], $admin, $at);
            $fields[] = 'reporter';
        }

        if (array_key_exists('initiative_id', $changed)) {
            $issue->recordChange(IssueField::Initiative, $initiative?->name, $wanted['initiative']?->name, $admin, $at);
            $fields[] = 'initiative';
        }

        if ($this->changeLabels($issue, $wanted['labels'], $admin, $at)) {
            $fields[] = 'labels';
        }

        if (array_intersect_key($changed, array_flip(self::TIMES)) !== []) {
            $fields[] = ImportReport::TIMES;
        }

        $report->keepIssue($wanted['identifier'], $fields);
    }

    /**
     * @param  array<int, string>  $wanted  their names, by their ids in Hub
     */
    private function changeLabels(Issue $issue, array $wanted, User $admin, CarbonImmutable $at): bool
    {
        $current = $issue->labels->sortBy('id')->pluck('name', 'id')->all();
        $removing = array_diff_key($current, $wanted);
        $adding = array_diff_key($wanted, $current);

        if ($removing !== []) {
            $issue->labels()->detach(array_keys($removing));
        }

        foreach ($removing as $name) {
            $issue->recordChange(IssueField::Label, $name, null, $admin, $at);
        }

        if ($adding !== []) {
            $issue->labels()->attach(array_keys($adding));

            foreach ($adding as $name) {
                $issue->recordChange(IssueField::Label, null, $name, $admin, $at);
            }
        }

        return $removing !== [] || $adding !== [];
    }

    /**
     * Make an issue as Linear has it now. Its history starts with its status and version 1 of its description, both by the
     * admin at the time of the run, which is when Hub learnt of them: the program that made it didn't move it.
     *
     * @param  Wanted  $wanted
     * @param  array<'caitlin'|'capture', Program|null>  $programs
     */
    private function make(array $wanted, User $admin, array $programs, CarbonImmutable $at, ImportReport $report): Issue
    {
        $maker = $wanted['maker'] === 'admin' ? $admin : $programs[$wanted['maker']] ?? $admin;

        $issue = (new Issue)->forceFill($wanted['attributes'])->setActor($maker);
        $issue->timestamps = false;
        $issue->save();

        $issue->keepStatusChange(null, $issue->status, $admin, $at);
        $issue->keepDescriptionVersion($issue->description, $admin, $at);

        if ($wanted['labels'] !== []) {
            $issue->labels()->attach(array_keys($wanted['labels']));
        }

        $report->makeIssue($wanted['project']->key, $issue->number);
        $report->countReporter($wanted['reporterFrom']);
        $report->countMaker($wanted['maker']);

        return $issue;
    }

    /**
     * Have each project carry on after the highest number that Linear has used there, so that none is ever another issue's.
     * Those in the trash count, and so do the numbers that issues had before they moved to another team, which Linear gives
     * only as identifiers: one that names no project of Hub's is passed over.
     *
     * @param  list<LinearIssue>  $all
     * @param  array<string, Project>  $projects
     */
    private function raiseCounters(array $all, array $projects, ImportReport $report): void
    {
        $inHub = Project::query()->orderBy('id')->get()->keyBy('key');
        $highest = [];

        foreach ($all as $issue) {
            $used = array_map(Issue::identifierParts(...), $issue['previousIdentifiers']);

            if (isset($projects[$issue['team']['id']])) {
                $used[] = [$projects[$issue['team']['id']]->key, $issue['number']];
            }

            foreach (array_filter($used) as [$key, $number]) {
                $highest[$key] = max($highest[$key] ?? 0, $number);
            }
        }

        foreach ($inHub->intersectByKeys($highest) as $key => $project) {
            if ($project->raiseLastIssueNumber($highest[$key])) {
                $report->savedUnlisted();
            }
        }
    }

    /**
     * @param  array<string, int>  $ids  in Hub, by the id in Linear
     * @param  array<string, int>  $made  those of them that are new
     * @return array<string, Issue>
     */
    private function broughtIn(array $ids, array $made): array
    {
        $issues = [];

        foreach (array_chunk($ids, self::CHUNK, preserve_keys: true) as $chunk) {
            $found = $this->links->bareIssues(array_values($chunk));

            foreach ($chunk as $linearId => $id) {
                $issue = $found[$id];
                $issue->wasRecentlyCreated = isset($made[$linearId]);
                $issues[$linearId] = $issue;
            }
        }

        return $issues;
    }

    /**
     * By name and type together, as In Progress and In Review have the same type.
     *
     * @param  LinearIssue  $issue
     */
    private function status(array $issue): ?IssueStatus
    {
        $name = mb_strtolower(trim($issue['state']['name']));

        return array_find(
            IssueStatus::cases(),
            fn (IssueStatus $status): bool => mb_strtolower($status->label()) === $name && $status->type()->value === $issue['state']['type'],
        );
    }

    /**
     * The labels that Linear's ids stand for in Hub, each with its group. One that's been retired in Linear since an earlier
     * run has no label from this run, but Hub still has what it became, which stays on old issues.
     *
     * @param  array<string, Label|null>  $labels
     * @return array<string, Label|null> by the label's id in Linear, null for one that was left out
     */
    private function labelsById(array $labels): array
    {
        $inHub = Label::query()->with('group')->orderBy('id')->get()->keyBy('id');
        $ids = array_replace(array_map(fn (?Label $label): ?int => $label?->id, $labels), LinearRecord::idsOf(Label::class));

        // What this run gave is remembered too, so nothing it knows is lost here.
        return array_map(
            fn (?int $id): ?Label => $inHub->get($id ?? 0),
            array_filter($ids, fn (?int $id, string $linearId): bool => array_key_exists($linearId, $labels) || $inHub->has($id ?? 0), ARRAY_FILTER_USE_BOTH),
        );
    }

    /**
     * @param  LinearIssue  $issue
     * @param  array<string, Label|null>  $labels
     * @param  array<string, string>  $reporterNames
     * @return array<int, string>|null their names by their ids in Hub, in id order, or null when they break a rule
     */
    private function labelsOf(array $issue, array $labels, #[\SensitiveParameter] array $reporterNames, string $identifier, ImportReport $report): ?array
    {
        $found = [];

        foreach ($issue['labelIds'] as $id) {
            // The reporter is a person in Hub.
            if (isset($reporterNames[$id])) {
                continue;
            }

            if (! array_key_exists($id, $labels)) {
                $report->noteIssue($identifier, "a label that wasn't brought in was left off.");
            } elseif ($labels[$id] !== null) {
                $found[$labels[$id]->id] = $labels[$id];
            }
        }

        ksort($found);

        // A retired label can't be added to an issue, but stays on one that has it.
        [$retired, $active] = (new Collection($found))->partition(fn (Label $label): bool => $label->isRetired());

        try {
            $this->ensureLabelsCanBeAdded->handle(new Collection($retired->all()), new Collection($active->all()));
        } catch (ValidationException $exception) {
            // The message names labels and their group.
            $names = [...array_column($found, 'name'), ...array_map(fn (Label $label): string => (string) $label->group?->name, $found)];

            foreach (Arr::flatten($exception->errors()) as $message) {
                $report->refuseIssue($report->withoutReporters($message, ...$names), $identifier);
            }

            return null;
        }

        return array_map(fn (Label $label): string => $label->name, $found);
    }

    /**
     * Who made an issue, from its footer and its labels, which are by their names in Linear, in lower case.
     *
     * @param  array<string, string>  $labelNames
     * @return Maker
     */
    private function maker(#[\SensitiveParameter] array $labelNames, bool $hasFooter): string
    {
        return match (true) {
            $hasFooter, in_array(self::REPORT_LABEL, $labelNames, true) => 'caitlin',
            in_array(self::CAPTURE_LABEL, $labelNames, true) => 'capture',
            default => 'admin',
        };
    }

    /**
     * Who made an issue that Hub has.
     *
     * @param  array<'caitlin'|'capture', Program|null>  $programs
     * @return Maker
     */
    private function makerOf(Issue $issue, array $programs): string
    {
        $isBy = fn (?Actor $actor): bool => $actor !== null && $issue->actor_type === $actor->getMorphClass() && $issue->actor_id === $actor->getKey();

        return match (true) {
            $isBy($programs['caitlin']) => 'caitlin',
            $isBy($programs['capture']) => 'capture',
            default => 'admin',
        };
    }

    /**
     * Linear's description in Hub's terms. What's saved as the description is read only here.
     *
     * @param  LinearIssue  $issue
     */
    private function description(array $issue): ?string
    {
        return Issue::normaliseDescription($issue['description']);
    }

    /**
     * A time as Hub keeps it: in UTC, without the fraction of a second.
     */
    private function time(?string $time): ?CarbonImmutable
    {
        return $time === null ? null : CarbonImmutable::parse($time)->utc()->startOfSecond();
    }

    /**
     * For an issue with no project in Hub.
     *
     * @param  LinearIssue  $issue
     */
    private function identifier(array $issue): string
    {
        return Project::normaliseKey($issue['team']['key'])."-{$issue['number']}";
    }
}
