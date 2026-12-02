<?php

namespace App\Console\Commands;

use App\Enums\CanteenReservationStatus;
use App\Enums\ReservationStatus;
use App\Models\CanteenReservation;
use App\Models\Reservation;
use App\Services\ReservationStatusMailer;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class SendReservationReminders extends Command
{
    protected $signature = 'reservations:send-reminders';

    protected $description = 'Email creators the day before a resource, hostel, or canteen reservation.';

    public function handle(ReservationStatusMailer $mailer): int
    {
        $tomorrow = Carbon::now(config('reservations.display_timezone', 'Asia/Colombo'))->addDay()->toDateString();
        $sent = 0;

        Reservation::query()
            ->whereDate('reservation_date', $tomorrow)
            ->whereIn('status', [
                ReservationStatus::PENDING_APPROVAL->value,
                ReservationStatus::APPROVED->value,
                ReservationStatus::CHANGES_REQUESTED->value,
                ReservationStatus::CONFIRMED->value,
            ])
            ->where(function ($query) use ($tomorrow) {
                $query->whereNull('reminder_for_date')->orWhereDate('reminder_for_date', '!=', $tomorrow);
            })
            ->orderBy('id')
            ->chunkById(100, function ($reservations) use ($mailer, $tomorrow, &$sent) {
                foreach ($reservations as $reservation) {
                    if ($mailer->reservation($reservation, true)) {
                        $reservation->update(['reminder_for_date' => $tomorrow]);
                        $sent++;
                    }
                }
            });

        CanteenReservation::query()
            ->whereDate('reservation_date', $tomorrow)
            ->whereIn('status', [
                CanteenReservationStatus::PENDING->value,
                CanteenReservationStatus::APPROVED->value,
                CanteenReservationStatus::CONFIRMED->value,
            ])
            ->where(function ($query) use ($tomorrow) {
                $query->whereNull('reminder_for_date')->orWhereDate('reminder_for_date', '!=', $tomorrow);
            })
            ->orderBy('id')
            ->chunkById(100, function ($reservations) use ($mailer, $tomorrow, &$sent) {
                foreach ($reservations as $reservation) {
                    if ($mailer->canteen($reservation, true)) {
                        $reservation->update(['reminder_for_date' => $tomorrow]);
                        $sent++;
                    }
                }
            });

        $this->info('Sent '.$sent.' reservation reminder(s).');

        return self::SUCCESS;
    }
}
