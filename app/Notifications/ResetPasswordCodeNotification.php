<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ResetPasswordCodeNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly int $expireMinutes = 60,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $email = method_exists($notifiable, 'getEmailForPasswordReset')
            ? $notifiable->getEmailForPasswordReset()
            : ($notifiable->email ?? '');

        $webResetUrl = url(route('password.reset', [
            'token' => $this->code,
            'email' => $email,
        ], false));

        return (new MailMessage)
            ->subject('Akavaako Password Reset Code')
            ->greeting('Reset your Akavaako password')
            ->line('Use the 6-digit code below in the Akavaako app to reset your password:')
            ->line('**'.$this->code.'**')
            ->action('Reset Password on Web', $webResetUrl)
            ->line("This password reset code will expire in {$this->expireMinutes} minutes.")
            ->line('If you did not request a password reset, you can safely ignore this email.');
    }
}
