<?php

namespace App\Actions\Linear;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * What an import from Linear made, changed and skipped, and any problems, which mean that nothing was saved. It's
 * printed, so it holds names and the fields that changed, and never a summary, a description or an id.
 *
 * Issues have methods of their own, as there are many: one is named by its identifier only, never its title or a person,
 * and those skipped, noted or refused for one reason share a line.
 */
class ImportReport
{
    public const string PROJECTS = 'Projects';

    public const string GROUPS = 'Label groups';

    public const string LABELS = 'Labels';

    public const string INITIATIVES = 'Initiatives';

    /** What a change to an issue's times is called. */
    public const string TIMES = 'times';

    /** How many identifiers a line has at most. */
    private const int IDENTIFIERS = 20;

    /** How many issues have a line of their own, as changed or as moved. */
    private const int ISSUE_LINES = 50;

    /** What each column is called in the report. A change to any other isn't reported. */
    private const array FIELDS = [
        'name' => 'name',
        'key' => 'key',
        'type' => 'type',
        'colour' => 'colour',
        'summary' => 'summary',
        'status' => 'status',
        'description' => 'description',
        'label_group_id' => 'group',
    ];

    /** @var array<string, list<string>> by kind */
    private array $made = [];

    /** @var array<string, list<string>> by kind */
    private array $changed = [];

    /** @var array<string, int> by kind */
    private array $unchanged = [];

    /** @var array<string, list<string>> by kind */
    private array $skipped = [];

    /** @var list<string> */
    private array $notes = [];

    /** @var list<string> */
    private array $problems = [];

    /** @var array<string, non-empty-list<int>> their numbers, by their project's key */
    private array $madeIssues = [];

    /** @var array<string, array<string, true>> what changed, by identifier. Empty for an unchanged one */
    private array $keptIssues = [];

    /** @var array<string, string> what each is now, by what it was */
    private array $movedIssues = [];

    /** @var array<string, array<string, true>> identifiers, by reason */
    private array $skippedIssues = [];

    /** @var array<string, array<string, true>> identifiers, by note */
    private array $issueNotes = [];

    /** @var array<string, array<string, true>> identifiers, by reason */
    private array $issueProblems = [];

    /** @var array{made: int, removed: int, unchanged: int} */
    private array $links = ['made' => 0, 'removed' => 0, 'unchanged' => 0];

    /** @var array{label: int, footer: int, default: int} */
    private array $reporters = ['label' => 0, 'footer' => 0, 'default' => 0];

    /** @var array{caitlin: int, capture: int, admin: int} */
    private array $makers = ['caitlin' => 0, 'capture' => 0, 'admin' => 0];

    private bool $hasSavedUnlisted = false;

    /** @var array<array-key, true> by name, in lower case */
    private array $reporterNames = [];

    /**
     * @param  int  $teams  how many Linear gave
     * @param  int  $labels  how many Linear gave, groups included
     * @param  int  $projects  how many Linear gave
     * @param  int  $issues  how many Linear gave
     */
    public function __construct(private readonly int $teams, private readonly int $labels, private readonly int $projects = 0, private readonly int $issues = 0) {}

