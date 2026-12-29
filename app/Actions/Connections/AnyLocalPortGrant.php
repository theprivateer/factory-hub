<?php

namespace App\Actions\Connections;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use Override;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The OAuth server's code grant, except that a client registered with `http://localhost` may go back to it on another
 * port, as Claude Code listens on a new one each time. The server allows that itself, but only for `127.0.0.1` and
 * `[::1]`. Everything else in the address must be the same, and the code can only be swapped with the address it was
 * issued for.
 */
class AnyLocalPortGrant extends AuthCodeGrant
{
    #[Override]
    protected function validateRedirectUri(string $redirectUri, ClientEntityInterface $client, ServerRequestInterface $request): void
    {
        $rest = $this->afterLocalPort($redirectUri);

        if ($rest !== null) {
            foreach ((array) $client->getRedirectUri() as $registered) {
                if ($this->afterLocalPort($registered) === $rest) {
                    return;
                }
            }
        }

        parent::validateRedirectUri($redirectUri, $client, $request);
    }

    /**
     * What follows the port in an `http://localhost` address, or null for any other address. Only a path or a query may
     * follow, so `localhost.example.com` and `localhost:80@example.com` are other addresses.
     */
    private function afterLocalPort(string $address): ?string
    {
        if (preg_match('~\Ahttp://localhost(?::([1-9][0-9]{0,4}))?(|[/?].*)\z~', $address, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1] <= 65535 ? $matches[2] : null;
    }
}
