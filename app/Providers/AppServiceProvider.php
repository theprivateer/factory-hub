<?php

namespace App\Providers;

use App\Actions\SignIn\RecordSignIn;
use App\Enums\Role;
use App\Models\Program;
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
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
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
     * `admin` is for what only an admin sees and opens: the Admin page and its link in the sidebar.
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
     * Personal access tokens, programs' and people's, last a year. Programs sign in through the `token-auth` middleware
     * group (bootstrap/app.php); scopes and the OAuth screens come with the MCP server.
     */
    protected function configurePassport(): void
    {
        Passport::personalAccessTokensExpireIn(CarbonInterval::year());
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
     */
    protected function configureRateLimiting(): void
    {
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
