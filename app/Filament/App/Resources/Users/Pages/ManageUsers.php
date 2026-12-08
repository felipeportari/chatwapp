<?php

namespace App\Filament\App\Resources\Users\Pages;

use App\Filament\App\Resources\Users\UserResource;
use App\Models\User;
use App\Services\TenantLimits;
use App\Services\UserInvitation;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class ManageUsers extends ManageRecords
{
    protected static string $resource = UserResource::class;

    public function getSubheading(): ?string
    {
        $tenant = Auth::user()->tenant;

        return sprintf('%d de %d usuários do plano em uso.', app(TenantLimits::class)->userCount($tenant), $tenant->max_users);
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Novo usuário')
                ->using(function (array $data): User {
                    $tenant = Auth::user()->tenant;

                    // Lock per tenant so two admins cannot exceed max_users concurrently.
                    return Cache::lock("tenant:{$tenant->id}:lock:users", 10)->block(5, function () use ($data, $tenant) {
                        abort_unless(app(TenantLimits::class)->canAddUser($tenant), 403, 'Limite de usuários atingido.');

                        $user = User::create([...$data, 'email' => Str::lower($data['email']), 'password' => Str::password(40)]);

                        app(UserInvitation::class)->send($user);

                        return $user;
                    });
                })
                ->successNotification(Notification::make()->success()->title('Usuário criado')->body('Enviamos um e-mail para definir a senha.')),
        ];
    }
}
