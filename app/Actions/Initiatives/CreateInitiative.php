<?php

namespace App\Actions\Initiatives;

use App\Contracts\Actor;
use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use App\Models\Project;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Makes an initiative in a project. Its name is unique in the project, ignoring case, and its summary is one line.
 *
 * The actor is whoever makes it, a person or a program. They're kept on the initiative and on version 1 of its
 * description, which it gets even with none.
 */
class CreateInitiative
{
    /**
     * @throws ValidationException
     */
    public function handle(
        Actor $actor,
        Project $project,
        string $name,
        ?string $summary = null,
        InitiativeStatus $status = InitiativeStatus::Backlog,
        ?string $description = null,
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

        $validator->after(function ($validator) use ($project, $texts): void {
            if (! $validator->errors()->has('name') && Initiative::nameIsTaken($project, $texts['name'])) {
                $validator->errors()->add('name', Initiative::nameTakenMessage($project, $texts['name']));
            }
        });

        $validator->validate();

        $initiative = new Initiative(['name' => $texts['name'], 'summary' => $texts['summary'], 'status' => $status]);
        $initiative->project()->associate($project);
        $initiative->setActor($actor);

        try {
            DB::transaction(fn () => $initiative->recordDescription($texts['description'], $actor));
        } catch (UniqueConstraintViolationException) {
            // Another was given the name since it was checked. Postgres answers nothing more in a transaction that failed,
            // so this has to be outside it.
            throw ValidationException::withMessages(['name' => Initiative::nameTakenMessage($project, $texts['name'])]);
        }

        return $initiative;
    }
}
