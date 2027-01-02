<?php

namespace App\Actions\Linear;

use App\Actions\Labels\CreateLabel;
use App\Actions\Labels\CreateLabelGroup;
use App\Actions\Labels\RetireLabel;
use App\Actions\Labels\UpdateLabel;
use App\Actions\Labels\UpdateLabelGroup;
use App\Enums\LabelGroupType;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\LinearRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Brings Linear's labels and groups into Hub's one list. Labels with the same name, such as several teams' copies, become
 * one. Retired labels, and the Reporter group with its labels, are left out.
 *
 * Each label or group is the one in Hub with its name, or else one that it became before, or else a new one. As names are
 * matched first, two labels that swapped names in Linear each take the other's place in Hub, and no rename is ever to a
 * name that another label still has. Groups are saved before labels, so a label can take a name that a group gave up in
 * the same run, but a group that takes a label's old name is refused while Hub's label still has it.
 *
 * @phpstan-import-type LinearLabel from LinearApi
 *
 * @phpstan-type Copies non-empty-list<LinearLabel>
 */
class ImportLabels
{
    private const string RETIRED = 'retired in Linear';

    private const string IN_RETIRED_GROUP = 'its group is retired in Linear';

    private const string REPORTER = 'the reporter is a person in Hub';

    private const string REPORTER_GROUP = 'reporter';

    public function __construct(
        private CreateLabel $createLabel,
        private UpdateLabel $updateLabel,
        private RetireLabel $retireLabel,
        private CreateLabelGroup $createGroup,
        private UpdateLabelGroup $updateGroup,
    ) {}

    /**
     * Call it in a transaction that's rolled back if the report has problems.
     *
     * @param  list<LinearLabel>  $all  labels and groups
     * @return array<string, Label|null> by the label's id in Linear, null for one that was left out
     */
    public function handle(array $all, ImportReport $report): array
    {
        $inLinear = array_column($all, null, 'id');

        // What Hub had before this run.
        $hubGroups = LabelGroup::query()->orderBy('id')->get();
        $hubLabels = Label::query()->orderBy('id')->get();
        $groupIds = LinearRecord::idsOf(LabelGroup::class);
        $labelIds = LinearRecord::idsOf(Label::class);

        // A reporter's name isn't printed, nor the one that Hub has for a label that's a reporter's now.
        $reporters = $this->reporterNames($all);
        $report->hideReporters([
            ...array_values($reporters),
            ...array_values($hubGroups->only(array_intersect_key($groupIds, $reporters))->map(fn (LabelGroup $group): string => $group->name)->all()),
            ...array_values($hubLabels->only(array_intersect_key($labelIds, $reporters))->map(fn (Label $label): string => $label->name)->all()),
        ]);

        $this->refuseUnknownGroups($inLinear, $report);

        $leftOut = $this->leftOut($inLinear);

        foreach ($leftOut as $id => $reason) {
            $report->skip($this->kind($inLinear[$id]), isset($reporters[$id]) ? 'a label in Reporter' : trim($inLinear[$id]['name']), $reason);
        }

        $kept = array_diff_key($inLinear, $leftOut);
        $groups = $this->merged(array_filter($kept, fn (array $label): bool => $label['isGroup']));
        $labels = $this->merged(array_filter($kept, fn (array $label): bool => ! $label['isGroup']));

        $groupMatches = $this->matched($groups, $hubGroups, $groupIds);
        $labelMatches = $this->matched($labels, $hubLabels, $labelIds);

        $savedGroups = $this->saveGroups($groups, $groupMatches, $report);
        $savedLabels = $this->saveLabels($labels, $labelMatches, $inLinear, $savedGroups, $report);

        $names = $this->namesById([...array_values($groups), ...array_values($labels)]);
        $this->reviewUnmatched($hubGroups->diff($groupMatches), $groupIds, $names, $leftOut, $report);
        $this->reviewUnmatched($hubLabels->diff($labelMatches), $labelIds, $names, $leftOut, $report);

        return $savedLabels + array_map(
            fn (): null => null,
            array_filter($leftOut, fn (string $id): bool => ! $inLinear[$id]['isGroup'], ARRAY_FILTER_USE_KEY),
        );
    }

