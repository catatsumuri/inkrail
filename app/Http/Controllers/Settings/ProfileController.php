<?php

namespace App\Http\Controllers\Settings;

use App\Actions\LogSecurityEvent;
use App\Actions\Notifications\SendGeneralNotification;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Support\SecurityEvent;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(
        ProfileUpdateRequest $request,
        SendGeneralNotification $sendGeneralNotification,
        LogSecurityEvent $logSecurityEvent,
    ): RedirectResponse {
        $previousEmail = $request->user()->email;

        $request->user()->fill($request->profileData());

        $isEmailChanged = $request->user()->isDirty('email');
        $isUsernameChanged = $request->user()->isDirty('username');

        if ($isEmailChanged) {
            $request->user()->email_verified_at = null;
        }

        $saved = $request->user()->save();

        if (! $saved) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Profile could not be updated.')]);

            // withErrors (not a plain redirect) so Inertia treats this as a
            // failed submission: onSuccess must not fire and reset
            // isEmailChanged, which would hide the current_password field
            // while the page still shows the unsaved, attempted email. The
            // "profile" key isn't bound to any field's InputError, since
            // this isn't a validation failure of what the user typed.
            return back()->withErrors(['profile' => __('Profile could not be updated.')]);
        }

        if ($isEmailChanged) {
            $sendGeneralNotification->toEmailAddress(
                $previousEmail,
                SecurityEvent::EmailChanged->subject(),
                SecurityEvent::EmailChanged->mailBody(),
            );
            $logSecurityEvent('email.changed', $request->user());
        }

        if ($isUsernameChanged) {
            $logSecurityEvent('username.changed', $request->user());

            if ($isEmailChanged && $previousEmail !== null) {
                // Both changed: tell the address that was on the account before.
                $sendGeneralNotification->toEmailAddress(
                    $previousEmail,
                    SecurityEvent::UsernameChanged->subject(),
                    SecurityEvent::UsernameChanged->mailBody(),
                );
            } else {
                // An address that was only just added is not verified, so with no
                // earlier address the notice stays in the app.
                $sendGeneralNotification->handle(
                    $request->user(),
                    SecurityEvent::UsernameChanged->subject(),
                    SecurityEvent::UsernameChanged->mailBody(),
                    channels: $isEmailChanged ? ['database'] : ['mail'],
                    deferred: true,
                );
            }
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(
        ProfileDeleteRequest $request,
        SendGeneralNotification $sendGeneralNotification,
        LogSecurityEvent $logSecurityEvent,
    ): RedirectResponse {
        $user = $request->user();
        $email = $user->email;
        $userId = $user->getKey();

        $deleted = DB::transaction(function () use ($user): bool {
            if (! $user->delete()) {
                return false;
            }

            $user->tokens()->delete();

            return true;
        });

        if (! $deleted) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Your account could not be deleted.')]);

            return back()->withErrors(['account' => __('Your account could not be deleted.')]);
        }

        $logSecurityEvent('account.deleted', properties: ['user_id' => $userId], causer: $user);

        // Logging out would otherwise cycle and save() a remember token onto
        // this now-deleted (exists: false) model, re-inserting the row.
        $user->setRememberToken(null);
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $sendGeneralNotification->toEmailAddress(
            $email,
            SecurityEvent::AccountDeleted->subject(),
            SecurityEvent::AccountDeleted->mailBody(),
        );

        return redirect('/');
    }
}
