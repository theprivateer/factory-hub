<?php

namespace App\Actions\Linear;

use App\Enums\IssueField;
use App\Enums\IssueLinkType;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\IssueLink;
use App\Models\LinearRecord;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Gives the issues ImportIssues brought in their parents and links, once they're all there.
 *
 * Linear's parent wins over Hub's. A link made here is remembered by its id in Linear, so that a later run removes only
 * those it made, once Linear has them no more. Links made in Hub stay, except for one: an issue is in Duplicate exactly when
 * it has a "duplicate of" link, and Linear decides its status, so that link follows Linear's.
 *
 * It keeps the rules of SetIssueParent and LinkIssues itself: no loops of parents, blocks or duplicates, counting what Hub
 * has too, one original at most, and a change in the history of both ends of a link, for those that Hub had before. It
 * leaves the issues' `updated_at` as it is, which is Linear's.
 *
 * @phpstan-import-type LinearIssue from LinearApi
 *
 * @phpstan-type Link array{from: int, to: int, type: IssueLinkType, relations: list<string>}
 */
class ImportIssueLinks
{
    /**
     * Which of the issues in Duplicate in Linear can be in Hub: those with an original that Hub has, or is about to. It
     * can also be one that Hub has already, if this run won't remove the link to it.
     *
     * @param  array<string, LinearIssue>  $taken  those in this run, by id
     * @param  array<string, int>  $remembered  the ids in Hub of those an earlier run brought in, by the id in Linear
     * @return array<string, true> by the id in Linear
     */
    public function duplicates(array $taken, array $remembered): array
    {
        $links = $this->duplicateLinks($this->linksInHub());
        $madeHere = array_flip(LinearRecord::idsOf(IssueLink::class));
        $known = $taken + $remembered;
        $inThisRun = array_flip(array_intersect_key($remembered, $taken));
        $duplicates = [];

        foreach ($taken as $id => $issue) {
            $hasOriginal = array_any(
                $issue['relations']['nodes'],
                fn (array $relation): bool => $relation['type'] === 'duplicate' && isset($known[$relation['relatedIssue']['id']]),
            );

            $link = $links[$remembered[$id] ?? 0] ?? null;
            $keepsOriginal = $link !== null && ! isset($madeHere[$link['id']], $inThisRun[$link['to']]);

            if ($hasOriginal || $keepsOriginal) {
                $duplicates[$id] = true;
            }
        }

        return $duplicates;
    }

    /**
     * Call it in a transaction that's rolled back if the report has problems, with every issue locked.
     *
     * @param  User  $admin  who makes the links and every change
     * @param  list<LinearIssue>  $all
     * @param  array<string, Issue>  $broughtIn  by the id in Linear, as ImportIssues gives them
     */
    public function handle(User $admin, array $all, array $broughtIn, ImportReport $report): void
    {
        $at = CarbonImmutable::now();
        $parents = Issue::query()->toBase()->orderBy('id')->pluck('parent_id', 'id')->all();
        $ids = array_filter(LinearRecord::idsOf(Issue::class), fn (int $id): bool => array_key_exists($id, $parents));
        $given = array_column($all, null, 'id');
        $issues = [];

        foreach ($broughtIn as $issue) {
            $issues[$issue->id] = $issue;
        }

        $newParents = $this->newParents($given, $broughtIn, $ids, $report);

        $links = $this->linksInHub();
        $remembered = LinearRecord::idsOf(IssueLink::class);
        $madeHere = array_flip($remembered);
        $wanted = $this->wanted($given, $broughtIn, $ids, $links, $report);

        $removing = array_filter(
            array_diff_key($links, $wanted),
            fn (array $link): bool => isset($issues[$link['from']])
                && ($link['type'] === IssueLinkType::DuplicateOf || (isset($madeHere[$link['id']], $issues[$link['to']]))),
        );
        $adding = array_diff_key($wanted, $links);

        $this->refuseLoops(array_replace($parents, $newParents), [...array_values(array_diff_key($links, $removing)), ...array_values($adding)], $issues, $report);

        if ($report->problems() !== []) {
            return;
        }

        $issues = $this->withThese($issues, [
            ...array_keys($newParents), ...array_values($newParents), ...array_values(array_intersect_key($parents, $newParents)),
            ...array_column($removing, 'from'), ...array_column($removing, 'to'),
            ...array_column($adding, 'from'), ...array_column($adding, 'to'),
        ]);

        $this->saveParents($newParents, $issues, $admin, $at, $report);

        // First, as an issue has one original at most.
        $this->remove($removing, $issues, $admin, $at, $report);
        $this->add($adding, $issues, $admin, $at, $report);

        foreach (array_intersect_key($wanted, $links) as $key => $link) {
            $report->countLink('unchanged');
            $this->rememberAnother($links[$key]['id'], $link['relations'], $remembered, $report);
        }
    }

