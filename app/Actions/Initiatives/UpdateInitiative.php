<?php

namespace App\Actions\Initiatives;

use App\Contracts\Actor;
use App\Enums\InitiativeField;
use App\Models\Initiative;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The one way an initiative's name, summary and description are saved. Its name stays unique in its project, ignoring
 * case, and its summary one line. The status is changed by ChangeInitiativeStatus. ChangeInitiative and
 * EditInitiativeDescription save through this, with texts read under their own lock.
 *
 * `$fingerprint` is Initiative::textFingerprint() as it was when the three were read, so an edit of an out-of-date copy
 * can't undo someone else's. It's refused, with a message on `initiative`, unless they're still the same. Take it from the
 * same model as the texts, and never look it up when saving. Texts that are what's saved already change nothing and
 * succeed, whatever the fingerprint, so that asking again after a lost answer does.
 *
 * What did change is kept with the actor, a person or a program: a change for the name, another for the summary, and the
 * description as its next version, all with the same time.
 *
 * The summary and description are marked sensitive to keep them out of a logged error's trace.
 */
class UpdateInitiative
{
    /**
     * @throws ValidationException
     */
    public function handle(
        Actor $actor,
        Initiative $initiative,
        string $fingerprint,
        string $name,
        #[\SensitiveParameter] ?string $summary,
        #[\SensitiveParameter] ?string $description,
    ): Initiative {
        $texts = Initiative::normaliseTexts($name, $summary, $description);

        $validator = Validator::make(
            $texts,
            [
                'name' => ['required', 'string', 'max:255'],
                'summary' => ['nullable', 'string', 'max:255', 'not_regex:/[\r\n]/'],
                'description' => ['nullable', 'string'],
            ],
            [
                'summary.not_regex' => 'A summary is one line.',
            ],
        );

        $validator->after(function ($validator) use ($initiative, $texts): void {
            if (! $validator->errors()->has('name') && Initiative::nameIsTaken($initiative->project, $texts['name'], $initiative)) {
                $validator->errors()->add('name', Initiative::nameTakenMessage($initiative->project, $texts['name']));
            }
        });

        $validator->validate();

        try {
            DB::transaction(function () use ($actor, $initiative, $fingerprint, $texts): void {
                $locked = Initiative::query()->whereKey($initiative->getKey())->lockForUpdate()->firstOrFail();
                $saved = $locked->textFingerprint();

                if ($saved === Initiative::fingerprintOf(...$texts)) {
                    return;
                }

                if ($saved !== $fingerprint) {
                    throw ValidationException::withMessages(['initiative' => 'The initiative has changed since you opened it.']);
                }

                $old = Initiative::normaliseTexts($locked->name, $locked->summary, $locked->description);
                $locked->fill(['name' => $texts['name'], 'summary' => $texts['summary']]);

                if ($old['description'] === $texts['description']) {
                    $locked->save();
                } else {
                    $locked->recordDescription($texts['description'], $actor);
                }

                foreach ([InitiativeField::Name, InitiativeField::Summary] as $field) {
                    if ($old[$field->value] !== $texts[$field->value]) {
                        $locked->recordChange($field, $old[$field->value], $texts[$field->value], $actor);
                    }
                }
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            // Another was given the name since it was checked. Postgres answers nothing more in a transaction that failed,
            // so this has to be outside it.
            throw ValidationException::withMessages(['name' => Initiative::nameTakenMessage($initiative->project, $texts['name'])]);
        }

        return $initiative->refresh();
    }
}
