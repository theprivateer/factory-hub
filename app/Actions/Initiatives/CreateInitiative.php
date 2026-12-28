<?php

namespace App\Actions\Initiatives;

use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use App\Models\Project;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Makes an initiative in a project. Its name is unique in the project, ignoring case, and its summary is one line.
 */
class CreateInitiative
{
    /**
     * @throws ValidationException
     */
    public function handle(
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

        $initiative = new Initiative([...$texts, 'status' => $status]);
        $initiative->project()->associate($project);

        try {
            DB::transaction(fn () => $initiative->save());
        } catch (UniqueConstraintViolationException) {
            // Another was given the name since it was checked. Postgres answers nothing more in a transaction that failed,
            // so this has to be outside it.
            throw ValidationException::withMessages(['name' => Initiative::nameTakenMessage($project, $texts['name'])]);
        }

        return $initiative;
    }
}