    /**
     * Keep these names, of the people Linear's Reporter labels stand for, out of every line about a label or a group. Call
     * it before anything else.
     *
     * @param  list<string>  $names
     */
    public function hideReporters(#[SensitiveParameter] array $names): void
    {
        $this->reporterNames = array_fill_keys(array_map($this->lowered(...), $names), true);
    }

    /**
     * Text that quotes names of labels or groups, without any that are a reporter's.
     */
    public function withoutReporters(#[SensitiveParameter] string $text, #[SensitiveParameter] string ...$names): string
    {
        $hidden = array_filter($names, fn (string $name): bool => isset($this->reporterNames[$this->lowered($name)]));

        return strtr($text, array_fill_keys(array_map(trim(...), $hidden), '(a name in Reporter)'));
    }

    /**
     * Do something with one of Hub's actions. If the action refuses, that's a problem, and the import carries on to find
     * any others.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $do
     * @return TResult|null null when it was refused
     */
    public function attempt(string $kind, string $name, Closure $do): mixed
    {
        try {
            return $do();
        } catch (ValidationException $exception) {
            foreach (Arr::flatten($exception->errors()) as $message) {
                $this->refuse($kind, $name, $this->isOfLabels($kind) ? $this->withoutReporters($message, $name) : $message);
            }

            return null;
        }
    }

    /**
     * Save something with one of Hub's actions, and keep what came of it or why it was refused.
     *
     * @template TRecord of Model
     *
     * @param  TRecord|null  $existing  null for a new one
     * @param  Closure(): TRecord  $save
     * @return TRecord|null null when it was refused
     */
    public function save(string $kind, string $name, ?Model $existing, Closure $save): ?Model
    {
        $before = $existing?->getAttributes();

        $saved = $this->attempt($kind, $name, $save);

        if ($saved === null) {
            return null;
        }

        if ($before === null) {
            $this->made[$kind][] = $this->shown($kind, $name);

            return $saved;
        }

        $after = $saved->getAttributes();
        $fields = array_values(array_filter(
            self::FIELDS,
            fn (string $column): bool => ($before[$column] ?? null) !== ($after[$column] ?? null),
            ARRAY_FILTER_USE_KEY,
        ));

        if ($fields === []) {
            $this->unchanged[$kind] = ($this->unchanged[$kind] ?? 0) + 1;
        } else {
            $this->change($kind, $name, $fields);
        }

        return $saved;
    }

    /**
     * @param  non-empty-list<string>  $what
     */
    public function change(string $kind, string $name, array $what): void
    {
        $this->changed[$kind][] = "{$this->shown($kind, $name)} (".implode(', ', $what).')';
    }

    /**
     * Something of Linear's that was left out on purpose.
     */
    public function skip(string $kind, string $name, string $reason): void
    {
        $this->skipped[$kind][] = "{$this->shown($kind, $name)} ({$reason})";
    }

    public function note(string $kind, string $name, string $note): void
    {
        $this->notes[] = Str::singular($kind)." {$this->shown($kind, $name)}: {$note}";
    }

    public function refuse(string $kind, string $name, string $reason): void
    {
        $this->problems[] = Str::singular($kind)." {$this->shown($kind, $name)}: {$reason}";
    }

    /**
     * A problem that isn't with any one thing of Linear's.
     */
    public function refuseAll(string $reason): void
    {
        $this->problems[] = $reason;
    }

    public function makeIssue(string $key, int $number): void
    {
        $this->madeIssues[$key][] = $number;
    }

    /**
     * An issue that Hub had before this run, and what changed in it. Call it again to add to that.
     *
     * @param  list<string>  $fields  empty when nothing did
     */
    public function keepIssue(string $identifier, array $fields): void
    {
        $this->keptIssues[$identifier] = ($this->keptIssues[$identifier] ?? []) + array_fill_keys($fields, true);
    }

    public function moveIssue(string $from, string $to): void
    {
        $this->movedIssues[$from] = $to;
    }

    public function skipIssue(string $identifier, string $reason): void
    {
        $this->skippedIssues[$reason][$identifier] = true;
    }

    public function noteIssue(string $identifier, string $note): void
    {
        $this->issueNotes[$note][$identifier] = true;
    }

    /**
     * @param  string  ...$identifiers  several that are refused together get a line of their own
     */
    public function refuseIssue(string $reason, string ...$identifiers): void
    {
        if (count($identifiers) > 1) {
            $this->problems[] = $this->aboutIssues(array_values($identifiers), $reason);

            return;
        }

        foreach ($identifiers as $identifier) {
            $this->issueProblems[$reason][$identifier] = true;
        }
    }

    /**
     * @param  'made'|'removed'|'unchanged'  $what
     */
    public function countLink(string $what): void
    {
        $this->links[$what]++;
    }

    /**
     * @param  'label'|'footer'|'default'  $from
     */
    public function countReporter(string $from): void
    {
        $this->reporters[$from]++;
    }

    /**
     * @param  'caitlin'|'capture'|'admin'  $maker
     */
    public function countMaker(string $maker): void
    {
        $this->makers[$maker]++;
    }

    /**
     * Something was saved that has no line in the report, such as a counter, so this run isn't one that changed nothing.
     */
    public function savedUnlisted(): void
    {
        $this->hasSavedUnlisted = true;
    }

    /**
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = $this->problems;

        foreach ($this->issueProblems as $reason => $identifiers) {
            $problems[] = $this->aboutIssues(array_keys($identifiers), $reason);
        }

        return $problems;
    }

    public function changedNothing(): bool
    {
        return $this->made === []
            && $this->changed === []
            && $this->madeIssues === []
            && array_filter($this->keptIssues) === []
            && $this->links['made'] === 0
            && $this->links['removed'] === 0
            && ! $this->hasSavedUnlisted;
    }

    public function read(): string
    {
        return "Read from Linear: {$this->teams} ".Str::plural('team', $this->teams).", {$this->labels} labels and groups, {$this->projects} ".Str::plural('project', $this->projects).", {$this->issues} ".Str::plural('issue', $this->issues).'.';
    }

    /**
     * How many of each kind, then a line for each that isn't simply unchanged, then the notes.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = [];

        foreach ([self::PROJECTS, self::GROUPS, self::LABELS, self::INITIATIVES] as $kind) {
            $listed = [
                'made' => $this->made[$kind] ?? [],
                'changed' => $this->changed[$kind] ?? [],
                'skipped' => $this->skipped[$kind] ?? [],
            ];
            $unchanged = $this->unchanged[$kind] ?? 0;

            $lines[] = "{$kind}: ".count($listed['made']).' made, '.count($listed['changed'])." changed, {$unchanged} unchanged, ".count($listed['skipped']).' skipped.';

            foreach ($listed as $what => $names) {
                foreach ($names as $name) {
                    $lines[] = "  {$what}: {$name}";
                }
            }
        }

        array_push($lines, ...$this->issueLines());

        $notes = [...$this->notes, ...$this->movedLines()];

        foreach ($this->issueNotes as $note => $identifiers) {
            $notes[] = $this->aboutIssues(array_keys($identifiers), $note);
        }

        if ($notes !== []) {
            $lines[] = 'Notes:';

            foreach ($notes as $note) {
                $lines[] = "  {$note}";
            }
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function issueLines(): array
    {
        $changed = array_filter($this->keptIssues);
        $made = array_sum(array_map(count(...), $this->madeIssues));
        $unchanged = count($this->keptIssues) - count($changed);
        $skipped = array_sum(array_map(count(...), $this->skippedIssues));
        ksort($this->madeIssues);
        ksort($changed, SORT_NATURAL);

        $lines = ["Issues: {$made} made, ".count($changed)." changed, {$unchanged} unchanged, {$skipped} skipped."];

        foreach ($this->madeIssues as $key => $numbers) {
            [$lowest, $highest] = [min($numbers), max($numbers)];
            $range = $lowest === $highest ? "{$key}-{$lowest}" : "from {$key}-{$lowest} to {$key}-{$highest}";
            $lines[] = "  made in {$key}: ".count($numbers).", {$range}";
        }

        foreach (array_slice($changed, 0, self::ISSUE_LINES, true) as $identifier => $fields) {
            // Linear's times move with most changes, so they're only named alone.
            $named = array_diff(array_keys($fields), [self::TIMES]) ?: [self::TIMES];
            $lines[] = "  changed: {$identifier} (".implode(', ', $named).')';
        }

        if (count($changed) > self::ISSUE_LINES) {
            $lines[] = '  changed: and '.(count($changed) - self::ISSUE_LINES).' more';
        }

        foreach ($this->skippedIssues as $reason => $identifiers) {
            $lines[] = '  skipped: '.$this->listed(array_keys($identifiers))." ({$reason})";
        }

        $lines[] = "Links: {$this->links['made']} made, {$this->links['removed']} removed, {$this->links['unchanged']} unchanged.";
        $lines[] = "Reporters: {$this->reporters['label']} from a label, {$this->reporters['footer']} from a footer, {$this->reporters['default']} by default.";
        $lines[] = "Made by: {$this->makers['caitlin']} by Caitlin, {$this->makers['capture']} by the capture processor, {$this->makers['admin']} by you.";

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function movedLines(): array
    {
        ksort($this->movedIssues, SORT_NATURAL);
        $lines = [];

        foreach (array_slice($this->movedIssues, 0, self::ISSUE_LINES, true) as $from => $to) {
            $lines[] = "Issue {$from} is {$to} now.";
        }

        if (count($this->movedIssues) > self::ISSUE_LINES) {
            $lines[] = 'And '.(count($this->movedIssues) - self::ISSUE_LINES).' more have moved.';
        }

        return $lines;
    }

    /**
     * A name as it's printed. A project or an initiative can share one with a reporter, and is named all the same.
     */
    private function shown(string $kind, string $name): string
    {
        return $this->isOfLabels($kind) ? $this->withoutReporters($name, $name) : $name;
    }

    private function isOfLabels(string $kind): bool
    {
        return in_array($kind, [self::GROUPS, self::LABELS], true);
    }

    private function lowered(#[SensitiveParameter] string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /**
     * @param  list<string>  $identifiers
     */
    private function aboutIssues(array $identifiers, string $what): string
    {
        return Str::plural('Issue', count($identifiers))." {$this->listed($identifiers)}: {$what}";
    }

    /**
     * @param  list<string>  $identifiers
     */
    private function listed(array $identifiers): string
    {
        sort($identifiers, SORT_NATURAL);
        $more = count($identifiers) - self::IDENTIFIERS;

        return implode(', ', array_slice($identifiers, 0, self::IDENTIFIERS)).($more > 0 ? " and {$more} more" : '');
    }
}
