<?php

namespace App\Livewire\Profile;

use App\Actions\User\DeleteUserAccount;
use App\Notifications\TransactionalEmails\EmailAddressChanged;
use App\Rules\NotRecentlyUsedPassword;
use App\Services\AvatarStorageService;
use App\Support\InterfaceLocale;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\WithFileUploads;

class Index extends Component
{
    use WithFileUploads;

    public int $userId;

    public string $email;

    public string $current_password;

    public string $new_password;

    public string $new_password_confirmation;

    #[Validate('required')]
    public string $name;

    public string $new_email = '';

    /**
     * Current password, required before a change code is sent to a new address.
     */
    public string $email_change_password = '';

    public string $email_verification_code = '';

    public bool $show_email_change = false;

    public bool $show_verification = false;

    public bool $uses_sso = false;

    public ?string $sso_provider_label = null;

    public $avatar;

    /**
     * Interface language; "default" follows the instance default language.
     */
    public string $locale = 'default';

    public function uploadAvatar(AvatarStorageService $avatarStorage): bool
    {
        try {
            $this->validate([
                'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
            ]);

            $avatarStorage->store(Auth::user(), $this->avatar);
            $this->reset('avatar');
            $this->dispatch('avatar-updated', url: profile_avatar_url(Auth::user()->fresh()));
            $this->dispatch('success', __('Profile picture updated.'));

            return true;
        } catch (\Throwable $e) {
            handleError($e, $this);

            return false;
        }
    }

    public function removeAvatar(AvatarStorageService $avatarStorage): void
    {
        try {
            $avatarStorage->delete(Auth::user());
            $this->dispatch('avatar-updated', url: null);
            $this->dispatch('success', __('Profile picture removed.'));
        } catch (\Throwable $e) {
            handleError($e, $this);
        }
    }

    public function mount()
    {
        $this->userId = Auth::id();
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
        $this->locale = InterfaceLocale::isAvailable(Auth::user()->locale) ? Auth::user()->locale : 'default';

        $oauthIdentity = Auth::user()->oauthIdentities()->latest('id')->first();
        $this->uses_sso = $oauthIdentity !== null;
        $this->sso_provider_label = $oauthIdentity ? $this->providerLabel($oauthIdentity->provider) : null;

        // Check if there's a pending email change
        if (! $this->uses_sso && Auth::user()->hasEmailChangeRequest()) {
            $this->new_email = Auth::user()->pending_email;
            $this->show_verification = true;
        }
    }

