<?php

namespace App\Actions\Projects;

use App\Models\Project;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Renames a project or changes its key. The key can't change once the project has issues.
 */
class UpdateProject
{
    /**
     * @throws ValidationException
     */
    public function handle(Project $project, string $name, string $key): Project
    {
        $name = trim($name);
        $key = Project::normaliseKey($key);

        $validator = Validator::make(
            ['name' => $name, 'key' => $key],
            [
                'name' => ['required', 'string', 'max:255'],
                'key' => ['required', 'regex:'.Project::KEY_PATTERN, Rule::unique('projects', 'key')->ignore($project)],
            ],
            [
                'key.regex' => 'A key is 2 to 5 capital letters or digits, starting with a letter.',
            ],
        );

        $validator->after(function ($validator) use ($project, $key): void {
            if ($project->hasIssues() && $key !== $project->key && ! $validator->errors()->has('key')) {
                $validator->errors()->add('key', "A project's key can't change once it has issues.");
            }
        });

        $validator->validate();

        $project->update(['name' => $name, 'key' => $key]);

        return $project;
    }
}
