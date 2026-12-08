<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The e-mail with the "choose a new password" link (translated into the user's language). */
class ResetPasswordLink extends Notification
{
    public function __construct(private string $token)
    {
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $url = url(route('password.reset', ['token' => $this->token, 'email' => $notifiable->getEmailForPasswordReset()], false));
        $minutes = (int) config('auth.passwords.' . config('auth.defaults.passwords') . '.expire', 60);

        return (new MailMessage)
            ->subject(__('Reset your password'))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name]))
            ->line(__('We received a request to reset the password of your account.'))
            ->action(__('Reset password'), $url)
            ->line(__('This link expires in :count minutes. If you did not ask for it, ignore this email: your password stays the same.', ['count' => $minutes]))
            ->salutation(__('Thanks, :app', ['app' => config('app.name')]));
    }
}
