<?php

namespace Tests\Feature;

use App\Enums\CanteenReservationStatus;
use App\Enums\ReservationStatus;
use App\Models\CanteenReservation;
use App\Models\Reservation;
use App\Models\User;
use App\Notifications\ReservationUpdateMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
