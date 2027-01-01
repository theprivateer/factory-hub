<?php

namespace App\Actions\GitHub;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use OpenSSLAsymmetricKey;
use SensitiveParameter;

/**
 * Reads from GitHub's API as Hub's own GitHub App (docs/github-app.md). It signs in when it first has something to read,
 * and keeps its token in memory only, so use a new one for each run.
 *
 * Every failure is a GitHubReadFailed, which says nothing secret or private. So never call throw() on a response here, as
 * Laravel's message quotes the body, and never let a client's own exception out.
 */
class GitHubApp
{
    private const string ADDRESS = 'https://api.github.com';

    /** How many times each request is tried, a second apart, when GitHub is down. */
    private const int TRIES = 3;

    /** How many requests in a row can go unanswered before it's no use asking for more. */
    private const int UNANSWERED_LIMIT = 3;

    /** @var array{id: int, account_id: int}|null */
    private ?array $installation = null;

    private ?string $token = null;

    private ?CarbonImmutable $tokenExpiresAt = null;

    private int $unanswered = 0;

    /**
     * Whether Hub has no app to read as. With only one of the settings it has, and that's a mistake to report.
     */
    public function isNotSetUp(): bool
    {
        return $this->clientId() === '' && $this->encodedPrivateKey() === '';
    }

    /**
     * Check the settings without asking GitHub anything.
     *
     * @throws GitHubReadFailed
     */
    public function ensureSettings(): void
    {
        $missing = array_keys(array_filter([
            'GITHUB_APP_CLIENT_ID' => $this->clientId() === '',
            'GITHUB_APP_PRIVATE_KEY' => $this->encodedPrivateKey() === '',
        ]));

        if ($missing !== []) {
            throw new GitHubReadFailed('Set '.implode(' and ', $missing).' first (docs/github-app.md, step 4).', stops: true);
        }

        $this->privateKey();
    }

    /**
     * The id of the account the app is installed on.
     *
     * @throws GitHubReadFailed
     */
    public function accountId(): int
    {
        return $this->installation()['account_id'];
    }

    /**
     * A pull request as GitHub has it now, or null when there isn't one or the app can't see it.
     *
     * @param  string  $repositoryName  with its owner, such as `example/demo`
     * @return array<mixed>|null
     *
     * @throws GitHubReadFailed
     */
    public function pullRequest(string $repositoryName, int $number): ?array
    {
        $repository = implode('/', array_map(rawurlencode(...), explode('/', $repositoryName)));
        $response = $this->ask('GET', "/repos/{$repository}/pulls/{$number}", $this->token());

        return match (true) {
            $response->ok() => $this->decoded($response) ?? throw new GitHubReadFailed("GitHub's answer couldn't be read: it isn't JSON."),
            $response->notFound() => null,
            in_array($response->status(), [401, 403, 429], true) => throw $this->refusal($response),
            default => throw new GitHubReadFailed("GitHub gave an answer Hub has no use for ({$response->status()})."),
        };
    }

    /**
     * @return array{id: int, account_id: int}
     */
    private function installation(): array
    {
        if ($this->installation !== null) {
            return $this->installation;
        }

        $installations = $this->signingIn('GET', '/app/installations');

        if (count($installations) !== 1) {
            throw new GitHubReadFailed($installations === []
                ? "The GitHub App isn't installed on any account."
                : 'The GitHub App is installed on more than one account, and Hub reads only one.', stops: true);
        }

        $id = data_get($installations, '0.id');
        $accountId = data_get($installations, '0.account.id');

        if (! is_int($id) || ! is_int($accountId)) {
            throw $this->unreadableSignIn();
        }

        return $this->installation = ['id' => $id, 'account_id' => $accountId];
    }

    /**
     * The installation's token, or a new one when it's about to run out.
     */
    private function token(): string
    {
        if ($this->token !== null && $this->tokenExpiresAt?->gt(CarbonImmutable::now()->addMinutes(5))) {
            return $this->token;
        }

        $answer = $this->signingIn('POST', "/app/installations/{$this->installation()['id']}/access_tokens");
        $token = $answer['token'] ?? null;
        $expiresAt = $answer['expires_at'] ?? null;

        // Its length and form are GitHub's business, but the HTTP client would quote one that can't go in a header.
        if (! is_string($token) || preg_match('/\A[\x21-\x7E]+\z/', $token) !== 1 || ! is_string($expiresAt)) {
            throw $this->unreadableSignIn();
        }

        try {
            $this->tokenExpiresAt = CarbonImmutable::parse($expiresAt);
        } catch (InvalidFormatException) {
            throw $this->unreadableSignIn();
        }

        return $this->token = $token;
    }

    /**
     * Ask for something as the app itself, which is only for signing in. Nothing can be read without it, so any failure
     * stops the run.
     *
     * @return array<mixed>
     */
    private function signingIn(string $method, string $path): array
    {
        try {
            $response = $this->ask($method, $path, $this->jwt());
        } catch (GitHubReadFailed $failure) {
            throw new GitHubReadFailed($failure->getMessage(), stops: true);
        }

        if ($response->successful()) {
            return $this->decoded($response) ?? throw $this->unreadableSignIn();
        }

        throw match ($response->status()) {
            403, 429 => $this->refusal($response),
            default => new GitHubReadFailed("GitHub wouldn't sign Hub in ({$response->status()}). Check the app's client ID, its private key and where it's installed.", stops: true),
        };
    }