    /**
     * The people the labels in Linear's Reporter group name, for FindReporters. Retired ones count too.
     *
     * @param  list<LinearLabel>  $all  labels and groups
     * @return array<string, string> by the label's id in Linear
     */
    public function reporterNames(array $all): array
    {
        $inLinear = array_column($all, null, 'id');
        $labels = array_filter($inLinear, fn (array $label): bool => ! $label['isGroup'] && $this->isReporterGroup($this->parentOf($label, $inLinear)));

        return array_map(fn (array $label): string => trim($label['name']), $labels);
    }

    /**
     * A group that isn't in the answer, or isn't a group, would otherwise be lost without a word. Hub's groups hold only
     * labels. One that's retired itself is left out whatever its group, so it's passed over.
     *
     * @param  array<string, LinearLabel>  $inLinear
     */
    private function refuseUnknownGroups(array $inLinear, ImportReport $report): void
    {
        foreach ($inLinear as $label) {
            if ($label['parent'] === null || $label['retiredBy'] !== null) {
                continue;
            }

            if ($label['isGroup']) {
                $report->refuse(ImportReport::GROUPS, trim($label['name']), "It's inside another group, which Hub doesn't have.");
            } elseif (! ($this->parentOf($label, $inLinear)['isGroup'] ?? false)) {
                $report->refuse(ImportReport::LABELS, trim($label['name']), "Its group isn't among the groups Linear gave.");
            }
        }
    }

    /**
     * Why each label or group that Hub doesn't take is left out, by its id. Linear gives no time of retiring, and can lose
     * who did it, so a retired one can get past this.
     *
     * @param  array<string, LinearLabel>  $inLinear
     * @return array<string, string>
     */
    private function leftOut(array $inLinear): array
    {
        $reasons = [];

        foreach ($inLinear as $id => $label) {
            $group = $label['isGroup'] ? $label : $this->parentOf($label, $inLinear);

            $reason = match (true) {
                $label['retiredBy'] !== null => self::RETIRED,
                $group !== null && $group['retiredBy'] !== null => self::IN_RETIRED_GROUP,
                $this->isReporterGroup($group) => self::REPORTER,
                default => null,
            };

            if ($reason !== null) {
                $reasons[$id] = $reason;
            }
        }

        return $reasons;
    }

    /**
     * Put the copies with one name together, in any case. The first copy is the one to use: the workspace's, then the
     * oldest, then the lowest id.
     *
     * @param  array<string, LinearLabel>  $labels
     * @return array<array-key, Copies> by name, in lower case
     */
    private function merged(array $labels): array
    {
        $order = fn (array $label): array => [
            $label['team'] !== null,
            CarbonImmutable::parse($label['createdAt'])->getPreciseTimestamp(3),
            $label['id'],
        ];
        usort($labels, fn (array $one, array $other): int => $order($one) <=> $order($other));

        $merged = [];

        foreach ($labels as $label) {
            $merged[$this->lowered($label['name'])][] = $label;
        }

        ksort($merged, SORT_STRING);

        return $merged;
    }

    /**
     * The record in Hub that each already is. Every name is matched before any id, so none takes a record by its id that
     * another has by its name.
     *
     * @template TRecord of Label|LabelGroup
     *
     * @param  array<array-key, Copies>  $merged
     * @param  Collection<int, TRecord>  $records
     * @param  array<string, int>  $remembered  the id in Hub, by the id in Linear
     * @return array<array-key, TRecord> by name, in lower case
     */
    private function matched(array $merged, Collection $records, array $remembered): array
    {
        $byName = $records->keyBy(fn (Label|LabelGroup $record): string => mb_strtolower($record->name))->all();
        $free = $records->keyBy('id')->all();
        $matches = array_intersect_key($byName, $merged);

        foreach ($matches as $record) {
            unset($free[$record->id]);
        }

        foreach (array_diff_key($merged, $matches) as $name => $copies) {
            $ids = array_map(fn (array $copy): int => $remembered[$copy['id']] ?? 0, $copies);
            $candidates = array_filter($ids, fn (int $id): bool => isset($free[$id]));

            if ($candidates !== []) {
                // The first copy's own, or else the lowest.
                $id = $candidates[0] ?? min($candidates);
                $matches[$name] = $free[$id];
                unset($free[$id]);
            }
        }

        return $matches;
    }

