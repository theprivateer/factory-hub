<?php

namespace App\Actions\People;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changes a person's name, email address and role, for an admin. Nobody can change their own role, so there's always an
 * admin left (see User::lockForAdmin()).
 *
 * A new address ends the unused sign-in links sent to the old one. The person stays signed in, and what they've connected
 * stays connected.
 */
class UpdatePerson
{
    public function __construct(private ValidatePerson $validate) {}

    /**
     * @throws AuthorizationException when whoever is doing it isn't an admin any more
     * @throws ValidationException with `person` when the person has gone, or by field
     */
    public function handle(User $by, User $person, #[\SensitiveParameter] string $name, #[\SensitiveParameter] string $email, Role $role): User
    {
        $details = $this->validate->handle($name, $email, $person);

        try {
            return DB::transaction(function () use ($by, $person, $details, $role): User {
                $locked = User::lockForAdmin($by, $person);

                if ($locked === null) {
                    throw ValidationException::withMessages(['person' => "{$person->name} isn't in Hub any more."]);
                }

                if ($locked->id === $by->id && $locked->role !== $role) {
                    throw ValidationException::withMessages(['role' => "You can't change your own role. Another admin has to."]);
                }

                if ($locked->email !== $details['email']) {
                    $locked->loginTokens()->whereNull('used_at')->delete();
                }

                $locked->update([...$details, 'role' => $role]);

                return $locked;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            // Someone was given the address since it was checked. Postgres answers nothing more in a transaction that
            // failed, so this has to be outside it.
            throw $this->validate->taken($details['email']);
        }
    }
}
