<?php

namespace App\Actions\Fortify;

use App\Actions\User\HandOverAccountToEmailOwner;
use App\Models\User;
use App\Rules\NotRecentlyUsedPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => ['required', Password::defaults(), 'confirmed', new NotRecentlyUsedPassword($user)],
        ])->validate();

        // The reset link went to the mailbox, so its owner now holds the password.
        $takesOverInvitationAccount = $user->created_by_invitation;
        $user->forceFill([
            'password' => Hash::make($input['password']),
            'local_password_set_at' => now(),
            'force_password_reset' => false,
        ])->forceFill(['created_by_invitation' => false])->save();
        // Proving control of the mailbox lifts a failed-login lock.
        $user->unlockAccount();
        if ($takesOverInvitationAccount) {
            HandOverAccountToEmailOwner::run($user, 'invitation_account_password_reset');
        } else {
            $user->deleteAllSessions();
        }
    }
}
