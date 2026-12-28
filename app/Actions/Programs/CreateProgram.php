<?php

namespace App\Actions\Programs;

use App\Models\Program;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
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
        // Postgres refuses null bytes.
        $name = trim(str_replace("\0", '', $name));

        $validator = Validator::make(
            ['name' => $name],
            ['name' => ['required', 'string', 'max:255']],
        );

        $validator->after(function ($validator) use ($name): void {
            if (! $validator->errors()->has('name') && Program::nameIsTaken($name)) {
                $validator->errors()->add('name', $this->takenMessage($name));
            }
        });

        $validator->validate();

        try {
            return DB::transaction(fn (): Program => Program::query()->create(['name' => $name]));
        } catch (UniqueConstraintViolationException) {
            // Another was given the name since it was checked.
            throw ValidationException::withMessages(['name' => $this->takenMessage($name)]);
        }
    }

    private function takenMessage(string $name): string
    {
        return "There's already a program called {$name}.";
    }
}
