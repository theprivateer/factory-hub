<?php

namespace App\Actions\Initiatives;

use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use Illuminate\Support\Facades\DB;

/**
 * Sets an initiative's status and nothing else, so it can't undo an edit of its texts. The last choice wins, and the same
 * status again changes nothing.
 */
class ChangeInitiativeStatus
{
    public function handle(Initiative $initiative, InitiativeStatus $status): Initiative
    {
        DB::transaction(function () use ($initiative, $status): void {
            Initiative::query()
                ->whereKey($initiative->getKey())
                ->lockForUpdate()
                ->firstOrFail()
                ->update(['status' => $status]);
        }, attempts: 3);

        return $initiative->refresh();
    }
}
