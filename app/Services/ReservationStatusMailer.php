<?php

namespace App\Services;

use App\Enums\CanteenReservationStatus;
use App\Enums\MealType;
use App\Enums\ReservationStatus;
use App\Enums\ReservationType;
use App\Models\CanteenReservation;
use App\Models\Reservation;
use App\Models\User;
use App\Notifications\ReservationUpdateMail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReservationStatusMailer
{
    /** @var array<int, string> */
    private static array $notes = [];

    public static function rememberNote(object $model, ?string $note): void
    {
        $note = trim((string) $note);
        if ($note !== '') {
            self::$notes[spl_object_id($model)] = $note;
        }
    }

    public function reservation(Reservation $reservation, bool $reminder = false): bool
    {
        return $this->deliver($reservation, $reminder);
    }

    public function canteen(CanteenReservation $reservation, bool $reminder = false): bool
    {
        return $this->deliver($reservation, $reminder);
    }

    private function deliver(Model $reservation, bool $reminder): bool
    {
        try {
            $recipients = $this->recipients($reservation);
            if ($recipients === []) {
                return true;
            }

            $notice = $reservation instanceof CanteenReservation
                ? $this->canteenNotice($reservation, $reminder)
                : $this->resourceNotice($reservation, $reminder);

            foreach ($recipients as $recipient) {
                $recipient->notify(new ReservationUpdateMail($notice));
            }

            return true;
        } catch (Throwable $exception) {
            Log::error('Reservation status email failed.', [
                'reservation' => $reservation->getKey(),
                'type' => $reservation::class,
                'message' => $exception->getMessage(),
            ]);

            return false;
        } finally {
            unset(self::$notes[spl_object_id($reservation)]);
        }
    }

    /**
     * @return list<User>
     */
    private function recipients(Model $reservation): array
    {
        if ($reservation instanceof CanteenReservation) {
            $reservation->loadMissing('requestedBy');
            $people = [$reservation->requestedBy];
        } else {
            $reservation->loadMissing(['requester', 'createdBy']);
            $people = [$reservation->createdBy, $reservation->requester];
        }

        $seen = [];
        $recipients = [];
        foreach ($people as $person) {
            if (! $person instanceof User || isset($seen[$person->id])) {
                continue;
            }
            if (! filter_var($person->email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $seen[$person->id] = true;
            $recipients[] = $person;
        }

        return $recipients;
    }

    /**
     * @return array<string, mixed>
     */
    private function resourceNotice(Reservation $reservation, bool $reminder): array
    {
        $reservation->loadMissing(['items', 'location', 'hostelStay']);
        $status = $reservation->statusEnum();
        $isHostel = $reservation->type === ReservationType::HOSTEL->value;
        $kind = $isHostel ? 'Hostel' : 'Resource';
        $resources = $isHostel
            ? $reservation->bedAllocationLabel()
            : $reservation->items->pluck('resource_name_snapshot')->filter()->unique()->implode(', ');

        $schedule = $isHostel
            ? [
                'Check-in' => $this->stayStamp($reservation->hostelStay?->check_in_at),
                'Check-out' => $this->stayStamp($reservation->hostelStay?->check_out_at),
            ]
            : [
                'Date' => $reservation->reservation_date?->timezone($this->timezone())->format('d M Y'),
                'Time' => $this->clock($reservation->start_time).' – '.$this->clock($reservation->end_time),
            ];

        $details = array_filter([
            'Reference' => $reservation->reference,
            ...$schedule,
            $isHostel ? 'Stay' : 'Resource' => $resources !== '' ? $resources : null,
            'Location' => $reservation->location?->name,
            'Purpose' => $reservation->purpose ?: $reservation->title,
        ]);

        return $this->notice(
            $kind,
            (string) $reservation->reference,
            $status->label(),
            $reminder,
            $details,
            $this->noteFor($reservation),
            $reservation->destinationUrl(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function canteenNotice(CanteenReservation $reservation, bool $reminder): array
    {
        $reservation->loadMissing('location');
        $status = $reservation->statusEnum();
        $meal = MealType::tryFrom((string) $reservation->meal_type)?->label();
        $when = $reservation->reservation_date?->timezone($this->timezone())->format('d M Y');

        $details = array_filter([
            'Reference' => $reservation->reservation_ref,
            'Order' => $reservation->reservation_name,
            'Date' => $when,
            'Time' => $this->clock($reservation->reservation_time),
            'Meal' => $meal,
            'Orders' => $reservation->number_of_orders ? (string) $reservation->number_of_orders : null,
            'Location' => $reservation->location?->name,
        ]);

        return $this->notice(
            'Canteen',
            (string) $reservation->reservation_ref,
            $status->label(),
            $reminder,
            $details,
            $this->noteFor($reservation),
            route('canteen.show', $reservation),
        );
    }

    /**
     * @param  array<string, string>  $details
     * @return array<string, mixed>
     */
    private function notice(string $kind, string $reference, string $statusLabel, bool $reminder, array $details, ?string $note, string $url): array
    {
        $headline = $reminder
            ? 'Your '.$kind.' reservation is tomorrow.'
            : match (strtolower($statusLabel)) {
                'pending approval', 'pending' => 'Your '.$kind.' reservation was submitted and is waiting for approval.',
                'approved' => 'Your '.$kind.' reservation was approved.',
                'rejected' => 'Your '.$kind.' reservation was rejected.',
                'cancelled' => 'Your '.$kind.' reservation was cancelled.',
                'expired' => 'Your '.$kind.' reservation expired because it was still pending after its date.',
                'completed' => 'Your '.$kind.' reservation is completed.',
                'changes requested' => 'Changes were requested on your '.$kind.' reservation.',
                default => 'Your '.$kind.' reservation is now '.$statusLabel.'.',
            };

        $subject = $reminder
            ? 'Reminder: '.$reference.' is tomorrow'
            : $kind.' reservation '.$reference.' — '.$statusLabel;

        return [
            'subject' => $subject,
            'kind' => $kind,
            'reference' => $reference,
            'statusLabel' => $statusLabel,
            'headline' => $headline,
            'reminder' => $reminder,
            'details' => $details,
            'note' => $note,
            'url' => $url,
        ];
    }

    private function noteFor(Model $reservation): ?string
    {
        $remembered = self::$notes[spl_object_id($reservation)] ?? null;
        if (filled($remembered)) {
            return $remembered;
        }

        if ($reservation instanceof Reservation && filled($reservation->cancellation_reason)) {
            return $reservation->cancellation_reason;
        }

        if ($reservation instanceof CanteenReservation && filled($reservation->approval_comments)) {
            return $reservation->approval_comments;
        }

        $status = (string) $reservation->getAttribute('status');
        $withReason = [
            ReservationStatus::REJECTED->value,
            ReservationStatus::CHANGES_REQUESTED->value,
            ReservationStatus::EXPIRED->value,
            ReservationStatus::CANCELLED->value,
            CanteenReservationStatus::REJECTED->value,
            CanteenReservationStatus::EXPIRED->value,
            CanteenReservationStatus::CANCELLED->value,
        ];
        if (! in_array($status, $withReason, true) || ! $reservation instanceof Reservation) {
            return null;
        }

        $reason = $reservation->statusHistory()->latest('id')->value('reason');
        if (! filled($reason) || in_array($reason, ['created', 'submitted', 'updated'], true)) {
            return null;
        }

        return $reason;
    }

    private function stayStamp(mixed $value): ?string
    {
        if (! $value instanceof \DateTimeInterface) {
            return null;
        }

        return Carbon::parse($value)->timezone($this->timezone())->format('d M Y H:i');
    }

    private function clock(mixed $value): string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return '—';
        }

        return strlen($text) >= 5 ? substr($text, 0, 5) : $text;
    }

    private function timezone(): string
    {
        return (string) config('reservations.display_timezone', 'Asia/Colombo');
    }
}
