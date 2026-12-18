<?php

namespace App\Actions\Initiatives;

use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use App\Models\Project;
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
        $name = trim($name);
        $summary = filled($summary) ? trim($summary) : null;
        $description = filled($description) ? trim($description) : null;

        $validator = Validator::make(
            ['name' => $name, 'summary' => $summary, 'description' => $description],
            [
                'name' => ['required', 'string', 'max:255'],
                'summary' => ['nullable', 'string', 'max:255', 'not_regex:/[\r\n]/'],
                'description' => ['nullable', 'string'],
            ],
            [
                'summary.not_regex' => 'A summary is one line.',
            ],
        );

        $validator->after(function ($validator) use ($project, $name): void {
            if (! $validator->errors()->has('name') && Initiative::nameIsTaken($project, $name)) {
                $validator->errors()->add('name', "{$project->key} already has an initiative called {$name}.");
            }
        });

        $validator->validate();

        $initiative = new Initiative([
            'name' => $name,
            'summary' => $summary,
            'status' => $status,
            'description' => $description,
        ]);
        $initiative->project()->associate($project);
        $initiative->save();

        return $initiative;
    }
}