    /**
     * The parents that differ from Hub's.
     *
     * @param  array<string, LinearIssue>  $given
     * @param  array<string, Issue>  $broughtIn
     * @param  array<string, int>  $ids  in Hub, by the id in Linear, of every issue this run or an earlier one brought in
     * @return array<int, int|null> by the sub-issue's id
     */
    private function newParents(array $given, array $broughtIn, array $ids, ImportReport $report): array
    {
        $changed = [];

        foreach ($broughtIn as $linearId => $issue) {
            $parent = $given[$linearId]['parent'];
            $parentId = $parent === null ? null : $ids[$parent['id']] ?? null;

            if ($parent !== null && $parentId === null) {
                $report->noteIssue($issue->identifier(), "its parent wasn't brought in, so it has none.");
            }

            if ($issue->parent_id !== $parentId) {
                $changed[$issue->id] = $parentId;
            }
        }

        return $changed;
    }

    /**
     * Every link Hub has, by its place: its ends and type, which only one has.
     *
     * @return array<string, array{id: int, from: int, to: int, type: IssueLinkType}>
     */
    private function linksInHub(): array
    {
        $links = [];

        foreach (IssueLink::query()->toBase()->orderBy('id')->get(['id', 'issue_id', 'related_issue_id', 'type']) as $link) {
            $type = IssueLinkType::from($link->type);
            $links[$this->place($link->issue_id, $link->related_issue_id, $type)] = [
                'id' => $link->id, 'from' => $link->issue_id, 'to' => $link->related_issue_id, 'type' => $type,
            ];
        }

        return $links;
    }

    /**
     * The "duplicate of" links among these, by the duplicate's id, as it has one at most.
     *
     * @param  array<string, array{id: int, from: int, to: int, type: IssueLinkType}>  $links
     * @return array<int, array{id: int, from: int, to: int, type: IssueLinkType}>
     */
    private function duplicateLinks(array $links): array
    {
        return array_column(
            array_filter($links, fn (array $link): bool => $link['type'] === IssueLinkType::DuplicateOf),
            null,
            'from',
        );
    }

    /**
     * The links that should be there from Linear, by their place. Two of Linear's can be one, as when two issues are each
     * related to the other.
     *
     * @param  array<string, LinearIssue>  $given
     * @param  array<string, Issue>  $broughtIn
     * @param  array<string, int>  $ids
     * @param  array<string, array{id: int, from: int, to: int, type: IssueLinkType}>  $links  what Hub has
     * @return array<string, Link>
     */
    private function wanted(array $given, array $broughtIn, array $ids, array $links, ImportReport $report): array
    {
        $wanted = [];
        $want = function (IssueLinkType $type, int $fromId, int $toId, ?string $relationId) use (&$wanted): void {
            [$from, $to, $type] = $type->asStored($fromId, $toId);
            $key = $this->place($from, $to, $type);
            $wanted[$key] ??= ['from' => $from, 'to' => $to, 'type' => $type, 'relations' => []];

            if ($relationId !== null) {
                $wanted[$key]['relations'][] = $relationId;
            }
        };
        $duplicatesInHub = $this->duplicateLinks($links);

        foreach ($broughtIn as $linearId => $issue) {
            $originals = [];

            foreach ($given[$linearId]['relations']['nodes'] as $relation) {
                $otherId = $ids[$relation['relatedIssue']['id']] ?? null;

                if ($otherId === null) {
                    $this->noteLeftOut($issue, $report);
                } elseif ($otherId === $issue->id) {
                    $report->refuseIssue("an issue can't be linked to itself.", $issue->identifier());
                } elseif ($relation['type'] === 'duplicate') {
                    $originals[$relation['id']] = $otherId;
                } else {
                    $want($relation['type'] === 'blocks' ? IssueLinkType::Blocks : IssueLinkType::Related, $issue->id, $otherId, $relation['id']);
                }
            }

            // The one it's a duplicate of has to match its status exactly.
            $original = null;

            if ($issue->status === IssueStatus::Duplicate) {
                $original = $originals === [] ? $duplicatesInHub[$issue->id]['to'] ?? null : min($originals);
            } elseif ($originals !== []) {
                $report->noteIssue($issue->identifier(), "it isn't in Duplicate, so its link as a duplicate became Related.");
            }

            if ($original !== null) {
                $want(IssueLinkType::DuplicateOf, $issue->id, $original, null);
            }

            if ($original !== null && count(array_unique($originals)) > 1) {
                $report->noteIssue($issue->identifier(), 'a duplicate of several issues, so the links to all but one became Related.');
            }

            foreach ($originals as $relationId => $otherId) {
                $want($otherId === $original ? IssueLinkType::DuplicateOf : IssueLinkType::Related, $issue->id, $otherId, (string) $relationId);
            }
        }

        // A link is only on the issue it goes from, so one from an issue that Hub doesn't have is missing at its other end.
        foreach (array_diff_key($given, $ids) as $issue) {
            foreach ($issue['relations']['nodes'] as $relation) {
                $other = $broughtIn[$relation['relatedIssue']['id']] ?? null;

                if ($other !== null) {
                    $this->noteLeftOut($other, $report);
                }
            }
        }

        return $wanted;
    }

