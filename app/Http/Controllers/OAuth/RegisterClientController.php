<?php

namespace App\Http\Controllers\OAuth;

use Illuminate\Database\Eloquent\Model;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Override;

/**
 * Lets an MCP client register itself, before anyone has signed in. It can do nothing until a person approves it. Where
 * it may send people back to is in config/mcp.php, and unused ones are deleted (ClearUnusedClients).
 */
class RegisterClientController extends OAuthRegisterController
{
    public const int NAME_LENGTH = 60;

    /**
     * The package would allow any address that starts with one in the config.
     */
    #[Override]
    protected function isValidRedirectUri(string $value): bool
    {
        return parent::isValidRedirectUri($value)
            && ($this->isLocalhostUrl($value) || in_array($value, $this->allowedDomains(), true));
    }

    /**
     * As they are in the config. The package adds a slash to each, which would refuse the address itself.
     *
     * @return array<int, string>
     */
    #[Override]
    protected function allowedDomains(): array
    {
        /** @var array<int, string> */
        return config('mcp.redirect_domains', []);
    }

    /**
     * For people only: Passport takes a token from a client with no provider under any guard.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    #[Override]
    protected function persistClientMetadata(mixed $client, array $validated): array
    {
        if ($client instanceof Model) {
            $client->forceFill(['provider' => 'users'])->save();
        }

        return parent::persistClientMetadata($client, $validated);
    }

    /**
     * The client chooses its name, and people read it before approving: so nothing that can't be seen, or that changes
     * the order of the text around it, and not long.
     *
     * @param  array<string, mixed>  $validated
     */
    #[Override]
    protected function resolveClientName(array $validated): string
    {
        $name = mb_scrub(parent::resolveClientName($validated));

        // Control, formatting and unassigned characters, then the letters, marks and symbols that show as nothing.
        $name = preg_replace('/[\p{Z}\s]+/u', ' ', $name) ?? '';
        $name = preg_replace('/[\p{C}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0100}-\x{E01EF}]+/u', '', $name) ?? '';
        $name = trim(mb_substr(trim(preg_replace('/ {2,}/', ' ', $name) ?? ''), 0, self::NAME_LENGTH));

        return $name === '' ? 'MCP client' : $name;
    }
}
