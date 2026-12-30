<?php

namespace App\Models;

use App\Contracts\Actor;
use App\Enums\Role;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * A person in Hub. People sign in with an emailed link; there are no passwords.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Role $role
 * @property Carbon|null $email_verified_at
 * @property string|null $remember_token
 * @property CarbonImmutable|null $last_signed_in_at Set only by RecordSignIn
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, LoginToken> $loginTokens
 */
#[Fillable(['name', 'email', 'role'])]
#[Hidden(['remember_token'])]
class User extends Authenticatable implements Actor, OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Everything that records its actor, with HasActor.
     *
     * @var list<class-string<Model>>
     */
    public const array MADE = [
        Issue::class,
        IssueStatusChange::class,
        IssueChange::class,
        IssueLink::class,
        Comment::class,
        Initiative::class,
        InitiativeChange::class,
        DescriptionVersion::class,
        Upload::class,
    ];

    /**
     * A new person is a member unless they're made an admin.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role' => 'member',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_signed_in_at' => 'datetime',
            'role' => Role::class,
        ];
    }

    /**
     * People have no password. Laravel ignores a remember cookie unless this is a string, and an empty one matches no
     * password, so the cookie's token alone decides who comes back.
     */
    public function getAuthPassword(): string
    {
        return '';
    }

    /**
     * Normalise an email address the way it's stored and looked up: trimmed, lower-case, and without null bytes, because
     * Postgres refuses them.
     */
    public static function normaliseEmail(string $email): string
    {
        return Str::lower(trim(str_replace("\0", '', $email)));
    }

    /**
     * Lock a person, along with every admin, for an admin to change or remove them. All are locked in one query and in id
     * order, so when two admins demote each other at the same moment, the second waits and is then refused. Nobody can
     * demote or remove themselves, so there's always an admin left.
     *
     * Call it inside a transaction, before changing anything.
     *
     * @return self|null the person as they are now, or null when they've gone
     *
     * @throws AuthorizationException when whoever is doing it isn't an admin any more
     */
    public static function lockForAdmin(self $by, self $person): ?self
    {
        $locked = self::query()
            ->where(fn (Builder $query) => $query->where('role', Role::Admin)->orWhere('id', $person->id))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($locked->firstWhere('id', $by->id)?->role !== Role::Admin) {
            throw new AuthorizationException;
        }

        return $locked->firstWhere('id', $person->id);
    }

    /**
     * Lock the person an issue is to come from, so that they can't be removed until it's saved.
     *
     * Call it inside a transaction.
     *
     * @throws ValidationException with `reporter`, when they've gone
     */
    public static function lockReporter(self $reporter): self
    {
        return self::query()->whereKey($reporter->getKey())->sharedLock()->first()
            ?? throw ValidationException::withMessages([
                'reporter' => "{$reporter->name} isn't in Hub any more. Choose another reporter.",
            ]);
    }

    /**
     * Whether the person is an admin now, whatever this model was loaded with. They're locked, so they stay one until the
     * transaction ends.
     *
     * Call it inside a transaction.
     */
    public function isStillAdmin(): bool
    {
        return self::query()->whereKey($this->getKey())->sharedLock()->first()?->role === Role::Admin;
    }

    /**
     * Whether the person is the actor of anything: an issue, an initiative, a change to either, a link, a comment, a
     * description's version or an upload. The columns have no foreign key, so removing them would leave history with
     * nobody's name on it.
     */
    public function hasMadeAnything(): bool
    {
        foreach (self::MADE as $model) {
            if ($model::query()->where(['actor_type' => $this->getMorphClass(), 'actor_id' => $this->id])->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keep email addresses trimmed and lower-case, because Postgres compares case-sensitively.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => self::normaliseEmail($value),
        );
    }

    /**
     * The sign-in links this person has been sent.
     *
     * @return HasMany<LoginToken, $this>
     */
    public function loginTokens(): HasMany
    {
        return $this->hasMany(LoginToken::class);
    }

    public function actorName(): string
    {
        return $this->name;
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }
}
