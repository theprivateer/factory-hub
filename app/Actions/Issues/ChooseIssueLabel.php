<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Models\Issue;
use App\Models\Label;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds a label to an issue, first taking off any other from the same pick-one group, so choosing Feature swaps Bug for
 * it. Both are kept as changes, by RemoveIssueLabels and AddIssueLabels, with whoever made them (a person or a program).
 *
 * It's one transaction, so when the new label is refused, such as a retired one, the old one stays.
 */
class ChooseIssueLabel
{
    public function __construct(private AddIssueLabels $addIssueLabels, private RemoveIssueLabels $removeIssueLabels) {}

    /**
     * @throws ValidationException
     */
    public function handle(Actor $actor, Issue $issue, Label $label): Issue
    {
        DB::transaction(function () use ($actor, $issue, $label): void {
            $locked = Issue::query()->whereKey($issue->getKey())->lockForUpdate()->firstOrFail();

            if ($label->group?->isPickOne() === true) {
                $others = $locked->labels()
                    ->where('label_group_id', $label->label_group_id)
                    ->whereKeyNot($label->id)
                    ->get();

                $this->removeIssueLabels->handle($actor, $locked, $others);
            }

            $this->addIssueLabels->handle($actor, $locked, new Collection([$label]));
        }, attempts: 3);

        return $issue->refresh();
    }
}
