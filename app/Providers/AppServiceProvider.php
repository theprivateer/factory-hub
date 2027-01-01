<?php

namespace App\Providers;

use App\Actions\Connections\HubCodeGrant;
use App\Actions\SignIn\RecordSignIn;
use App\Contracts\Actor;
use App\Enums\Role;
use App\Models\Program;
use App\Models\Upload;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use RuntimeException;
use Spatie\Backup\Config\Config as BackupSettings;
use Spatie\Backup\Events\BackupManifestWasCreated;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Here, as Passport boots before this provider does. It would add pages for connecting a device, and a route that
        // gives a signed-in browser a token that Admin can't list or revoke. routes/ai.php has the routes Hub needs.
        Passport::ignoreRoutes();
        Passport::$deviceCodeGrantEnabled = false;

        // In place of the same grant, set up as PassportServiceProvider::makeAuthCodeGrant() does.
        $this->app->extend(AuthorizationServer::class, function (AuthorizationServer $server): AuthorizationServer {
            $grant = new HubCodeGrant(
                $this->app->make(AuthCodeRepository::class),
                $this->app->make(RefreshTokenRepository::class),
                CarbonInterval::minutes(10),
            );
            $grant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());
            $server->enableGrantType($grant, Passport::tokensExpireIn());

            return $server;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRateLimiting();
        $this->configureMorphMap();
        $this->configurePassport();
        $this->configureGates();
        $this->recordSignIns();
        $this->serveLocalDownloads();
        $this->requireEncryptedBackups();
    }

    /**
     * A backup holds private pull request text, addresses, sessions and sign-in tokens. With no password, or no AES in
     * PHP's zip extension, the package makes a plain zip and says nothing, so stop before the zip: the package then
     * reports the failure as it does any other.
     */
    protected function requireEncryptedBackups(): void
    {
        Event::listen(function (BackupManifestWasCreated $event): void {
            $backup = app(BackupSettings::class)->backup;

            if ($backup->password === null || ! $backup->encryption->shouldEncrypt()) {
                throw new RuntimeException("Set BACKUP_ARCHIVE_PASSWORD: Hub doesn't make a backup that isn't encrypted.");
            }
        });
    }

    /**
     * The local disk's signed download links send a file as /uploads does. The framework's own answer takes the type
     * from the contents, so HTML named .txt would go out as a page, and it would serve any file on the disk.
     */
    protected function serveLocalDownloads(): void
    {
        Storage::disk('files')->serveUsing(function (Request $request, string $path): StreamedResponse {
            $upload = Upload::query()->where('path', $path)->whereNotNull('finished_at')->first() ?? abort(404);
            $response = $upload->localResponse();

            // The framework replaces all the headers of an answer with no policy, so a PDF gets one that doesn't stop
            // it opening.
            if (! $response->headers->has('Content-Security-Policy')) {
                $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
            }

            return $response;
        });
    }

    /**
     * Keep when each person last signed in on the website. Tokens have their own record, RecordTokenUse.
     */
    protected function recordSignIns(): void
    {
        Event::listen(function (Login $event): void {
            if ($event->guard === 'web' && $event->user instanceof User) {
                app(RecordSignIn::class)->handle($event->user);
            }
        });
    }

    /**
     * `admin` is for what only an admin sees and opens: the Admin page and its link in the sidebar, and the
     * approval page's sentence about adding people.
     */
    protected function configureGates(): void
    {
        Gate::define('admin', fn (User $user): bool => $user->role === Role::Admin);
    }

    /**
     * Store an actor's type (App\Contracts\Actor) as `user` or `program` rather than its class name, so records keep
     * their actor if a model moves. Not enforced: Livewire would throw when it serialises a model that isn't mapped.
     */
    protected function configureMorphMap(): void
    {
        Relation::morphMap([
            'user' => User::class,
            'program' => Program::class,
        ]);
    }

    /**
     * Personal access tokens, programs' and people's, last a year. What a person connects through OAuth, such as Claude
     * Code, gets a token for a day at a time, and ends once it's been unused for 90 days. Both sign in to /mcp through the
     * `token-auth` middleware group (bootstrap/app.php). The HTTP API takes only a program's, through `program-auth`.
     *
     * `mcp:use` is the only scope, and what a client that asks for none gets. A program's token has them all.
     */
    protected function configurePassport(): void
    {
        Passport::personalAccessTokensExpireIn(CarbonInterval::year());
        Passport::tokensExpireIn(CarbonInterval::day());
        Passport::refreshTokensExpireIn(CarbonInterval::days(90));

        Passport::tokensCan(['mcp:use' => 'Use Hub as you']);
        Passport::defaultScopes('mcp:use');
        Passport::authorizationView('oauth.authorize');
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );
    }

    /**
     * Limit how often sign-in links can be asked for: 5 a minute for an address, and 20 a minute from one IP address.
     * And `/mcp` and the HTTP API, each to 300 calls a minute for each person or program, counted apart, and MCP clients
     * registering, which anyone can do, to 10 a minute from one IP address and 60 an hour in all.
     */
    protected function configureRateLimiting(): void
    {
        $perActor = function (Request $request): Limit {
            $actor = $request->user();

            // With the type, as a person and a program can have the same id.
            return Limit::perMinute(300)->by($actor instanceof Actor ? "{$actor->getMorphClass()}:{$actor->getKey()}" : "ip:{$request->ip()}");
        };

        // Laravel keeps each limiter's count under its own name.
        RateLimiter::for('mcp', $perActor);
        RateLimiter::for('api', $perActor);

        RateLimiter::for('oauth-register', fn (Request $request): array => [
            Limit::perMinute(10)->by('ip:'.$request->ip()),
            Limit::perHour(60)->by('all'),
        ]);

        RateLimiter::for('sign-in-links', function (Request $request): array {
            $tooMany = fn (): RedirectResponse => redirect()->route('login')
                ->withInput($request->only('email'))
                ->withErrors(['email' => 'Too many sign-in requests. Try again in a minute.']);

            $email = $request->input('email');

            return [
                Limit::perMinute(5)
                    ->by('email:'.(is_string($email) ? User::normaliseEmail($email) : ''))
                    ->response($tooMany),
                Limit::perMinute(20)
                    ->by('ip:'.$request->ip())
                    ->response($tooMany),
            ];
        });
    }
}
