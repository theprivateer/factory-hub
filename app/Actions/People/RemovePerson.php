<?php

namespace App\Actions\People;

use App\Actions\Connections\RevokeConnection;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Removes a person from Hub, for an admin. It's for someone added by mistake or who never did anything: the reporter of an
 * issue, whatever its status, and anyone on the history of an issue, an initiative or an upload are refused, so that all of
 * them keep their names. Nobody can remove themselves, so there's always an admin left (see User::lockForAdmin()).
 *
 * Their sessions, sign-in links and tokens all stop at once. Someone who has already gone is left at that.
 */
class RemovePerson
{
    public function __construct(private RevokeConnection $revoke) {}

    /**
     * @throws AuthorizationException when whoever is doing it isn't an admin any more
     * @throws ValidationException with `person`
     */
    public function handle(User $by, User $person): void
    {
        DB::transaction(function () use ($by, $person): void {
            $locked = User::lockForAdmin($by, $person);

            if ($locked === null) {
                return;
            }

            if ($locked->id === $by->id) {
                throw ValidationException::withMessages(['person' => "You can't remove yourself. Another admin has to."]);
            }

            // CreateIssue and ChangeIssueReporter lock the reporter, so no issue can come from them after this.
            $reported = Issue::query()->where('reporter_id', $locked->id)->count();

            if ($reported > 0) {
                throw ValidationException::withMessages([
                    'person' => "{$locked->name} can't be removed, because they're the reporter of ".($reported === 1 ? 'an issue.' : "{$reported} issues."),
                ]);
            }

            if ($locked->hasMadeAnything()) {
                throw ValidationException::withMessages([
                    'person' => "{$locked->name} can't be removed, because the history of what's been done in Hub has their name on it.",
                ]);
            }

            $this->revoke->everything($locked);
            $locked->delete();
        }, attempts: 3);
    }
}
