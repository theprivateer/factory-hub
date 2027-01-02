<?php

namespace App\Actions\Linear;

use App\Actions\Initiatives\ChangeInitiativeStatus;
use App\Actions\Initiatives\CreateInitiative;
use App\Actions\Initiatives\UpdateInitiative;
use App\Contracts\Actor;
use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use App\Models\LinearRecord;
use App\Models\Project;
use Carbon\CarbonImmutable;

/**
 * Brings Linear's projects into Hub as initiatives. An initiative belongs to one of Hub's projects, and Linear's project can
 * be in several teams, so it becomes one in each of its teams' projects. Archived ones come too, and those in Linear's trash
 * are left out.
 *
 * Each is the initiative it became before, or else the one in that project with its name, or else a new one. Unlike labels,
 * ids are matched first: a project in Linear is one thing, so its history and its issues stay with it when it's renamed.
 *
 * @phpstan-import-type LinearProject from LinearApi
 *
 * @phpstan-type Wanted array{linear: LinearProject, project: Project, name: string}
 */
class ImportInitiatives
{
    public function __construct(
        private CreateInitiative $create,
        private UpdateInitiative $update,
        private ChangeInitiativeStatus $changeStatus,
    ) {}

    /**
     * Call it in a transaction that's rolled back if the report has problems.
     *
     * @param  Actor  $maker  who makes the new ones and every change
     * @param  list<LinearProject>  $all
     * @param  array<string, Project>  $projects  by the team's id in Linear
     * @return array<string, array<int, Initiative>> by the project's id in Linear, then by the id of Hub's project. One that
     *                                               was left out isn't in it
     */
    public function handle(Actor $maker, array $all, array $projects, ImportReport $report): array
    {
        $wanted = $this->wanted($all, $projects, $report);

        // What Hub had before this run.
        $inHub = Initiative::query()->with('project')->orderBy('id')->get()->keyBy('id')->all();
        $remembered = LinearRecord::idsOf(Initiative::class);

        $matches = $this->matched($wanted, $inHub, $remembered);
        $saved = $this->saveAll($maker, $wanted, $matches, $inHub, $report);
        $this->noteUnmatched(array_diff_key($inHub, array_column($matches, null, 'id')), $remembered, $wanted, $report);

        return $saved;
    }

    /**
     * Every initiative there should be, by the id it's remembered by: the project's and the team's in Linear.
     *
     * @param  list<LinearProject>  $all
     * @param  array<string, Project>  $projects
     * @return array<string, Wanted>
     */
    private function wanted(array $all, array $projects, ImportReport $report): array
    {
        $wanted = [];

        foreach ($all as $linear) {
            $name = trim($linear['name']);

            if ($linear['trashed'] === true) {
                $report->skip(ImportReport::INITIATIVES, $name, "it's in Linear's trash");

                continue;
            }

            if ($linear['teams']['nodes'] === []) {
                $report->skip(ImportReport::INITIATIVES, $name, 'Linear gave no team for it');

                continue;
            }

            $keys = [];

            foreach ($linear['teams']['nodes'] as $team) {
                $project = $projects[$team['id']] ?? null;

                if ($project === null) {
                    $report->skip(ImportReport::INITIATIVES, $this->shown($name, Project::normaliseKey($team['key'])), "its team isn't among those Linear gave");

                    continue;
                }

                $wanted["{$linear['id']}/{$team['id']}"] = ['linear' => $linear, 'project' => $project, 'name' => $name];
                $keys[$project->id] = $project->key;
            }

            if (count($keys) > 1) {
                $report->note(ImportReport::INITIATIVES, $name, "it's in several teams in Linear (".implode(', ', $keys).'), so each of their projects has one.');
            }
        }

        return $wanted;
    }

