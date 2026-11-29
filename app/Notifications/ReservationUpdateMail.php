<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ReservationUpdateMail extends Notification
{
    /**
     * @param  array<string, mixed>  $notice
     */
    public function __construct(public array $notice) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return filter_var($notifiable->email ?? null, FILTER_VALIDATE_EMAIL) ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject((string) $this->notice['subject'])
            ->view('emails.reservation-status', [
                'user' => $notifiable,
                'notice' => $this->notice,
            ]);
    }
}
