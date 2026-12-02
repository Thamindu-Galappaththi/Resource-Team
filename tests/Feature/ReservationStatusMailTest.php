<?php

namespace Tests\Feature;

use App\Enums\CanteenReservationStatus;
use App\Enums\ReservationStatus;
use App\Enums\ReservationType;
use App\Models\CanteenReservation;
use App\Models\HostelStayDetail;
use App\Models\Reservation;
use App\Models\User;
use App\Notifications\ReservationUpdateMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ReservationStatusMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_emails_go_to_the_creator_and_the_requester(): void
    {
        Notification::fake();
        $creator = User::factory()->create(['email' => 'creator@nebula.local']);
        $requester = User::factory()->create(['email' => 'requester@nebula.local']);

        $reservation = Reservation::factory()->create([
            'created_by_user_id' => $creator->id,
            'requester_id' => $requester->id,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
        ]);

        app(\App\Services\ReservationStatusMailer::class)->reservation($reservation);

        Notification::assertSentTo($creator, ReservationUpdateMail::class, function (ReservationUpdateMail $mail) {
            return $mail->notice['statusLabel'] === 'Pending approval'
                && str_contains($mail->notice['subject'], 'Pending approval');
        });
        Notification::assertSentTo($requester, ReservationUpdateMail::class);
    }

    public function test_a_status_change_emails_the_creator(): void
    {
        Notification::fake();
        $creator = User::factory()->create(['email' => 'owner@nebula.local']);
        $reservation = Reservation::factory()->create([
            'created_by_user_id' => $creator->id,
            'requester_id' => $creator->id,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
        ]);

        $reservation->update([
            'status' => ReservationStatus::REJECTED->value,
        ]);

        Notification::assertSentTo($creator, ReservationUpdateMail::class, function (ReservationUpdateMail $mail) {
            return $mail->notice['statusLabel'] === 'Rejected';
        });
    }

    public function test_canteen_submission_and_expiry_email_the_requester(): void
    {
        Notification::fake();
        $owner = User::factory()->create(['email' => 'canteen.owner@nebula.local']);
        $reservation = CanteenReservation::factory()->create([
            'requested_by_user_id' => $owner->id,
            'status' => CanteenReservationStatus::PENDING->value,
            'reservation_date' => now()->subDay()->toDateString(),
        ]);

        app(\App\Services\ReservationStatusMailer::class)->canteen($reservation);
        Notification::assertSentTo($owner, ReservationUpdateMail::class);

        Notification::fake();
        CanteenReservation::expirePastPending();

        Notification::assertSentTo($owner, ReservationUpdateMail::class, function (ReservationUpdateMail $mail) {
            return $mail->notice['statusLabel'] === 'Expired';
        });
    }

    public function test_reminder_is_sent_once_for_tomorrow_and_skipped_when_cancelled(): void
    {
        Notification::fake();
        $owner = User::factory()->create(['email' => 'tomorrow@nebula.local']);
        $tomorrow = now(config('reservations.display_timezone', 'Asia/Colombo'))->addDay()->toDateString();

        Reservation::factory()->create([
            'requester_id' => $owner->id,
            'created_by_user_id' => $owner->id,
            'status' => ReservationStatus::APPROVED->value,
            'reservation_date' => $tomorrow,
        ]);
        Reservation::factory()->create([
            'requester_id' => $owner->id,
            'status' => ReservationStatus::CANCELLED->value,
            'reservation_date' => $tomorrow,
        ]);

        $this->artisan('reservations:send-reminders')->assertSuccessful();
        $this->artisan('reservations:send-reminders')->assertSuccessful();

        Notification::assertSentToTimes($owner, ReservationUpdateMail::class, 1);
        Notification::assertSentTo($owner, ReservationUpdateMail::class, function (ReservationUpdateMail $mail) {
            return $mail->notice['reminder'] === true;
        });
    }

    public function test_hostel_status_email_includes_check_in_and_check_out(): void
    {
        Notification::fake();
        $owner = User::factory()->create(['email' => 'hostel.guest@nebula.local']);
        $tz = (string) config('reservations.display_timezone', 'Asia/Colombo');
        $reservation = Reservation::factory()->create([
            'type' => ReservationType::HOSTEL->value,
            'requester_id' => $owner->id,
            'created_by_user_id' => $owner->id,
            'status' => ReservationStatus::APPROVED->value,
            'start_time' => '04:05:00',
            'end_time' => '06:00:00',
        ]);
        HostelStayDetail::factory()->create([
            'reservation_id' => $reservation->id,
            'check_in_at' => Carbon::parse('2026-12-02 14:00:00', $tz)->utc(),
            'check_out_at' => Carbon::parse('2026-12-04 10:30:00', $tz)->utc(),
        ]);

        app(\App\Services\ReservationStatusMailer::class)->reservation($reservation->fresh(['hostelStay']));

        Notification::assertSentTo($owner, ReservationUpdateMail::class, function (ReservationUpdateMail $mail) {
            $details = $mail->notice['details'];

            return ($details['Check-in'] ?? null) === '02 Dec 2026 14:00'
                && ($details['Check-out'] ?? null) === '04 Dec 2026 10:30'
                && ! array_key_exists('Date', $details)
                && ! array_key_exists('Time', $details);
        });
    }

    public function test_users_without_an_email_are_skipped(): void
    {
        Notification::fake();
        $owner = User::factory()->create(['email' => 'not-an-email']);
        $reservation = Reservation::factory()->create([
            'requester_id' => $owner->id,
            'created_by_user_id' => $owner->id,
        ]);

        app(\App\Services\ReservationStatusMailer::class)->reservation($reservation);

        Notification::assertNothingSent();
    }
}