    public function submit()
    {
        try {
            $this->validate([
                'name' => 'required',
            ]);
            Auth::user()->update([
                'name' => $this->name,
            ]);
            auditLog('ui.user.profile_updated', $this->auditContext(['changed_fields' => ['name']]));

            $this->dispatch('success', __('Profile updated.'));
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    public function updateLocale()
    {
        $this->validate([
            'locale' => ['required', 'in:default,'.implode(',', array_keys(InterfaceLocale::available()))],
        ]);

        Auth::user()->update(['locale' => $this->locale === 'default' ? null : $this->locale]);
        auditLog('ui.user.locale_updated', $this->auditContext(['locale' => $this->locale]));

        // Reload so the navigation and every component render in the new language.
        return $this->redirect(route('profile'));
    }

    public function requestEmailChange()
    {
        try {
            if ($this->rejectSsoEmailChange()) {
                return;
            }

            // For self-hosted, check if email is enabled
            if (! isCloud() && ! is_transactional_emails_enabled()) {
                $this->dispatch('error', __('Email functionality is not configured. Please contact your administrator.'));

                return;
            }

            $this->validate([
                'new_email' => ['required', 'email', 'unique:users,email'],
                'email_change_password' => ['required', 'string'],
            ]);

            if (! $this->emailChangePasswordIsValid()) {
                return;
            }

            $this->new_email = strtolower($this->new_email);

            // Skip rate limiting in development mode
            if (! isDev()) {
                // Rate limit by current user's email (1 request per 2 minutes)
                $userEmailKey = 'email-change:user:'.Auth::id();
                if (! RateLimiter::attempt($userEmailKey, 1, function () {}, 120)) {
                    $seconds = RateLimiter::availableIn($userEmailKey);
                    $this->dispatch('error', __('Too many requests. Please wait :seconds seconds before trying again.', ['seconds' => $seconds]));

                    return;
                }

                // Rate limit by new email address (3 requests per hour per email)
                $newEmailKey = 'email-change:email:'.md5($this->new_email);
                if (! RateLimiter::attempt($newEmailKey, 3, function () {}, 3600)) {
                    $this->dispatch('error', __('This email address has received too many verification requests. Please try again later.'));

                    return;
                }

                // Additional rate limit by IP address (5 requests per hour)
                $ipKey = 'email-change:ip:'.client_ip(request());
                if (! RateLimiter::attempt($ipKey, 5, function () {}, 3600)) {
                    $this->dispatch('error', __('Too many requests from your IP address. Please try again later.'));

                    return;
                }
            }

            Auth::user()->requestEmailChange($this->new_email);
            auditLog('ui.user.email_change_requested', $this->auditContext());
            $this->email_change_password = '';

            $this->show_email_change = false;
            $this->show_verification = true;

            $this->dispatch('success', __('Verification code sent to :email', ['email' => $this->new_email]));
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    public function verifyEmailChange()
    {
        try {
            if ($this->rejectSsoEmailChange()) {
                return;
            }

            $this->validate([
                'email_verification_code' => ['required', 'string', 'size:6'],
            ]);

            // Skip rate limiting in development mode
            if (! isDev()) {
                // Rate limit verification attempts (5 attempts per 10 minutes)
                $verifyKey = 'email-verify:user:'.Auth::id();
                if (! RateLimiter::attempt($verifyKey, 5, function () {}, 600)) {
                    $seconds = RateLimiter::availableIn($verifyKey);
                    $minutes = ceil($seconds / 60);
                    $this->dispatch('error', __('Too many verification attempts. Please wait :minutes minutes before trying again.', ['minutes' => $minutes]));

                    // If too many failed attempts, clear the email change request for security
                    if (RateLimiter::attempts($verifyKey) >= 10) {
                        Auth::user()->clearEmailChangeRequest();
                        $this->new_email = '';
                        $this->email_verification_code = '';
                        $this->show_verification = false;
                        $this->dispatch('error', __('Email change request cancelled due to too many failed attempts. Please start over.'));
                    }

                    return;
                }
            }

            if (! Auth::user()->isEmailChangeCodeValid($this->email_verification_code)) {
                $this->dispatch('error', __('Invalid or expired verification code.'));

                return;
            }

            $previousEmail = Auth::user()->email;
            if (Auth::user()->confirmEmailChange($this->email_verification_code)) {
                // Tell the previous address, so an unexpected change can be reported.
                Auth::user()->notify(new EmailAddressChanged($previousEmail, now()));

                // Clear rate limiters on successful verification (only in production)
                if (! isDev()) {
                    $verifyKey = 'email-verify:user:'.Auth::id();
                    RateLimiter::clear($verifyKey);
                }

                $this->email = Auth::user()->email;
                $this->new_email = '';
                $this->email_verification_code = '';
                $this->show_verification = false;

                $this->dispatch('success', __('Email address updated successfully.'));
                $this->dispatch('close-email-change-modal');
                auditLog('ui.user.email_changed', $this->auditContext());
            } else {
                $this->dispatch('error', __('Failed to update email address.'));
            }
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    public function resendVerificationCode()
    {
        try {
            if ($this->rejectSsoEmailChange()) {
                return;
            }

            // Check if there's a pending request
            if (! Auth::user()->hasEmailChangeRequest()) {
                $this->dispatch('error', __('No pending email change request.'));

                return;
            }

            // Check if enough time has passed (at least half of the expiry time)
            $expiryMinutes = config('constants.email_change.verification_code_expiry_minutes', 10);
            $halfExpiryMinutes = $expiryMinutes / 2;
            $codeExpiry = Auth::user()->email_change_code_expires_at;
            $timeSinceCreated = $codeExpiry->subMinutes($expiryMinutes)->diffInMinutes(now());

            if ($timeSinceCreated < $halfExpiryMinutes) {
                $minutesToWait = ceil($halfExpiryMinutes - $timeSinceCreated);
                $this->dispatch('error', __('Please wait :minutes more minutes before requesting a new code.', ['minutes' => $minutesToWait]));

                return;
            }

            $pendingEmail = Auth::user()->pending_email;

            // Skip rate limiting in development mode
            if (! isDev()) {
                // Rate limit by email address
                $newEmailKey = 'email-change:email:'.md5(strtolower($pendingEmail));
                if (! RateLimiter::attempt($newEmailKey, 3, function () {}, 3600)) {
                    $this->dispatch('error', __('This email address has received too many verification requests. Please try again later.'));

                    return;
                }
            }

            // Generate and send new code
            Auth::user()->requestEmailChange($pendingEmail);

            $this->dispatch('success', __('New verification code sent to :email', ['email' => $pendingEmail]));
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    public function cancelEmailChange()
    {
        Auth::user()->clearEmailChangeRequest();
        $this->new_email = '';
        $this->email_change_password = '';
        $this->email_verification_code = '';
        $this->show_email_change = false;
        $this->show_verification = false;

        $this->dispatch('success', __('Email change request cancelled.'));
    }

    public function showEmailChangeForm()
    {
        if ($this->rejectSsoEmailChange()) {
            return;
        }

        $this->show_email_change = true;
        $this->new_email = '';
        $this->email_change_password = '';
    }

    /**
     * Verify the current password for an email change. Wrong guesses are limited
     * per user so a hijacked session cannot brute-force the password here.
     */
    private function emailChangePasswordIsValid(): bool
    {
        $key = 'email-change:password:'.Auth::id();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $this->dispatch('error', __('Too many incorrect passwords. Please wait :minutes minutes before trying again.', [
                'minutes' => (int) ceil(RateLimiter::availableIn($key) / 60),
            ]));

            return false;
        }

        if (! Hash::check($this->email_change_password, Auth::user()->password)) {
            RateLimiter::hit($key, 600);
            $this->email_change_password = '';
            $this->addError('email_change_password', __('Current password is incorrect.'));
            auditLog('ui.user.email_change_password_failed', $this->auditContext(['result' => 'failure']), 'warning');

            return false;
        }

        RateLimiter::clear($key);

        return true;
    }

    private function rejectSsoEmailChange(): bool
    {
        if (! Auth::user()->hasSsoIdentity()) {
            return false;
        }

        $this->uses_sso = true;
        $this->show_email_change = false;
        $this->show_verification = false;
        $this->dispatch('error', __('Email addresses managed by SSO cannot be changed in Coolify.'));

        return true;
    }

    public function resetPassword()
    {
        try {
            $this->validate([
                'current_password' => ['required'],
                'new_password' => ['required', Password::defaults(), 'confirmed'],
            ]);
            if (! checkCurrentUserPassword($this->current_password)) {
                $this->dispatch('error', currentUserPasswordThrottleMessage() ?? __('Current password is incorrect.'));

                return;
            }
            // Checked only after the current password, so the reuse message cannot
            // be used to test guesses of the current password.
            $this->validate([
                'new_password' => [new NotRecentlyUsedPassword(Auth::user())],
            ]);
            if ($this->new_password !== $this->new_password_confirmation) {
                $this->dispatch('error', __('The two new passwords does not match.'));

                return;
            }
            // Changing the password invalidates the session, which clears the current team.
            $auditContext = $this->auditContext();
            auth()->user()->forceFill([
                'password' => Hash::make($this->new_password),
                'local_password_set_at' => now(),
            ])->save();
            auditLog('ui.user.password_changed', $auditContext);
            $this->dispatch('success', __('Password updated.'));
            $this->current_password = '';
            $this->new_password = '';
            $this->new_password_confirmation = '';
            $this->dispatch('reloadWindow');
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    private function providerLabel(string $provider): string
    {
        return match ($provider) {
            'oidc' => 'OIDC',
            default => str($provider)->headline()->toString(),
        };
    }

    /**
     * Withdraw: permanently delete the signed-in account. The root user cannot withdraw.
     */
    public function deleteAccount($password = '')
    {
        $user = Auth::user();
        if ($user->id === 0) {
            $this->dispatch('error', __('The root account cannot be deleted.'));

            return;
        }

        if (! verifyPasswordConfirmation($password, $this)) {
            return __('The provided password is incorrect.');
        }

        try {
            DeleteUserAccount::execute($user, 'self');
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }

        // logout() would cycle the remember token and save the deleted user back into the database
        Auth::guard('web')->logoutCurrentDevice();
        session()->invalidate();
        session()->regenerateToken();

        return redirect()->route('login');
    }

    /** Profile > Configure 2FA: creates the secret that the setup shows. */
    public function enableTwoFactor(mixed $password = ''): mixed
    {
        return $this->changeTwoFactor($password, EnableTwoFactorAuthentication::class, 'two-factor-authentication-enabled');
    }

    public function disableTwoFactor(mixed $password = ''): mixed
    {
        return $this->changeTwoFactor($password, DisableTwoFactorAuthentication::class, 'two-factor-authentication-disabled');
    }

    public function regenerateRecoveryCodes(mixed $password = ''): mixed
    {
        return $this->changeTwoFactor($password, GenerateNewRecoveryCodes::class, 'recovery-codes-generated');
    }

    /**
     * Runs a Fortify 2FA action for the signed-in user after the password check of the password.confirm
     * middleware of the Fortify 2FA routes: the instance setting that turns off two-step confirmation does not
     * skip it. A checked password counts as a password confirmation for the session, as on the confirm page,
     * so that Validate 2FA does not ask again. Redirects with the status of the Fortify route.
     *
     * @param  class-string  $action
     */
    private function changeTwoFactor(mixed $password, string $action, string $status): mixed
    {
        try {
            // SADP-Docker: a 2FA change always needs a password confirmation, as on the Fortify 2FA routes
            // (RequirePassword). A user who confirms with SSO types no password in the dialog, so they confirm on
            // the password confirmation page, where an SSO user without a password of their own sets one first.
            // The password confirmation page sets auth.password_confirmed_at, not the re-authentication of this
            // branch (sensitive_confirmed_at), so read its timestamp here. The dialog still asks for the TOTP code.
            $passwordConfirmedAt = session('auth.password_confirmed_at');
            $passwordConfirmed = is_numeric($passwordConfirmedAt)
                && (time() - (int) $passwordConfirmedAt) < (int) config('auth.password_timeout', 10800);
            if (! Auth::user()->requiresPasswordConfirmation() && ! $passwordConfirmed) {
                session()->put('url.intended', route('profile'));
                $this->redirect(route('password.confirm'));

                return true;
            }

            $checksPassword = ! shouldSkipPasswordConfirmation(honorTwoStepSetting: false);
            if (! verifyPasswordConfirmation($password, $this, honorTwoStepSetting: false)) {
                return __('The provided password is incorrect.');
            }
            if ($checksPassword) {
                session()->passwordConfirmed();
            }

            app($action)(Auth::user());
            session()->flash('status', $status);
            $this->redirect(route('profile'));

            return true;
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    private function auditContext(array $context = []): array
    {
        $user = Auth::user();

        return array_merge([
            'team_id' => $user->currentTeam()?->id,
            'resource' => 'user',
            'user_name' => $user->name,
        ], $context);
    }

    public function render()
    {
        return view('livewire.profile.index');
    }
}
