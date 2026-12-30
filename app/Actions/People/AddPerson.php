<?php

namespace App\Actions\People;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds a person to Hub. They aren't sent anything: they sign in by asking for a link with their address.
 */
class AddPerson
{
    public function __construct(private ValidatePerson $validate) {}

    /**
     * @throws ValidationException
     */
    public function handle(#[\SensitiveParameter] string $name, #[\SensitiveParameter] string $email, Role $role): User
    {
        $details = $this->validate->handle($name, $email);

        try {
            return DB::transaction(fn (): User => User::query()->create([...$details, 'role' => $role]));
        } catch (UniqueConstraintViolationException) {
            throw $this->validate->taken($details['email']);
        }
    }
}
