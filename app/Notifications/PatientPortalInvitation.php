<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class PatientPortalInvitation extends Notification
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
            ->subject('Complete your patient portal enrollment')
            ->line('A clinic invited you to securely access a patient portal account.')
            ->action('Complete enrollment', $this->url)
            ->line('This invitation expires soon and can only be used once. If you were not expecting it, contact the clinic.');
    }
}
