<?php

namespace App\Observers;

use App\Models\CanteenReservation;
use App\Models\Reservation;
use App\Services\ReservationStatusMailer;

class ReservationStatusObserver
{
    public function __construct(private readonly ReservationStatusMailer $mailer) {}

    public function updated(Reservation|CanteenReservation $reservation): void
    {
        if (! $reservation->wasChanged('status')) {
            return;
        }

        if ($reservation instanceof CanteenReservation) {
            $this->mailer->canteen($reservation);

            return;
        }

        $this->mailer->reservation($reservation);
    }
}
