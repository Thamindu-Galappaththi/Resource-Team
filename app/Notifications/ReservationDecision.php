<?php

namespace App\Notifications;

use App\Enums\ReservationStatus;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class ReservationDecision extends Notification
{
    use Queueable;

    public function __construct(public Reservation $reservation, public User $approver, public string $comment) {}

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        $status = $this->reservation->statusEnum();

        return [
            'reservation_id' => $this->reservation->id,
            'reference' => $this->reservation->reference,
            'status' => $this->reservation->status,
            'reservation_type' => $this->reservation->type,
            'approver' => $this->approver->name,
            'comment' => $this->comment,
            'icon' => match ($status) {
                ReservationStatus::REJECTED, ReservationStatus::CANCELLED => 'ti-calendar-off',
                ReservationStatus::CHANGES_REQUESTED => 'ti-edit',
                default => 'ti-circle-check',
            },
            'title' => match ($status) {
                ReservationStatus::CHANGES_REQUESTED => 'Changes requested',
                default => 'Reservation '.$status->label(),
            },
            'url' => $this->reservation->destinationUrl(),
            'message' => match ($status) {
                ReservationStatus::CHANGES_REQUESTED => 'Reservation '.$this->reservation->reference.' needs updates. '.$this->comment,
                default => 'Reservation '.$this->reservation->reference.' is '.$status->label().'.',
            },
        ];
    }
}
