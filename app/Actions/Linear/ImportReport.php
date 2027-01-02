<?php

namespace App\Actions\Linear;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What an import from Linear made, changed and skipped, and any problems, which mean that nothing was saved. It's
 * printed, so it holds names and the fields that changed, and never a summary, a description or an id.
 */
class ImportReport
{
    public const string PROJECTS = 'Projects';

    public const string GROUPS = 'Label groups';

    public const string LABELS = 'Labels';

    public const string INITIATIVES = 'Initiatives';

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

    /**
     * @param  int  $teams  how many Linear gave
     * @param  int  $labels  how many Linear gave, groups included
     * @param  int  $projects  how many Linear gave
     */
    public function __construct(private readonly int $teams, private readonly int $labels, private readonly int $projects = 0) {}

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
                $this->refuse($kind, $name, $message);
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
            $this->made[$kind][] = $name;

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
        $this->changed[$kind][] = "{$name} (".implode(', ', $what).')';
    }

    /**
     * Something of Linear's that was left out on purpose.
     */
    public function skip(string $kind, string $name, string $reason): void
    {
        $this->skipped[$kind][] = "{$name} ({$reason})";
    }

    public function note(string $kind, string $name, string $note): void
    {
        $this->notes[] = Str::singular($kind)." {$name}: {$note}";
    }

    public function refuse(string $kind, string $name, string $reason): void
    {
        $this->problems[] = Str::singular($kind)." {$name}: {$reason}";
    }

    /**
     * A problem that isn't with any one thing of Linear's.
     */
    public function refuseAll(string $reason): void
    {
        $this->problems[] = $reason;
    }

    /**
     * @return list<string>
     */
    public function problems(): array
    {
        return $this->problems;
    }

    public function changedNothing(): bool
    {
        return $this->made === [] && $this->changed === [];
    }

    public function read(): string
    {
        return "Read from Linear: {$this->teams} ".Str::plural('team', $this->teams).", {$this->labels} labels and groups, {$this->projects} ".Str::plural('project', $this->projects).'.';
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

        if ($this->notes !== []) {
            $lines[] = 'Notes:';

            foreach ($this->notes as $note) {
                $lines[] = "  {$note}";
            }
        }

        return $lines;
    }
}
