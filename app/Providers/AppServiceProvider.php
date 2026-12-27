<?php

namespace App\Providers;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