    private function noteLeftOut(Issue $issue, ImportReport $report): void
    {
        $report->noteIssue($issue->identifier(), "a link to an issue that wasn't brought in was left out.");
    }

    /**
     * Refuse every loop there would be, at any length, whoever made the links in it.
     *
     * @param  array<int, int|null>  $parents  every issue's
     * @param  list<array{from: int, to: int, type: IssueLinkType, ...}>  $links  every link there would be
     * @param  array<int, Issue>  $issues
     */
    private function refuseLoops(array $parents, array $links, array $issues, ImportReport $report): void
    {
        $leads = [
            'the parents go round in a loop.' => array_map(fn (int $parentId): array => [$parentId], array_filter($parents, fn (?int $id): bool => $id !== null)),
            'the blocks go round in a loop.' => [],
            'the duplicates go round in a loop.' => [],
        ];

        foreach ($links as ['from' => $from, 'to' => $to, 'type' => $type]) {
            if ($type === IssueLinkType::Blocks) {
                $leads['the blocks go round in a loop.'][$from][] = $to;
            } elseif ($type === IssueLinkType::DuplicateOf) {
                $leads['the duplicates go round in a loop.'][$from][] = $to;
            }
        }

        foreach ($leads as $problem => $edges) {
            foreach ($this->loops($edges) as $loop) {
                $issues = $this->withThese($issues, $loop);
                $report->refuseIssue($problem, ...array_map(fn (int $id): string => $issues[$id]->identifier(), $loop));
            }
        }
    }

    /**
     * The groups of issues that each lead back to themselves through the rest of their group.
     *
     * @param  array<int, list<int>>  $edges  what each leads to
     * @return list<list<int>>
     */
    private function loops(array $edges): array
    {
        // Drop what leads nowhere, or has nothing leading to it, until only loops and what's between them are left.
        // Usually that's nothing.
        do {
            $count = array_sum(array_map(count(...), $edges));
            $edges = array_intersect_key($edges, array_flip(array_merge(...array_values($edges))));
            $edges = array_filter(array_map(fn (array $tos): array => array_values(array_filter($tos, fn (int $to): bool => isset($edges[$to]))), $edges));
        } while ($edges !== [] && array_sum(array_map(count(...), $edges)) < $count);

        $reached = [];

        foreach (array_keys($edges) as $id) {
            $next = $edges[$id];

            while ($next !== []) {
                $to = array_pop($next);

                if (! isset($reached[$id][$to])) {
                    $reached[$id][$to] = true;
                    array_push($next, ...$edges[$to] ?? []);
                }
            }
        }

        $loops = [];
        $seen = [];

        foreach ($reached as $id => $tos) {
            if (isset($tos[$id]) && ! isset($seen[$id])) {
                $loop = array_values(array_filter(array_keys($tos), fn (int $to): bool => isset($reached[$to][$id])));
                $seen += array_fill_keys($loop, true);
                $loops[] = $loop;
            }
        }

        return $loops;
    }

    /**
     * Add the issues that aren't there yet, such as one that an earlier run brought in or that was made in Hub.
     *
     * @param  array<int, Issue>  $issues  by id
     * @param  array<int|null>  $ids
     * @return array<int, Issue>
     */
    private function withThese(array $issues, array $ids): array
    {
        $missing = array_diff(array_unique(array_filter($ids)), array_keys($issues));

        if ($missing === []) {
            return $issues;
        }

        return $issues + $this->bareIssues(array_values($missing));
    }