    /**
     * Send a request, and again if GitHub is down. Any answer but a 5xx is given back.
     */
    private function ask(string $method, string $path, #[SensitiveParameter] string $token): Response
    {
        for ($try = 1; $try <= self::TRIES; $try++) {
            if ($try > 1) {
                Sleep::for(1)->second();
            }

            $response = $this->send($method, $path, $token);

            if ($response !== null && ! $response->serverError()) {
                $this->unanswered = 0;

                return $response;
            }
        }

        $this->unanswered++;

        throw new GitHubReadFailed(
            $response === null ? "GitHub couldn't be reached." : "GitHub is having trouble ({$response->status()}).",
            stops: $this->unanswered >= self::UNANSWERED_LIMIT,
        );
    }

    /**
     * @return Response|null null when no whole answer came
     */
    private function send(string $method, string $path, #[SensitiveParameter] string $token): ?Response
    {
        try {
            return Http::baseUrl(self::ADDRESS)
                ->connectTimeout(5)
                ->timeout(15)
                ->accept('application/vnd.github+json')
                ->withHeader('X-GitHub-Api-Version', '2026-03-10')
                ->withUserAgent('Hub')
                ->withToken($token)
                // Guzzle drops the token when one goes to another host.
                ->withOptions(['allow_redirects' => ['max' => 3, 'protocols' => ['https']]])
                // An empty object, rather than Laravel's `[]` or no JSON at all.
                ->send($method, $path, $method === 'POST' ? ['json' => (object) []] : []);
        } catch (ConnectionException|RequestException|TransferException $exception) {
            $cause = $exception->getPrevious();

            if ($cause instanceof TooManyRedirectsException || $cause instanceof BadResponseException) {
                throw new GitHubReadFailed("GitHub sent Hub to another address that it won't follow.");
            }

            return null;
        }
    }

    /**
     * Why a 401, 403 or 429 stops the run, and when to try again if it's a limit.
     */
    private function refusal(Response $response): GitHubReadFailed
    {
        $status = $response->status();
        $wait = $response->header('retry-after');
        $reset = $response->header('x-ratelimit-reset');

        $tryAgainAt = match (true) {
            preg_match('/\A\d{1,6}\z/', $wait) === 1 => CarbonImmutable::now()->addSeconds((int) $wait),
            $response->header('x-ratelimit-remaining') === '0' && preg_match('/\A\d{1,11}\z/', $reset) === 1 => CarbonImmutable::createFromTimestampUTC((int) $reset),
            $status === 429 => CarbonImmutable::now()->addMinute(),
            default => null,
        };

        return new GitHubReadFailed($tryAgainAt === null
            ? "GitHub refused Hub ({$status}). Check the app's permissions and that it's still installed. If it's a limit, wait at least a minute."
            : "GitHub's limit is reached ({$status}). Try again after {$tryAgainAt->utc()->format('Y-m-d H:i:s')} UTC.", stops: true);
    }

    /**
     * @return array<mixed>|null null when it isn't JSON, or isn't an object or a list
     */
    private function decoded(Response $response): ?array
    {
        $answer = json_decode($response->body(), true);

        return is_array($answer) ? $answer : null;
    }

    private function unreadableSignIn(): GitHubReadFailed
    {
        return new GitHubReadFailed("GitHub's answer to signing in couldn't be read.", stops: true);
    }

    /**
     * A JSON Web Token that says Hub is the app: RS256, for the next 9 minutes of the 10 GitHub allows, and from a minute
     * ago in case the clocks differ.
     */
    private function jwt(): string
    {
        $now = CarbonImmutable::now();
        $unsigned = $this->encoded(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$this->encoded([
            'iat' => $now->subMinute()->getTimestamp(),
            'exp' => $now->addMinutes(9)->getTimestamp(),
            'iss' => $this->clientId(),
        ]);

        if (! openssl_sign($unsigned, $signature, $this->privateKey(), OPENSSL_ALGO_SHA256)) {
            throw $this->unreadableKey();
        }

        return $unsigned.'.'.$this->base64Url($signature);
    }

    /**
     * @param  array<string, int|string>  $part
     */
    private function encoded(array $part): string
    {
        return $this->base64Url(json_encode($part, JSON_THROW_ON_ERROR));
    }

    private function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function privateKey(): OpenSSLAsymmetricKey
    {
        $pem = base64_decode($this->encodedPrivateKey(), strict: true);
        $key = $pem === false ? false : openssl_pkey_get_private($pem);

        if ($key === false || (openssl_pkey_get_details($key)['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw $this->unreadableKey();
        }

        return $key;
    }

    private function unreadableKey(): GitHubReadFailed
    {
        return new GitHubReadFailed("GITHUB_APP_PRIVATE_KEY isn't an RSA private key in base64 (docs/github-app.md, step 4).", stops: true);
    }

    private function clientId(): string
    {
        return (string) config('services.github.app_client_id');
    }

    private function encodedPrivateKey(): string
    {
        return (string) config('services.github.app_private_key');
    }
}
