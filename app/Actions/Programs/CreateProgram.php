<?php

namespace App\Actions\Programs;

use App\Models\Program;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Makes a program, such as the factory, that connects to Hub with tokens of its own. A program's name can't be used
 * by another program, in any case.
 */
class CreateProgram
{
    /**
     * @throws ValidationException
     */
    public function handle(string $name): Program
    {
        $name = trim($name);

        $validator = Validator::make(
            ['name' => $name],
            ['name' => ['required', 'string', 'max:255']],
        );

        $validator->after(function ($validator) use ($name): void {
            if (! $validator->errors()->has('name') && Program::nameIsTaken($name)) {
                $validator->errors()->add('name', "There's already a program called {$name}.");
            }
        });

        $validator->validate();

        return Program::query()->create(['name' => $name]);
    }
}
