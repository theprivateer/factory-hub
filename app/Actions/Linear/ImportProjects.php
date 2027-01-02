<?php

namespace App\Actions\Linear;

use App\Actions\Projects\CreateProject;
use App\Actions\Projects\UpdateProject;
use App\Models\LinearRecord;
use App\Models\Project;

/**
 * Brings Linear's teams into Hub as projects, retired ones too, as their past issues will come. A team is the project
 * with its key, or else the one it became before, which takes the new key if it has no issues, or else a new one. Hub's
 * other projects are left alone.
 *
 * @phpstan-import-type LinearTeam from LinearApi
 */
class ImportProjects
{
    public function __construct(private CreateProject $create, private UpdateProject $update) {}

    /**
     * Call it in a transaction that's rolled back if the report has problems.
     *
     * @param  list<LinearTeam>  $teams
     * @return array<string, Project> by the team's id in Linear
     */
    public function handle(array $teams, ImportReport $report): array
    {
        $existing = $this->matched($teams);
        $projects = [];
        $keys = [];

        foreach ($teams as $team) {
            $key = Project::normaliseKey($team['key']);
            $name = trim($team['name'])." ({$key})";

            // Otherwise the second would take the first one's project.
            if (in_array($key, $keys, true)) {
                $report->refuse(ImportReport::PROJECTS, $name, 'Another team has the same key.');

                continue;
            }

            $keys[] = $key;
            $match = $existing[$team['id']] ?? null;

            $project = $report->save(ImportReport::PROJECTS, $name, $match, fn (): Project => $match === null
                ? $this->create->handle($team['name'], $team['key'])
                : $this->update->handle($match, $team['name'], $team['key']));

            if ($project !== null) {
                LinearRecord::remember([$team['id']], $project);
                $projects[$team['id']] = $project;
            }
        }

        return $projects;
    }

    /**
     * The project each team is already, by the team's id. Every key is matched first, so that no team takes a project by
     * its id that another has by its key.
     *
     * @param  list<LinearTeam>  $teams
     * @return array<string, Project>
     */
    private function matched(array $teams): array
    {
        $projects = Project::query()->get();
        $byKey = $projects->keyBy('key');
        $byId = $projects->keyBy('id');
        $remembered = LinearRecord::idsOf(Project::class);
        $matches = [];
        $taken = [];

        foreach ($teams as $team) {
            $project = $byKey->get(Project::normaliseKey($team['key']));

            if ($project !== null) {
                $matches[$team['id']] = $project;
                $taken[$project->id] = true;
            }
        }

        foreach ($teams as $team) {
            $project = $byId->get($remembered[$team['id']] ?? 0);

            if (! isset($matches[$team['id']]) && $project !== null && ! isset($taken[$project->id])) {
                $matches[$team['id']] = $project;
                $taken[$project->id] = true;
            }
        }

        return $matches;
    }
}
