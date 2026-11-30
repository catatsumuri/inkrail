<?php

use App\Http\Controllers\Settings\ApiTokenController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
/* @chisel-password-confirmation */
use App\Http\Controllers\Settings\SessionController;
use Illuminate\Auth\Middleware\RequirePassword;
/* @end-chisel-password-confirmation */
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        /* @chisel-password-confirmation */
        ->middleware(config('features.password_confirmation', true) ? RequirePassword::class : [])
        /* @end-chisel-password-confirmation */
        ->name('security.edit');

    /* @chisel-password-confirmation */
    if (config('features.password_confirmation', true)) {
        Route::middleware(RequirePassword::using(passwordTimeoutSeconds: 900))->group(function () {
            Route::get('settings/api-tokens', [ApiTokenController::class, 'index'])->name('api-tokens.index');
            Route::post('settings/api-tokens', [ApiTokenController::class, 'store'])
                ->middleware('throttle:api-token-creation')->name('api-tokens.store');
            Route::delete('settings/api-tokens/{token}', [ApiTokenController::class, 'destroy'])
                ->middleware('throttle:api-token-revocation')->name('api-tokens.destroy');

            Route::get('settings/sessions', [SessionController::class, 'index'])
                ->name('sessions.index');

            Route::middleware('throttle:session-revocation')->group(function () {
                Route::delete('settings/sessions/all', [SessionController::class, 'destroyAll'])
                    ->name('sessions.destroy-all');
                Route::delete('settings/sessions', [SessionController::class, 'destroyOthers'])
                    ->name('sessions.destroy-others');
                Route::delete('settings/sessions/{fingerprint}', [SessionController::class, 'destroy'])
                    ->name('sessions.destroy');
            });
        });
    }
    /* @end-chisel-password-confirmation */

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/appearance')->name('appearance.edit');
});

/* @chisel-passkeys */
if (Features::enabled(Features::passkeys())) {
    Route::get('.well-known/passkey-endpoints', function () {
        return response()->json([
            'enroll' => route('security.edit'),
            'manage' => route('security.edit'),
        ]);
    })->name('well-known.passkeys');
}
/* @end-chisel-passkeys */