    /**
     * Issues with only what it takes to name them and to give them parents and links, and their projects.
     *
     * @param  list<int>  $ids
     * @return array<int, Issue> by id
     */
    public function bareIssues(array $ids): array
    {
        return Issue::query()
            ->select(['id', 'project_id', 'number', 'status', 'parent_id'])
            ->with('project')
            ->whereKey($ids)
            ->get()
            ->keyBy('id')
            ->all();
    }

    /**
     * @param  array<int, int|null>  $newParents
     * @param  array<int, Issue>  $issues
     */
    private function saveParents(array $newParents, array $issues, User $admin, CarbonImmutable $at, ImportReport $report): void
    {
        foreach ($newParents as $id => $parentId) {
            $issue = $issues[$id];
            $old = $issue->parent_id;

            $issue->timestamps = false;
            $issue->parent_id = $parentId;
            $issue->save();

            if (! $issue->wasRecentlyCreated) {
                $issue->recordChange(
                    IssueField::Parent,
                    $old === null ? null : $issues[$old]->identifier(),
                    $parentId === null ? null : $issues[$parentId]->identifier(),
                    $admin,
                    $at,
                );
                $report->keepIssue($issue->identifier(), ['parent']);
            }
        }
    }

    /**
     * @param  array<string, array{id: int, from: int, to: int, type: IssueLinkType}>  $removing
     * @param  array<int, Issue>  $issues
     */
    private function remove(array $removing, array $issues, User $admin, CarbonImmutable $at, ImportReport $report): void
    {
        if ($removing === []) {
            return;
        }

        $ids = array_column($removing, 'id');
        IssueLink::query()->whereKey($ids)->delete();
        LinearRecord::query()->where('record_type', (new IssueLink)->getMorphClass())->whereIn('record_id', $ids)->delete();

        foreach ($removing as $link) {
            $this->recordLink($link, $issues, false, $admin, $at);
            $report->countLink('removed');
        }
    }

    /**
     * @param  array<string, Link>  $adding
     * @param  array<int, Issue>  $issues
     */
    private function add(array $adding, array $issues, User $admin, CarbonImmutable $at, ImportReport $report): void
    {
        foreach ($adding as $wanted) {
            $link = new IssueLink(['issue_id' => $wanted['from'], 'related_issue_id' => $wanted['to'], 'type' => $wanted['type']]);
            $link->setActor($admin);
            $link->save();

            LinearRecord::remember($wanted['relations'], $link);
            $this->recordLink($wanted, $issues, true, $admin, $at);
            $report->countLink('made');
        }
    }

    /**
     * Keep a link added or removed as a change on each end that Hub had before this run. A new issue came with its links.
     *
     * @param  array{from: int, to: int, type: IssueLinkType, ...}  $link
     * @param  array<int, Issue>  $issues
     */
    private function recordLink(array $link, array $issues, bool $added, User $admin, CarbonImmutable $at): void
    {
        [$from, $to] = [$issues[$link['from']], $issues[$link['to']]];

        foreach ([[$from, $link['type'], $to], [$to, $link['type']->inverse(), $from]] as [$issue, $kind, $linked]) {
            if (! $issue->wasRecentlyCreated) {
                $shown = "{$kind->label()} {$linked->identifier()}";
                $issue->recordChange(IssueField::Link, $added ? null : $shown, $added ? $shown : null, $admin, $at);
            }
        }
    }

    /**
     * Remember a link the import made by another of Linear's that stands for it too. One that was made in Hub isn't
     * remembered, so it stays Hub's.
     *
     * @param  list<string>  $relations
     * @param  array<string, int>  $remembered  the link's id, by the id in Linear
     */
    private function rememberAnother(int $linkId, array $relations, array $remembered, ImportReport $report): void
    {
        $new = array_values(array_filter($relations, fn (string $id): bool => ($remembered[$id] ?? null) !== $linkId));

        if ($new !== [] && in_array($linkId, $remembered, true)) {
            LinearRecord::remember($new, IssueLink::query()->findOrFail($linkId));
            $report->savedUnlisted();
        }
    }

    private function place(int $fromId, int $toId, IssueLinkType $type): string
    {
        return "{$fromId}/{$toId}/{$type->value}";
    }
}
