<?php

namespace App\Actions\Projects;

use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Renames a project or changes its key. The key can't change once the project has issues.
 *
 * It re-reads the project with its row locked before checking, so a stale model can't change the key of a project
 * that's had an issue since it was loaded, and no issue can be numbered between the check and the change.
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

        DB::transaction(function () use ($project, $name, $key): void {
            $locked = Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();

            $validator = Validator::make(
                ['name' => $name, 'key' => $key],
                [
                    'name' => ['required', 'string', 'max:255'],
                    'key' => ['required', 'regex:'.Project::KEY_PATTERN, Rule::unique('projects', 'key')->ignore($locked)],
                ],
                [
                    'key.regex' => 'A key is 2 to 5 capital letters or digits, starting with a letter.',
                ],
            );

            $validator->after(function ($validator) use ($locked, $key): void {
                if ($locked->hasIssues() && $key !== $locked->key && ! $validator->errors()->has('key')) {
                    $validator->errors()->add('key', "A project's key can't change once it has issues.");
                }
            });

            $validator->validate();

            $locked->update(['name' => $name, 'key' => $key]);
        });

        return $project->refresh();
    }
}
