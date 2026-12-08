<?php

namespace App\Notifications;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Invitation sent to a newly created user so they define their own password.
 */
class SetPasswordNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly string $token) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $url = Filament::getPanel('app')->getResetPasswordUrl($this->token, $notifiable);

        return (new MailMessage)
            ->subject('Seu acesso ao ChatWapp')
            ->greeting("Olá, {$notifiable->name}!")
            ->line("Você foi cadastrado no ChatWapp pela empresa {$notifiable->tenant->name}.")
            ->line('Clique no botão abaixo para definir sua senha.')
            ->action('Definir senha', $url)
            ->line('O link expira em 3 dias. Se você não esperava este convite, ignore este e-mail.');
    }
}
