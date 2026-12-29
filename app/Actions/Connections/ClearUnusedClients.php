<?php

namespace App\Actions\Connections;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Laravel\Passport\Client;

/**
 * Deletes the OAuth clients that registered themselves over a day ago and that nobody has approved, since anyone can
 * register one. One that has ever had a code or a token is kept, and so are the clients Hub makes for tokens made by
 * name, which have a secret. Run daily (routes/console.php).
 */
class ClearUnusedClients
{
    public function handle(): void
    {
        Client::query()
            ->where('provider', 'users')
            ->whereNull('secret')
            ->where('created_at', '<=', CarbonImmutable::now()->subDay())
            ->whereNotExists(fn (Builder $query) => $query->from('oauth_access_tokens')->whereColumn('client_id', 'oauth_clients.id'))
            ->whereNotExists(fn (Builder $query) => $query->from('oauth_auth_codes')->whereColumn('client_id', 'oauth_clients.id'))
            ->delete();
    }
}
