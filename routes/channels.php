<?php

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
 * Every channel is namespaced by tenant. Payloads carry identifiers only;
 * clients refetch through the panel, which applies visibility rules again.
 */

// Conversation list updates for everyone in the company.
Broadcast::channel('tenant.{tenantId}', function (User $user, int $tenantId) {
    return (int) $user->tenant_id === $tenantId;
}, ['guards' => ['web']]);

// Messages of one conversation: same tenant and allowed to view it.
Broadcast::channel('tenant.{tenantId}.conversation.{conversationId}', function (User $user, int $tenantId, int $conversationId) {
    if ((int) $user->tenant_id !== $tenantId) {
        return false;
    }

    // The tenant scope already limits this lookup to the user's company.
    $conversation = Conversation::query()->find($conversationId);

    return $conversation !== null && $user->can('view', $conversation);
}, ['guards' => ['web']]);

// Filament's per-user notification channel: only the user themself.
Broadcast::channel('App.Models.User.{id}', function (User $user, int $id) {
    return (int) $user->id === $id;
}, ['guards' => ['web']]);
