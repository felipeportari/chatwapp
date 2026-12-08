<?php

namespace App\Livewire\Inbox\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

trait InteractsWithInbox
{
    protected function user(): User
    {
        $user = Auth::guard('web')->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    protected function timezone(): string
    {
        return $this->user()->tenant->timezone ?: config('app.timezone');
    }
}