    /**
     * @param  array<array-key, Copies>  $merged
     * @param  array<array-key, LabelGroup>  $matches
     * @return array<array-key, LabelGroup> by name, in lower case
     */
    private function saveGroups(array $merged, array $matches, ImportReport $report): array
    {
        $saved = [];

        foreach ($merged as $key => $copies) {
            [$first] = $copies;
            $name = trim($first['name']);
            $match = $matches[$key] ?? null;
            $type = $this->type($first);

            $this->noteDifferences($copies, ImportReport::GROUPS, fn (array $copy): array => [
                'type' => $this->type($copy),
            ], $report);

            $group = $report->save(ImportReport::GROUPS, $name, $match, fn (): LabelGroup => $match === null
                ? $this->createGroup->handle($name, $type, $first['color'], $first['description'])
                : $this->updateGroup->handle($match, $name, $type, $first['color'], $first['description']));

            if ($group !== null) {
                LinearRecord::remember(array_column($copies, 'id'), $group);
                $saved[$key] = $group;
            }
        }

        return $saved;
    }

    /**
     * @param  array<array-key, Copies>  $merged
     * @param  array<array-key, Label>  $matches
     * @param  array<string, LinearLabel>  $inLinear
     * @param  array<array-key, LabelGroup>  $groups  by name, in lower case
     * @return array<string, Label> by id in Linear
     */
    private function saveLabels(array $merged, array $matches, array $inLinear, array $groups, ImportReport $report): array
    {
        $saved = [];

        foreach ($merged as $key => $copies) {
            [$first] = $copies;
            $name = trim($first['name']);
            $match = $matches[$key] ?? null;
            // Null also when the group was refused, and then nothing is kept.
            $group = $groups[$this->groupNameOf($first, $inLinear) ?? ''] ?? null;

            $this->noteDifferences($copies, ImportReport::LABELS, fn (array $copy): array => [
                'group' => $this->groupNameOf($copy, $inLinear),
            ], $report);

            $label = $report->save(ImportReport::LABELS, $name, $match, fn (): Label => $match === null
                ? $this->createLabel->handle($name, $first['color'], $first['description'], $group)
                : $this->updateLabel->handle($match, $name, $first['color'], $first['description'], $group));

            if ($label === null) {
                continue;
            }

            if ($label->isRetired()) {
                $report->note(ImportReport::LABELS, $name, "it's retired in Hub but not in Linear. It stays retired.");
            }

            LinearRecord::remember(array_column($copies, 'id'), $label);
            $saved += array_fill_keys(array_column($copies, 'id'), $label);
        }

        return $saved;
    }

    /**
     * Say which fields the copies differ in, and whose was used.
     *
     * @param  Copies  $copies
     * @param  callable(LinearLabel): array<string, mixed>  $others  the fields to compare besides colour and description
     */
    private function noteDifferences(array $copies, string $kind, callable $others, ImportReport $report): void
    {
        $compared = array_map(fn (array $copy): array => [
            'colour' => LabelGroup::normaliseColour($copy['color']),
            'description' => trim((string) $copy['description']),
            ...$others($copy),
        ], $copies);

        $differing = array_keys(array_filter(
            $compared[0],
            fn (mixed $value, string $field): bool => array_any($compared, fn (array $copy): bool => $copy[$field] !== $value),
            ARRAY_FILTER_USE_BOTH,
        ));

        if ($differing !== []) {
            [$first] = $copies;
            $whose = $first['team'] === null ? "the workspace's" : "{$first['team']['key']}'s";
            $report->note($kind, trim($first['name']), 'its copies differ ('.implode(', ', $differing)."). Used {$whose}.");
        }
    }

