<?php

namespace App\Actions\Linear;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;

/**
 * Brings Hub in line with Linear: teams as projects, then labels and their groups. Everything is read first, then saved
 * in one transaction, so a failure of any kind leaves Hub as it was. Running it again makes nothing twice, and nothing
 * in Hub is ever deleted.
 */
class ImportFromLinear
{
    public function __construct(
        private LinearApi $linear,
        private ImportProjects $projects,
        private ImportLabels $labels,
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
        $report = new ImportReport(count($teams), count($labels));

        try {
            DB::transaction(function () use ($teams, $labels, $report): void {
                $this->projects->handle($teams, $report);
                $this->labels->handle($labels, $report);

                if ($report->problems() !== []) {
                    throw ValidationException::withMessages(['import' => $report->problems()]);
                }
            });
        } catch (ValidationException) {
            // They're in the report.
        } catch (PDOException $exception) {
            // A QueryException is one, and Postgres can quote what was being saved in its message.
            $report->refuseAll('The database refused it ('.class_basename($exception).').');
        }

        return $report;
    }
}
