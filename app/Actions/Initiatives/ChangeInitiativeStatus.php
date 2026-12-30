<?php

namespace App\Actions\Initiatives;

use App\Contracts\Actor;
use App\Enums\InitiativeField;
use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use Illuminate\Support\Facades\DB;

/**
 * Sets an initiative's status and nothing else, so it can't undo an edit of its texts, and keeps the change with its actor,
 * a person or a program. The last choice wins, and the same status again changes nothing.
 */
class ChangeInitiativeStatus
{
    public function handle(Actor $actor, Initiative $initiative, InitiativeStatus $status): Initiative
    {
        DB::transaction(function () use ($actor, $initiative, $status): void {
            $locked = Initiative::query()->whereKey($initiative->getKey())->lockForUpdate()->firstOrFail();
            $old = $locked->status;

            if ($old === $status) {
                return;
            }

            $locked->update(['status' => $status]);
            $locked->recordChange(InitiativeField::Status, $old->label(), $status->label(), $actor);
        }, attempts: 3);

        return $initiative->refresh();
    }
}
