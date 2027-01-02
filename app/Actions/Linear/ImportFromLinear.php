<?php

namespace App\Actions\Linear;

use App\Actions\People\FindOrAddPerson;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;

/**
 * Brings Hub in line with Linear: teams as projects, then labels and their groups, then Linear's projects as initiatives,
 * then issues with their parents and links. Everything is read first, then saved in one transaction, so a failure of any
 * kind leaves Hub as it was. Running it again makes nothing twice.
 *
 * All it ever deletes is from the issues it brought in: a label that Linear doesn't have on the issue, a link it made that
 * has gone from Linear (with its LinearRecords), and a "duplicate of" link that doesn't match Linear's status, whoever made
 * it. What an issue had before stays in its history.
 *
 * What keeps its maker is made by the person whose address is in HUB_ADMIN_EMAIL, apart from the issues a program made, and
 * without them nothing is saved.
 */
class ImportFromLinear
{
    public function __construct(
        private LinearApi $linear,
        private ImportProjects $projects,
        private ImportLabels $labels,
        private ImportInitiatives $initiatives,
        private ImportIssues $issues,
        private ImportIssueLinks $links,
        private FindOrAddPerson $people,
    ) {}

    /**
     * @return ImportReport if it has problems, nothing was saved
     *
     * @throws LinearReadFailed
     */
    public function handle(): ImportReport
    {
        $teams = $this->linear->teams();
        $linearLabels = $this->linear->labels();
        $linearProjects = $this->linear->projects();
        $linearIssues = $this->linear->issues();
        $report = new ImportReport(count($teams), count($linearLabels), count($linearProjects), count($linearIssues));

        try {
            DB::transaction(function () use ($teams, $linearLabels, $linearProjects, $linearIssues, $report): void {
                $this->lockProjectsAndIssues();

                $projects = $this->projects->handle($teams, $report);
                $labels = $this->labels->handle($linearLabels, $report);

                // Locked until the end.
                $maker = $this->people->find((string) config('hub.admin.email'));

                if ($maker === null) {
                    $report->refuseAll("Nobody in Hub has the address in HUB_ADMIN_EMAIL, and what's brought in needs someone who made it (docs/linear-import.md).");
                } else {
                    $initiatives = $this->initiatives->handle($maker, $linearProjects, $projects, $report);
                    $issues = $this->issues->handle($maker, $linearIssues, $projects, $linearLabels, $labels, $initiatives, $report);
                    $this->links->handle($maker, $linearIssues, $issues, $report);
                }

                if ($report->problems() !== []) {
                    throw ValidationException::withMessages(['import' => $report->problems()]);
                }
            });
        } catch (ValidationException $exception) {
            // Usually they're in the report. If not, nothing was saved all the same, so it has to say so.
            if ($report->problems() === []) {
                foreach (Arr::flatten($exception->errors()) as $message) {
                    $report->refuseAll($message);
                }
            }
        } catch (PDOException $exception) {
            // A QueryException is one, and Postgres can quote what was being saved in its message.
            $report->refuseAll('The database refused it ('.class_basename($exception).').');
        }

        return $report;
    }

    /**
     * Hub locks a project, then issues, then a person, and saving an issue also needs its initiative's row. Taking every
     * project and issue first means the import can't hold an initiative while it waits for a project that someone saving an
     * issue there has. Nobody can take a number meanwhile, and changes to issues in Hub wait for the run to end.
     */
    private function lockProjectsAndIssues(): void
    {
        Project::query()->toBase()->orderBy('id')->lockForUpdate()->pluck('id');
        Issue::query()->toBase()->orderBy('id')->lockForUpdate()->pluck('id');
    }
}
