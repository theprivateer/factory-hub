<?php

namespace App\Actions\People;

use App\Contracts\Actor;
use App\Enums\Role;
use App\Models\Program;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Finds the person with an email address, or adds them as a member. Only a program or an admin can add someone, since
 * anyone added can sign in.
 *
 * Whoever is found is locked, so that they can't be removed or change address until the caller's transaction ends. No
 * refusal repeats the address, and it's marked sensitive, with the name, to keep both out of a logged error's trace.
 */
class FindOrAddPerson
{
    public function __construct(private ValidatePerson $validate, private AddPerson $addPerson) {}

    /**
     * Call it inside a transaction, after locking any issues.
     *
     * @param  string|null  $name  only for someone new. The name Hub already has stays
     * @return array{person: User, added: bool}
     *
     * @throws ValidationException
     */
    public function handle(Actor $actor, #[\SensitiveParameter] string $email, #[\SensitiveParameter] ?string $name = null): array
    {
        $person = $this->find($email);

        if ($person !== null) {
            return ['person' => $person, 'added' => false];
        }

        if (! $this->canAddPeople($actor)) {
            throw $this->refusal('Nobody in Hub has that address, and only an admin can add people. Ask an admin to add them first.');
        }

        if ($name === null || trim(str_replace("\0", '', $name)) === '') {
            throw $this->refusal('Nobody in Hub has that address. Give a name too, to add them.');
        }

        // Names are shown in replies, where an address mustn't be.
        if (str_contains($name, '@')) {
            throw $this->refusal("Give the person's name, not an address.");
        }

        // Checked here first, so that all AddPerson can still refuse is an address someone has just been given.
        try {
            $details = $this->validate->clean($name, $email);
        } catch (ValidationException $refusal) {
            // Its own words are for a form with an email field.
            throw isset($refusal->errors()['email'])
                ? $this->refusal("reporter_email isn't a whole email address. Check it and send the call again.")
                : $refusal;
        }

        try {
            return ['person' => $this->addPerson->handle($details['name'], $details['email'], Role::Member), 'added' => true];
        } catch (ValidationException) {
            // Its message has the address in it.
            $person = $this->find($email) ?? throw $this->refusal('That address has just changed in Hub. Send the same call again.');

            return ['person' => $person, 'added' => false];
        }
    }

    /**
     * The person with an address, in any case, locked. Call it inside a transaction.
     */
    public function find(#[\SensitiveParameter] string $email): ?User
    {
        return User::query()->where('email', User::normaliseEmail($email))->sharedLock()->first();
    }

    private function canAddPeople(Actor $actor): bool
    {
        return $actor instanceof Program || ($actor instanceof User && $actor->isStillAdmin());
    }

    private function refusal(string $message): ValidationException
    {
        return ValidationException::withMessages(['reporter' => $message]);
    }
}
