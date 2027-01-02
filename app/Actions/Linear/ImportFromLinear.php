<?php

namespace App\Actions\Linear;

use App\Actions\People\FindOrAddPerson;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;

/**
 * Brings Hub in line with Linear: teams as projects, then labels and their groups, then Linear's projects as initiatives.
 * Everything is read first, then saved in one transaction, so a failure of any kind leaves Hub as it was. Running it again
 * makes nothing twice, and nothing in Hub is ever deleted.
 *
 * What keeps its maker is made by the person whose address is in HUB_ADMIN_EMAIL, and without them nothing is saved.
 */
class ImportFromLinear
{
    public function __construct(
        private LinearApi $linear,
        private ImportProjects $projects,
        private ImportLabels $labels,
        private ImportInitiatives $initiatives,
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
        $labels = $this->linear->labels();
        $linearProjects = $this->linear->projects();
        $report = new ImportReport(count($teams), count($labels), count($linearProjects));

        try {
            DB::transaction(function () use ($teams, $labels, $linearProjects, $report): void {
                $projects = $this->projects->handle($teams, $report);
                $this->labels->handle($labels, $report);

                // Locked until the end.
                $maker = $this->people->find((string) config('hub.admin.email'));

                if ($maker === null) {
                    $report->refuseAll("Nobody in Hub has the address in HUB_ADMIN_EMAIL, and what's brought in needs someone who made it (docs/linear-import.md).");
                } else {
                    $this->initiatives->handle($maker, $linearProjects, $projects, $report);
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
}
