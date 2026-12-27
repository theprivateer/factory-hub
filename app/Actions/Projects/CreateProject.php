<?php

namespace App\Actions\Projects;

use App\Models\Project;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Makes a project with a name and a unique key.
 */
class CreateProject
{
    /**
     * @throws ValidationException
     */
    public function handle(string $name, string $key): Project
    {
        $name = trim($name);
        $key = Project::normaliseKey($key);

        Validator::make(
            ['name' => $name, 'key' => $key],
            [
                'name' => ['required', 'string', 'max:255'],
                'key' => ['required', 'regex:'.Project::KEY_PATTERN, Rule::unique('projects', 'key')],
            ],
            [
                'key.regex' => 'A key is 2 to 5 capital letters or digits, starting with a letter.',
            ],
        )->validate();

        return Project::query()->create(['name' => $name, 'key' => $key]);
    }
}