    /**
     * The initiative that each already is. Every id is matched before any name, so none takes an initiative by its name that
     * another became before.
     *
     * @param  array<string, Wanted>  $wanted
     * @param  array<int, Initiative>  $inHub  by id
     * @param  array<string, int>  $remembered  the id in Hub, by the id in Linear
     * @return array<string, Initiative>
     */
    private function matched(array $wanted, array $inHub, array $remembered): array
    {
        $matches = [];
        $free = $inHub;

        foreach ($wanted as $key => ['project' => $project]) {
            $initiative = $free[$remembered[$key] ?? 0] ?? null;

            // One can't move to another project, as its issues are in this one.
            if ($initiative !== null && $initiative->project_id === $project->id) {
                $matches[$key] = $initiative;
                unset($free[$initiative->id]);
            }
        }

        foreach (array_diff_key($wanted, $matches) as $key => ['project' => $project, 'name' => $name]) {
            $initiative = array_find($free, fn (Initiative $initiative): bool => $initiative->project_id === $project->id
                && $this->lowered($initiative->name) === $this->lowered($name));

            if ($initiative !== null) {
                $matches[$key] = $initiative;
                unset($free[$initiative->id]);
            }
        }

        return $matches;
    }

    /**
     * Save each once nothing else that's still to be saved has its name, as the database checks that at every step. So one
     * that takes a name another gives up comes after it. Where they wait for each other in a circle, as when two swap
     * names, one of them gets a name for the time being, which is in its history. So does one that's refused while giving up
     * its name, so that what takes the name isn't refused for it too. Nothing is kept then.
     *
     * @param  array<string, Wanted>  $wanted
     * @param  array<string, Initiative>  $matches
     * @param  array<int, Initiative>  $inHub
     * @return array<string, array<int, Initiative>>
     */
    private function saveAll(Actor $maker, array $wanted, array $matches, array $inHub, ImportReport $report): array
    {
        $saved = [];
        $pending = $wanted;
        $holders = [];

        foreach ($matches as $key => $initiative) {
            $holders[$this->place($initiative->project_id, $initiative->name)] = $key;
        }

        while ($pending !== []) {
            [$key, $isCircle] = $this->next($pending, $holders);
            ['linear' => $linear, 'project' => $project, 'name' => $name] = $wanted[$key];
            $match = $matches[$key] ?? null;
            $shown = $this->shown($name, $project->key);

            if ($match !== null) {
                unset($holders[$this->place($project->id, $match->name)]);
            }

            if (! $isCircle) {
                unset($pending[$key]);
                $initiative = $report->save(
                    ImportReport::INITIATIVES,
                    $shown,
                    $match,
                    fn (): Initiative => $this->save($maker, $project, $match, $linear),
                );

                if ($initiative !== null) {
                    LinearRecord::rememberOnly($key, $initiative);
                    $saved[$linear['id']][$project->id] = $initiative;

                    continue;
                }
            }

            if ($match !== null && $this->lowered($match->name) !== $this->lowered($name)) {
                $report->attempt(
                    ImportReport::INITIATIVES,
                    $shown,
                    fn (): Initiative => $this->rename($maker, $match, $this->temporaryName($match, $wanted, $inHub)),
                );
            }
        }

        return $saved;
    }

    /**
     * The first whose name nothing else still holds, or else one of a circle.
     *
     * @param  non-empty-array<string, Wanted>  $pending
     * @param  array<string, string>  $holders  the key that holds each name, by the name's place
     * @return array{string, bool} its key, and whether it's in a circle
     */
    private function next(array $pending, array $holders): array
    {
        $waitsFor = [];

        foreach ($pending as $key => ['project' => $project, 'name' => $name]) {
            $holder = $holders[$this->place($project->id, $name)] ?? $key;

            if ($holder === $key) {
                return [$key, false];
            }

            $waitsFor[$key] = $holder;
        }

        return [$this->inCircle($waitsFor), true];
    }

