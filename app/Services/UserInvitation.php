<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\SetPasswordNotification;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\Password;

class UserInvitation
{
    public function send(User $user): void
    {
        /** @var PasswordBroker $broker */
        $broker = Password::broker('users');

        $user->notify(new SetPasswordNotification($broker->createToken($user)));
    }
}