    /**
     * Look at what an earlier run brought in and nothing in Linear is now. A copy that has become something else in this
     * run no longer counts, as the next run won't know it was ever this one. A label whose every other copy has been
     * retired in Linear is retired here too. Anything else is left alone with a note: one that's gone from Linear could be
     * one the key can't see. What no run brought in is none of the import's business.
     *
     * @param  Collection<int, covariant Label|LabelGroup>  $records
     * @param  array<string, int>  $remembered  the id in Hub, by the id in Linear, before this run
     * @param  array<string, string>  $names  what Hub took, by id in Linear
     * @param  array<string, string>  $leftOut  why, by id in Linear
     */
    private function reviewUnmatched(Collection $records, array $remembered, array $names, array $leftOut, ImportReport $report): void
    {
        foreach ($records as $record) {
            $before = array_filter($remembered, fn (int $id): bool => $id === $record->id);

            if ($before === [] || ($record instanceof Label && $record->isRetired())) {
                continue;
            }

            $kind = $record instanceof Label ? ImportReport::LABELS : ImportReport::GROUPS;
            $newNames = array_unique(array_intersect_key($names, $before));
            $still = array_keys(array_diff_key($before, $names));

            if ($newNames !== []) {
                $list = $report->withoutReporters(implode(' and ', $newNames), ...array_values($newNames));
                $report->note($kind, $record->name, $still === []
                    ? "it's {$list} in Linear now. Hub still has this one too."
                    : "some of its copies are {$list} in Linear now.");
            }

            if ($still === []) {
                continue;
            }

            $reasons = array_map(fn (string $id): ?string => $leftOut[$id] ?? null, $still);
            $allRetired = array_diff($reasons, [self::RETIRED, self::IN_RETIRED_GROUP]) === [];

            if ($allRetired && $record instanceof Label) {
                $this->retireLabel->handle($record);
                $report->change($kind, $record->name, ['retired']);

                continue;
            }

            $report->note($kind, $record->name, match (true) {
                $allRetired => "it's retired in Linear, but Hub can't retire a group. Left as it is.",
                array_filter($reasons) === [] => "it isn't in Linear any more, or the key can't see it. Left as it is.",
                default => "it's left out now, but not every copy is known to be retired. Left as it is.",
            });
        }
    }

    /**
     * @param  list<Copies>  $merged
     * @return array<string, string>
     */
    private function namesById(array $merged): array
    {
        $names = [];

        foreach ($merged as $copies) {
            $names += array_fill_keys(array_column($copies, 'id'), trim($copies[0]['name']));
        }

        return $names;
    }

    /**
     * The one a label or group says it's inside, if Linear gave it.
     *
     * @param  LinearLabel  $label
     * @param  array<string, LinearLabel>  $inLinear
     * @return LinearLabel|null
     */
    private function parentOf(array $label, array $inLinear): ?array
    {
        return $inLinear[$label['parent']['id'] ?? ''] ?? null;
    }

    /**
     * @param  LinearLabel  $label
     * @param  array<string, LinearLabel>  $inLinear
     * @return string|null in lower case, null outside any group
     */
    private function groupNameOf(array $label, array $inLinear): ?string
    {
        $group = $this->parentOf($label, $inLinear);

        return $group === null ? null : $this->lowered($group['name']);
    }

    /**
     * @param  LinearLabel|null  $group
     */
    private function isReporterGroup(?array $group): bool
    {
        return $group !== null && $group['isGroup'] && $this->lowered($group['name']) === self::REPORTER_GROUP;
    }

    /**
     * @param  LinearLabel  $label
     */
    private function kind(array $label): string
    {
        return $label['isGroup'] ? ImportReport::GROUPS : ImportReport::LABELS;
    }

    /**
     * Linear treats a group with no type as pick-one.
     *
     * @param  LinearLabel  $group
     */
    private function type(array $group): LabelGroupType
    {
        return $group['groupType'] === 'multiSelect' ? LabelGroupType::PickAny : LabelGroupType::PickOne;
    }

    private function lowered(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
