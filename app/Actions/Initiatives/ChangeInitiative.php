<?php

namespace App\Actions\Initiatives;

use App\Contracts\Actor;
use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes an initiative's name, summary and status at once, with whoever made the change (a person or a program): all of
 * them, or none when any is refused. Each is made by its own action, which keeps it in the history.
 *
 * It's for callers that say what they want without naming what's there now, so the last call wins. Screens use
 * UpdateInitiative, which refuses an out-of-date edit. It locks only the initiative's row, never an issue's.
 */
class ChangeInitiative
{
    public function __construct(
        private UpdateInitiative $updateInitiative,
        private ChangeInitiativeStatus $changeInitiativeStatus,
    ) {}

    /**
     * Null changes nothing. An empty summary removes it.
     *
     * @return array{initiative: Initiative, changes: list<string>} the initiative as it was left, and what changed in words
     *
     * @throws ValidationException
     */
    public function handle(Actor $actor, Initiative $initiative, ?string $name = null, ?string $summary = null, ?InitiativeStatus $status = null): array
    {
        return DB::transaction(function () use ($actor, $initiative, $name, $summary, $status): array {
            // Read here, so a retry after a deadlock starts from what's there.
            $locked = Initiative::query()->whereKey($initiative->getKey())->lockForUpdate()->firstOrFail();
            $before = $this->inWords($locked);

            if ($name !== null || $summary !== null) {
                $this->updateInitiative->handle(
                    $actor,
                    $locked,
                    $locked->textFingerprint(),
                    $name ?? $locked->name,
                    $summary ?? $locked->summary,
                    $locked->description,
                );
            }

            if ($status !== null) {
                $this->changeInitiativeStatus->handle($actor, $locked, $status);
            }

            $changes = [];

            foreach ($this->inWords($locked) as $field => $now) {
                if ($before[$field] !== $now) {
                    $changes[] = "{$field}: {$before[$field]} to {$now}";
                }
            }

            return ['initiative' => $locked, 'changes' => $changes];
        }, attempts: 3);
    }

    /**
     * What a change can show in, as people read it.
     *
     * @return array<string, string>
     */
    private function inWords(Initiative $initiative): array
    {
        return [
            'Name' => "\"{$initiative->name}\"",
            'Summary' => $initiative->summary === null ? 'none' : "\"{$initiative->summary}\"",
            'Status' => $initiative->status->label(),
        ];
    }
}
