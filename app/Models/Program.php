<?php

namespace App\Models;

use App\Contracts\Actor;
use Database\Factories\ProgramFactory;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * A program that connects to Hub with an identity of its own, such as the factory, the capture processor or Caitlin's
 * report sender. It signs in with personal access tokens through the `program` guard, and is the actor for what it
 * changes.
 *
 * GitHub's never connects: it's only the actor for the issues CloseFixedIssues closes.
 *
 * @property int $id
 * @property string $name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name'])]
class Program extends Model implements Actor, AuthenticatableContract, OAuthenticatable
{
    /** @use HasFactory<ProgramFactory> */
    use Authenticatable, HasApiTokens, HasFactory;

    /**
     * Whether a program already has this name, ignoring case.
     */
    public static function nameIsTaken(string $name): bool
    {
        return static::findByName($name) !== null;
    }

    /**
     * Find a program by its name, ignoring case.
     */
    public static function findByName(string $name): ?self
    {
        return static::query()->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->first();
    }

    /**
     * GitHub's program, made the first time it's needed. createOrFirst() makes it in a savepoint, so when another worker
     * makes it at the same moment, the transaction this is in carries on.
     */
    public static function gitHub(): self
    {
        return static::findByName('GitHub') ?? static::query()->createOrFirst(['name' => 'GitHub']);
    }

    public function actorName(): string
    {
        return $this->name;
    }
}
