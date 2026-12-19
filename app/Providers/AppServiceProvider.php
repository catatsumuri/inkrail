<?php

namespace App\Providers;

use App\Actions\LogSecurityEvent;
use App\Actions\Notifications\SendThrowableAlert;
use App\Http\Responses\FailedPasswordResetResponse;
use App\Models\Article;
use App\Models\Book;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse as FailedPasswordResetResponseContract;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(FailedPasswordResetResponseContract::class, FailedPasswordResetResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        config(['sanctum.guard' => []]);
        RateLimiter::for('article-api-read', fn (Request $request) => Limit::perMinute(120)->by((string) $request->user()->getAuthIdentifier()));
        RateLimiter::for('article-api-write', fn (Request $request) => Limit::perMinute(30)->by((string) $request->user()->getAuthIdentifier()));
        $this->configureFailedJobAlerts();
        $this->configureSecurityEventLogging();
        $this->configureSecurityEventAccess();
        $this->configureZennPublishing();
        $this->configureArticleBackups();
        foreach (['api-token-creation', 'api-token-revocation'] as $limiter) {
            RateLimiter::for($limiter, fn (Request $request) => Limit::perMinute(6)->by((string) $request->user()->getAuthIdentifier()));
        }
    }

    /**
     * Notify the shared alert recipients when a queued job fails.
     */
    protected function configureFailedJobAlerts(): void
    {
        Event::listen(JobFailed::class, function (JobFailed $event): void {
            app(SendThrowableAlert::class)->handle($event->exception);
        });
    }

    /**
     * Only configured viewers with a verified email may read the security log.
     *
     * An email address only identifies a person once its owner has been
     * confirmed. A user model that cannot verify emails (Chisel removes
     * MustVerifyEmail when email verification is disabled) is therefore denied,
     * because the verified middleware lets such users through unchecked.
     */
    protected function configureSecurityEventAccess(): void
    {
        Gate::define('view-security-events', function (Authenticatable $user): bool {
            if (! $user instanceof MustVerifyEmail || ! $user->hasVerifiedEmail()) {
                return false;
            }

            $viewers = array_map(Str::lower(...), config('audit.security_viewers'));

            return in_array(Str::lower($user->getEmailForVerification()), $viewers, true);
        });
    }

    /**
     * Only configured publishers (matched by username) with a verified account may import from and send their own articles to Zenn.
     */
    protected function configureZennPublishing(): void
    {
        $isPublisher = static function (Authenticatable $user): bool {
            if (! $user instanceof User || ! $user->hasVerifiedEmail() || $user->username === null) {
                return false;
            }

            return in_array(Str::lower($user->username), array_map(Str::lower(...), config('articles.zenn_publishers')), true);
        };

        Gate::define('import-from-zenn', fn (Authenticatable $user): bool => $user instanceof User && ! $user->is_sandbox && $isPublisher($user));

        Gate::define('push-book-to-zenn', fn (Authenticatable $user, Book $book): bool => $isPublisher($user) && $book->user_id === $user->getAuthIdentifier());

        Gate::define('push-to-zenn', fn (Authenticatable $user, Article $article): bool => ! $article->isSandbox() && $isPublisher($user) && $article->user_id === $user->getAuthIdentifier());
    }

    /**
     * Allow every authenticated user to manage article backups.
     */
    protected function configureArticleBackups(): void
    {
        Gate::define('manage-article-backups', fn (Authenticatable $user): bool => $user instanceof User);
    }

    /**
     * Record successful account changes that are announced by Fortify events.
     */
    protected function configureSecurityEventLogging(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User && $event->user->is_sandbox) {
                app(LogSecurityEvent::class)('sandbox.started', $event->user, causer: $event->user);
            }
        });

        $saved = fn (User $user, string $key): bool => array_key_exists($key, $user->getPrevious()) && ! $user->isDirty($key);

        $record = function (object $event, string $name, ?Closure $stored = null, array $properties = []): void {
            $user = match (true) {
                $event instanceof PasswordReset,
                $event instanceof TwoFactorAuthenticationEnabled,
                $event instanceof TwoFactorAuthenticationDisabled,
                $event instanceof RecoveryCodesGenerated,
                $event instanceof PasskeyRegistered,
                $event instanceof PasskeyDeleted => $event->user,
                default => null,
            };

            if (! $user instanceof User || ($stored !== null && ! $stored($event))) {
                return;
            }

            app(LogSecurityEvent::class)($name, $user, $properties);
        };

        Event::listen(PasswordReset::class, fn (PasswordReset $event) => $record($event, 'password.reset'));

        /*
         * Fortify dispatches the two-factor events even when the underlying save
         * was cancelled or did not change anything. Each listener checks that the
         * attribute is among the last save's changes (previous values) and has no
         * unsaved change left, so a cancelled save cannot reuse an earlier save's
         * history and no extra query can fail.
         */
        Event::listen(TwoFactorAuthenticationEnabled::class, function (TwoFactorAuthenticationEnabled $event) use ($record, $saved): void {
            if (! Fortify::confirmsTwoFactorAuthentication()) {
                $record($event, 'mfa.enabled', fn ($event) => $saved($event->user, 'two_factor_secret'));
            }
        });

        /*
         * Unlike the listeners above, this one is not driven by Fortify's own
         * TwoFactorAuthenticationConfirmed event: that event dispatches
         * unconditionally even when the save changed nothing, and checking
         * its own save history (getPrevious()) is unreliable here, because
         * that history is only refreshed by a save that actually persisted a
         * change. A same-instance re-confirm that persists no change (e.g.
         * confirmed twice at the same instant) would keep replaying the
         * first confirmation's history and get recorded again. Eloquent's
         * "updated" event only fires once a save actually persisted a real
         * change, and getOriginal() at that point still holds the pre-save
         * value (syncOriginal() runs after, not before), so this is driven
         * from there instead.
         */
        User::updated(function (User $user): void {
            if (! Fortify::confirmsTwoFactorAuthentication()
                || ! $user->wasChanged('two_factor_confirmed_at')
                || $user->getOriginal('two_factor_confirmed_at') !== null) {
                return;
            }

            app(LogSecurityEvent::class)('mfa.enabled', $user);
        });

        Event::listen(TwoFactorAuthenticationDisabled::class, function (TwoFactorAuthenticationDisabled $event) use ($record, $saved): void {
            $wasActive = ! Fortify::confirmsTwoFactorAuthentication()
                || isset($event->user->getPrevious()['two_factor_confirmed_at']);

            $record(
                $event, 'mfa.disabled',
                fn ($event) => $saved($event->user, 'two_factor_secret'),
                ['was_active' => $wasActive],
            );
        });

        Event::listen(RecoveryCodesGenerated::class, fn (RecoveryCodesGenerated $event) => $record(
            $event, 'mfa.recovery_codes.regenerated',
            fn ($event) => $saved($event->user, 'two_factor_recovery_codes'),
        ));

        /*
         * Rejected sign-in attempts. The submitted credentials are never stored;
         * the subject is only set when the attempt matched an existing account.
         */
        Event::listen(Failed::class, fn (Failed $event) => app(LogSecurityEvent::class)->failure(
            'login.failed',
            $event->user instanceof User ? $event->user : null,
        ));

        Event::listen(TwoFactorAuthenticationFailed::class, fn (TwoFactorAuthenticationFailed $event) => app(LogSecurityEvent::class)->failure(
            'mfa.failed',
            $event->user,
            ['method' => request()->filled('recovery_code') ? 'recovery_code' : 'totp'],
        ));

        /*
         * laravel/passkeys also dispatches after a cancelled create or delete, so
         * check that the passkey row was really created or removed. Only the
         * passkey ID is stored; the user-supplied name is not.
         */
        Event::listen(PasskeyRegistered::class, fn (PasskeyRegistered $event) => $record(
            $event, 'passkey.created',
            fn (PasskeyRegistered $event) => $event->passkey->wasRecentlyCreated,
            ['passkey_id' => $event->passkey->getKey()],
        ));

        Event::listen(PasskeyDeleted::class, fn (PasskeyDeleted $event) => $record(
            $event, 'passkey.deleted',
            fn (PasskeyDeleted $event) => ! $event->passkey->exists,
            ['passkey_id' => $event->passkey->getKey()],
        ));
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

        Password::defaults(fn (): ?Password => $this->passwordDefaults());
    }

    /**
     * Build the default password rule from config/auth.php, falling back to
     * strict rules in production and Laravel's own defaults elsewhere.
     */
    protected function passwordDefaults(): ?Password
    {
        $minLength = config('auth.password_rules.min_length');
        $rules = config('auth.password_rules.rules');

        if ($minLength === null && $rules === null) {
            return app()->isProduction()
                ? Password::min(12)->mixedCase()->letters()->numbers()->symbols()->uncompromised()
                : null;
        }

        $password = Password::min((int) ($minLength ?? (app()->isProduction() ? 12 : 8)));

        $names = $rules === null
            ? (app()->isProduction() ? ['mixed_case', 'letters', 'numbers', 'symbols', 'uncompromised'] : [])
            : array_filter(array_map('trim', explode(',', (string) $rules)));

        foreach ($names as $name) {
            match ($name) {
                'mixed_case' => $password->mixedCase(),
                'letters' => $password->letters(),
                'numbers' => $password->numbers(),
                'symbols' => $password->symbols(),
                'uncompromised' => $password->uncompromised(),
                default => throw new InvalidArgumentException("Unknown password rule [{$name}] in PASSWORD_RULES."),
            };
        }

        return $password;
    }
}
