<?php

namespace App\Http\Controllers\OAuth;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Swaps a code or a refresh token for new tokens, with the client locked. Passport checks the old one and saves the new
 * ones in separate statements, so without the lock, revoking a connection in between would miss the new ones, and two
 * requests at once could both use one code. RevokeConnection takes the same lock.
 *
 * A request that fails saves nothing. Passport changes nothing when it refuses one, so there's no revocation to undo.
 */
class IssueTokenController extends AccessTokenController
{
    #[Override]
    public function issueToken(ServerRequestInterface $psrRequest, ResponseInterface $psrResponse): Response
    {
        return DB::transaction(function () use ($psrRequest, $psrResponse): Response {
            $clientId = $this->clientId($psrRequest);

            if ($clientId !== null) {
                Client::query()->whereKey($clientId)->lockForUpdate()->value('id');
            }

            return parent::issueToken($psrRequest, $psrResponse);
        });
    }

    /**
     * The client's id, found where the OAuth server looks for it: the body, then the Basic user name. Null when it isn't
     * a UUID, since Postgres fails on anything else, and the OAuth server refuses it.
     */
    private function clientId(ServerRequestInterface $psrRequest): ?string
    {
        $clientId = ((array) $psrRequest->getParsedBody())['client_id'] ?? '';
        $clientId = is_scalar($clientId) ? trim((string) $clientId) : null;

        if ($clientId === '') {
            $clientId = trim((string) request()->getUser());
        }

        return Str::isUuid($clientId) ? $clientId : null;
    }
}
