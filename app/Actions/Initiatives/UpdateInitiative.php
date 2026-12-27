<?php

namespace App\Actions\Initiatives;

use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Changes an initiative's name, summary, status and description. Its name stays unique in its project, ignoring
 * case, and its summary one line.
 */
class UpdateInitiative
{
    /**
     * @throws ValidationException
     */
    public function handle(
        Initiative $initiative,
        string $name,
        ?string $summary,
        InitiativeStatus $status,
        ?string $description,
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

        $validator->after(function ($validator) use ($initiative, $name): void {
            if (! $validator->errors()->has('name') && Initiative::nameIsTaken($initiative->project, $name, $initiative)) {
                $validator->errors()->add('name', "{$initiative->project->key} already has an initiative called {$name}.");
            }
        });

        $validator->validate();

        $initiative->update([
            'name' => $name,
            'summary' => $summary,
            'status' => $status,
            'description' => $description,
        ]);

        return $initiative;
    }
}
