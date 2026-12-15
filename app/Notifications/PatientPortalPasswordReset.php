<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class PatientPortalPasswordReset extends Notification
{
    use Queueable;

    public function __construct(private readonly string $url) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Reset your patient portal password')
            ->line('A password reset was requested for your patient portal account.')
            ->action('Reset password', $this->url)
            ->line('If you did not request this, you can ignore this message.');
    }
}
