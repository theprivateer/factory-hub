<?php

namespace App\Actions\Connections;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\AuthCode;
use Laravel\Passport\Client;
use Laravel\Passport\DeviceCode;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

/**
 * Ends what a person has connected: every access token, the refresh tokens that could get more, and any code still to be
 * swapped for a token. Passport looks each one up when it's used, so they're refused from the very next request. The
 * client stays, since other people may use it, and connecting again needs the person's approval again.
 *
 * A program's tokens are never touched, although a program can have the same id as a person.
 */
class RevokeConnection
{
    /**
     * End the person's connection to one OAuth client.
     */
    public function handle(User $person, string $clientId): void
    {
        $this->revoke($person, Client::query()->whereKey($clientId));
    }

    /**
     * End everything the person has connected, and the tokens made for them by name.
     */
    public function everything(User $person): void
    {
        $this->revoke($person, Client::query());
    }

    /**
     * @param  Builder<Client>  $clients
     */
    private function revoke(User $person, Builder $clients): void
    {
        // A client with no provider is for people, as in HasApiTokens::tokens().
        $clientIds = $clients
            ->where(fn (Builder $query) => $query->whereNull('provider')->orWhere('provider', $person->getProviderName()))
            ->select('id');

        DB::transaction(function () use ($person, $clientIds): void {
            // IssueTokenController locks the client too, so a refresh under way finishes first and its new tokens are
            // seen below, or waits and finds its token revoked. In id order, so two of these can't block each other.
            (clone $clientIds)
                ->where(fn (Builder $query) => $query
                    ->whereIn('id', Token::query()->where('user_id', $person->id)->select('client_id'))
                    ->orWhereIn('id', AuthCode::query()->where('user_id', $person->id)->select('client_id')))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // By every access token, since a refresh token outlasts the one it came with.
            RefreshToken::query()
                ->whereIn('access_token_id', Token::query()->where('user_id', $person->id)->whereIn('client_id', $clientIds)->select('id'))
                ->where('revoked', false)
                ->update(['revoked' => true]);

            foreach ([Token::class, AuthCode::class, DeviceCode::class] as $model) {
                $model::query()
                    ->where('user_id', $person->id)
                    ->whereIn('client_id', $clientIds)
                    ->where('revoked', false)
                    ->update(['revoked' => true]);
            }
        });
    }
}
