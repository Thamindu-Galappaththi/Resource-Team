<?php

namespace App\Notifications;

use App\Models\Reservation;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class NewReservationPending extends Notification
{
    use Queueable;

    public function __construct(public Reservation $reservation)
    {
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        return [
            'reservation_id' => $this->reservation->id,
            'reference' => $this->reservation->reference,
            'reservation_type' => $this->reservation->type,
            'special_approval' => (bool) $this->reservation->special_approval,
            'icon' => 'ti-calendar-time',
            'title' => 'Approval needed',
            'url' => $this->reservation->destinationUrl(forApprover: true),
            'message' => 'A new reservation requires approval: '.$this->reservation->reference,
        ];
    }
}
