<?php

namespace App\Actions\Connections;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lists what people have connected to Hub that still works: one for each person and OAuth client, with an access token
 * that's in date, or a refresh token that can get another. A refresh token doesn't need its access token to work.
 *
 * Its dates come from every token it's had, because each refresh revokes the one before.
 */
class ListConnections
{
    /**
     * By the person's name, then the client's. Tokens made by name and programs' tokens aren't connections.
     *
     * @return Collection<int, Connection>
     */
    public function handle(): Collection
    {
        $now = now();

        return DB::table('oauth_access_tokens as tokens')
            ->join('users', 'users.id', '=', 'tokens.user_id')
            ->join('oauth_clients as clients', 'clients.id', '=', 'tokens.client_id')
            ->leftJoin('oauth_refresh_tokens as refreshes', 'refreshes.access_token_id', '=', 'tokens.id')
            ->where('clients.revoked', false)
            // A program can have the same id as a person. A client with no provider is for people.
            ->where(fn (Builder $query) => $query
                ->whereNull('clients.provider')
                ->orWhere('clients.provider', (new User)->getProviderName()))
            ->whereJsonDoesntContain('clients.grant_types', 'personal_access')
            ->groupBy('users.id', 'users.name', 'clients.id', 'clients.name')
            ->havingRaw(
                'bool_or((not tokens.revoked and tokens.expires_at > ?) or (not refreshes.revoked and refreshes.expires_at > ?))',
                [$now, $now],
            )
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->orderBy('clients.name')
            ->orderBy('clients.id')
            ->select([
                'users.id as person_id',
                'users.name as person_name',
                'clients.id as client_id',
                'clients.name as client_name',
            ])
            ->selectRaw('min(tokens.created_at) as connected_at, max(tokens.last_used_at) as last_used_at')
            ->get()
            ->map(fn (object $row): Connection => new Connection(
                personId: $row->person_id,
                personName: $row->person_name,
                clientId: $row->client_id,
                clientName: $row->client_name,
                connectedAt: CarbonImmutable::parse($row->connected_at),
                lastUsedAt: $row->last_used_at === null ? null : CarbonImmutable::parse($row->last_used_at),
            ));
    }
}