    /**
     * One that's in a circle, where each waits for another. The first may only lead to it, so follow them until one comes
     * again.
     *
     * @param  non-empty-array<string, string>  $waitsFor
     */
    private function inCircle(array $waitsFor): string
    {
        $key = array_key_first($waitsFor);
        $seen = [];

        while (! isset($seen[$key])) {
            $seen[$key] = true;
            $key = $waitsFor[$key];
        }

        return $key;
    }

    /**
     * Linear's project in Hub's terms. HUB-39 changes what `content` becomes, and it's read only here.
     *
     * @param  LinearProject  $linear
     */
    private function save(Actor $maker, Project $project, ?Initiative $match, array $linear): Initiative
    {
        $status = $this->status($linear);
        $description = $linear['content'];

        if ($match === null) {
            return $this->create->handle($maker, $project, $linear['name'], $linear['description'], $status, $description, CarbonImmutable::parse($linear['createdAt']));
        }

        $locked = $this->locked($match);
        $this->update->handle($maker, $locked, $locked->textFingerprint(), $linear['name'], $linear['description'], $description);

        return $this->changeStatus->handle($maker, $locked, $status);
    }

    /**
     * Change only the name. The model that was given stays as it was, so that the report can compare with it.
     */
    private function rename(Actor $maker, Initiative $initiative, string $name): Initiative
    {
        $locked = $this->locked($initiative);

        return $this->update->handle($maker, $locked, $locked->textFingerprint(), $name, $locked->summary, $locked->description);
    }

    private function locked(Initiative $initiative): Initiative
    {
        return Initiative::query()->whereKey($initiative->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * A name that no initiative has or is about to have, in any project.
     *
     * @param  array<string, Wanted>  $wanted
     * @param  array<int, Initiative>  $inHub
     */
    private function temporaryName(Initiative $initiative, array $wanted, array $inHub): string
    {
        $used = array_map($this->lowered(...), [...array_column($wanted, 'name'), ...array_column($inHub, 'name')]);
        $name = "Being renamed {$initiative->id}";

        while (in_array($this->lowered($name), $used, true)) {
            $name .= '.';
        }

        return $name;
    }

    /**
     * Look at what an earlier run brought in and nothing in Linear is now. It's left alone with a note, as one that's gone
     * from Linear could be one the key can't see. What no run brought in is none of the import's business.
     *
     * @param  array<int, Initiative>  $unmatched  by id
     * @param  array<string, int>  $remembered  the id in Hub, by the id in Linear, before this run
     * @param  array<string, Wanted>  $wanted
     */
    private function noteUnmatched(array $unmatched, array $remembered, array $wanted, ImportReport $report): void
    {
        foreach ($remembered as $key => $id) {
            $initiative = $unmatched[$id] ?? null;

            if ($initiative === null) {
                continue;
            }

            // Its team has become another of Hub's projects, and the next run won't know it was ever this one.
            $now = $wanted[$key] ?? null;

            $report->note(ImportReport::INITIATIVES, $this->shown($initiative->name, $initiative->project->key), $now === null
                ? "it isn't in this project's team in Linear any more, or the key can't see it. Left as it is."
                : "it's {$this->shown($now['name'], $now['project']->key)} now. Hub still has this one too.");
        }
    }

    /**
     * By type, as a workspace can rename its statuses. Linear no longer uses `paused`.
     *
     * @param  LinearProject  $linear
     */
    private function status(array $linear): InitiativeStatus
    {
        return match ($linear['status']['type']) {
            'backlog' => InitiativeStatus::Backlog,
            'planned', 'paused' => InitiativeStatus::Planned,
            'started' => InitiativeStatus::InProgress,
            'completed' => InitiativeStatus::Completed,
            'canceled' => InitiativeStatus::Canceled,
        };
    }

    private function shown(string $name, string $key): string
    {
        return "{$name} ({$key})";
    }

    /**
     * A name in one of Hub's projects, where only one initiative can have it.
     */
    private function place(int $projectId, string $name): string
    {
        return "{$projectId}/{$this->lowered($name)}";
    }

    private function lowered(string $name): string
    {
        return mb_strtolower(trim($name));
    }
}
