<?php

namespace App\Actions\People;

use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Cleans up and checks a person's name and email address, for AddPerson and UpdatePerson. An address has to be one the
 * sign-in page accepts, and nobody else's, in any case.
 */
class ValidatePerson
{
    /**
     * @param  User|null  $person  The person being changed, whose own address isn't taken.
     * @return array{name: string, email: string} as they're stored
     *
     * @throws ValidationException
     */
    public function handle(#[\SensitiveParameter] string $name, #[\SensitiveParameter] string $email, ?User $person = null): array
    {
        $details = $this->clean($name, $email);

        $taken = User::query()
            ->where('email', $details['email'])
            ->when($person !== null, fn ($query) => $query->whereKeyNot($person?->getKey()))
            ->exists();

        if ($taken) {
            throw $this->taken($details['email']);
        }

        return $details;
    }

    /**
     * Everything but whether the address is taken. No refusal repeats what was given.
     *
     * @return array{name: string, email: string} as they're stored
     *
     * @throws ValidationException
     */
    public function clean(#[\SensitiveParameter] string $name, #[\SensitiveParameter] string $email): array
    {
        $details = [
            'name' => trim(str_replace("\0", '', $name)),
            'email' => User::normaliseEmail($email),
        ];

        Validator::make($details, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
        ])->validate();

        return $details;
    }

    /**
     * The refusal of an address someone else has. The actions also give it when the database refuses one that was taken
     * since it was checked.
     */
    public function taken(string $email): ValidationException
    {
        return ValidationException::withMessages(['email' => "Someone in Hub already has the address {$email}."]);
    }
}
