<?php

namespace Tests\Feature;

use App\Enums\ReservationStatus;
use App\Enums\ReservationType;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Resource;
use App\Models\ResourceCategory;
use App\Models\ResourceType;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApprovalPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_approvals_page_uses_static_cards_tables_and_shared_filters(): void
    {
        $admin = User::factory()->role('admin')->create();
        $requester = User::factory()->role('slt_employee')->create();
        $resource = Resource::factory()->create(['status' => 'active', 'name_model' => 'Board Room']);
        $this->pendingReservation($requester, $resource, 'Lab briefing');

        $this->actingAs($admin)->get(route('approvals.index'))
            ->assertOk()
            ->assertSee('Waiting for review', false)
            ->assertSee('Waiting on requester', false)
            ->assertSee('Approval history', false)
            ->assertSee('id="ap-filters"', false)
            ->assertSee('id="ap-clear"', false)
            ->assertSee('Pending requests', false)
            ->assertSee('Lab briefing', false)
            ->assertSee('Board Room', false)
            ->assertSee('data-ap-view', false)
            ->assertDontSee('href="#pending-heading"', false)
            ->assertDontSee('href="#history-heading"', false)
            ->assertDontSee('data-bs-target="#approval-view-', false)
            ->assertSee('ap-stats', false)
            ->assertSee('js/action-lock.js', false);
    }

    public function test_approvals_search_filters_pending_requests(): void
    {
        $admin = User::factory()->role('admin')->create();
        $requester = User::factory()->role('slt_employee')->create();
        $resource = Resource::factory()->create(['status' => 'active', 'name_model' => 'Hall A']);
        $keep = $this->pendingReservation($requester, $resource, 'Keep this request');
        $this->pendingReservation($requester, $resource, 'Hide this request');

        $this->actingAs($admin)
            ->get(route('approvals.index', ['search' => $keep->reference]))
            ->assertOk()
            ->assertSee($keep->reference, false)
            ->assertDontSee('Hide this request', false);

        $json = $this->actingAs($admin)
            ->getJson(route('approvals.feed', ['search' => $keep->reference]))
            ->assertOk()
            ->json();
        $this->assertTrue(collect($json['pending'])->contains(fn ($row) => $row['reference'] === $keep->reference));
        $this->assertFalse(collect($json['pending'])->contains(fn ($row) => $row['title'] === 'Hide this request'));

        $this->actingAs($admin)
            ->getJson(route('approvals.index', ['search' => $keep->reference]))
            ->assertOk()
            ->assertHeader('content-type', 'text/html; charset=UTF-8')
            ->assertSee('Approvals', false);
    }

    public function test_pending_pagination_uses_named_page_query(): void
    {
        $admin = User::factory()->role('admin')->create();
        $requester = User::factory()->role('slt_employee')->create();
        $resource = Resource::factory()->create(['status' => 'active', 'name_model' => 'Hall A']);
        foreach (range(1, 11) as $index) {
            $this->pendingReservation($requester, $resource, 'Queued request '.$index);
        }

        $this->actingAs($admin)->get(route('approvals.index'))
            ->assertOk()
            ->assertSee('pending_page=2', false)
            ->assertSee('Queued request 1', false);

        $this->actingAs($admin)->get(route('approvals.index', ['pending_page' => 2]))
            ->assertOk()
            ->assertSee('Queued request 11', false);
    }

    public function test_archive_requires_a_reason_and_hides_the_row(): void
    {
        $admin = User::factory()->role('admin')->create();
        $requester = User::factory()->role('slt_employee')->create();
        $resource = Resource::factory()->create(['status' => 'active', 'name_model' => 'Hall A']);
        $pending = $this->pendingReservation($requester, $resource, 'Needs removal');

        $this->actingAs($admin)
            ->delete(route('approvals.archive', $pending), ['archive_reason' => 'Duplicate request'])
            ->assertRedirect();

        $this->assertNotNull($pending->fresh()->approval_archived_at);
        $this->actingAs($admin)->get(route('approvals.index'))
            ->assertOk()
            ->assertDontSee('Needs removal', false);

        $ajax = $this->pendingReservation($requester, $resource, 'Needs ajax removal');
        $this->actingAs($admin)
            ->deleteJson(route('approvals.archive', $ajax), ['archive_reason' => 'Duplicate request'])
            ->assertOk()
            ->assertJsonPath('status', 'Reservation removed from Approvals. Its reservation and history remain available in Existing Reservations.');
        $this->assertNotNull($ajax->fresh()->approval_archived_at);
    }

    public function test_special_approvals_page_matches_the_shared_layout_and_records_an_override(): void
    {
        $admin = User::factory()->role('admin')->create();
        $requester = User::factory()->role('slt_employee')->create();
        $resource = Resource::factory()->create(['status' => 'active', 'name_model' => 'Board Room']);
        $pending = $this->pendingReservation($requester, $resource, 'Executive briefing', special: true);
        $this->pendingReservation($requester, $resource, 'Ordinary lab booking');

        $this->actingAs($admin)->get(route('approvals.special'))
            ->assertOk()
            ->assertSee('Waiting for decision', false)
            ->assertSee('Decision history', false)
            ->assertSee('Executive briefing', false)
            ->assertDontSee('Ordinary lab booking', false)
            ->assertSee('ap-stats', false)
            ->assertDontSee('special-view-'.$pending->id, false);

        $this->actingAs($admin)
            ->getJson(route('approvals.special', ['search' => 'Executive']))
            ->assertOk()
            ->assertHeader('content-type', 'text/html; charset=UTF-8');

        $this->actingAs($admin)
            ->post(route('approvals.special-decision', $pending), [
                'decision' => 'approve',
                'comment' => 'Director approved the exception',
            ])
            ->assertRedirect(route('approvals.special'));

        $this->assertSame('approved', $pending->fresh()->status);
        $this->actingAs($admin)->get(route('approvals.special'))
            ->assertOk()
            ->assertSee('Director approved the exception', false);
    }

    public function test_change_requests_wait_on_the_requester_until_resubmitted(): void
    {
        $owner = User::factory()->role('resource_owner')->create();
        $requester = User::factory()->role('slt_employee')->create();
        $resource = Resource::factory()->create(['status' => 'active', 'name_model' => 'Hall A']);
        $reservation = $this->pendingReservation($requester, $resource, 'Lab briefing');

        $this->actingAs($owner)->post(route('approvals.decision', $reservation), [
            'decision' => 'request_changes',
            'comment' => 'Please use the afternoon slot',
        ])->assertRedirect(route('approvals.index'));

        $this->actingAs($owner)->getJson(route('approvals.feed'))
            ->assertOk()
            ->assertJsonPath('summary.pending', 0)
            ->assertJsonPath('summary.waiting', 1)
            ->assertJsonPath('waiting.0.change_comment', 'Please use the afternoon slot');

        $this->actingAs($requester)
            ->get(route('reservations.mine'))
            ->assertOk()
            ->assertSee('Changes requested')
            ->assertSee('View comment')
            ->assertSee('Please use the afternoon slot')
            ->assertSee('Update and resubmit');

        $this->actingAs($requester)
            ->put(route('reservations.update', $reservation), [
                'resource_id' => $resource->id,
                'resource_ids' => [$resource->id],
                'requester_id' => $requester->id,
                'location_id' => $resource->location_id,
                'category_id' => $resource->type->resource_category_id,
                'reservation_date' => now()->addDay()->toDateString(),
                'start_time' => '13:00',
                'end_time' => '17:00',
                'title' => 'Lab briefing',
                'purpose' => 'Afternoon practical',
                'attendee_count' => 12,
            ])
            ->assertRedirect(route('reservations.mine'))
            ->assertSessionHas('success', 'Request updated and sent back for approval.');

        $this->assertSame(ReservationStatus::PENDING_APPROVAL->value, $reservation->fresh()->status);

        $this->actingAs($owner)->getJson(route('approvals.feed'))
            ->assertOk()
            ->assertJsonPath('summary.pending', 1)
            ->assertJsonPath('summary.waiting', 0);
    }

    public function test_special_change_requests_wait_on_the_requester_until_resubmitted(): void
    {
        $owner = User::factory()->role('resource_owner')->create();
        $requester = User::factory()->role('slt_employee')->create();
        $resource = Resource::factory()->create(['status' => 'active', 'name_model' => 'Hall A']);
        $reservation = $this->pendingReservation($requester, $resource, 'Executive briefing', special: true);

        $this->actingAs($owner)
            ->get(route('approvals.special'))
            ->assertOk()
            ->assertSee('Request changes', false)
            ->assertSee('Waiting on requester', false);

        $this->actingAs($owner)->post(route('approvals.special-decision', $reservation), [
            'decision' => 'request_changes',
            'comment' => 'Attach the director letter and shorten the booking',
        ])->assertRedirect(route('approvals.special'));

        $this->actingAs($owner)->getJson(route('approvals.special.feed'))
            ->assertOk()
            ->assertJsonPath('summary.pending', 0)
            ->assertJsonPath('summary.waiting', 1)
            ->assertJsonPath('waiting.0.change_comment', 'Attach the director letter and shorten the booking');

        $this->actingAs($requester)
            ->put(route('reservations.update', $reservation), [
                'resource_id' => $resource->id,
                'resource_ids' => [$resource->id],
                'requester_id' => $requester->id,
                'location_id' => $resource->location_id,
                'category_id' => $resource->type->resource_category_id,
                'reservation_date' => now()->addDay()->toDateString(),
                'start_time' => '09:00',
                'end_time' => '12:00',
                'title' => 'Executive briefing',
                'purpose' => 'Shortened session',
                'attendee_count' => 8,
                'special_approval' => '1',
            ])
            ->assertRedirect(route('reservations.mine'));

        $this->assertSame(ReservationStatus::PENDING_APPROVAL->value, $reservation->fresh()->status);

        $this->actingAs($owner)->getJson(route('approvals.special.feed'))
            ->assertOk()
            ->assertJsonPath('summary.pending', 1)
            ->assertJsonPath('summary.waiting', 0);
    }

    public function test_hostel_manager_special_approvals_do_not_support_change_requests(): void
    {
        $manager = User::factory()->role('hostel_manager')->create();
        $requester = User::factory()->role('slt_employee')->create();
        $reservation = Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'type' => ReservationType::HOSTEL->value,
            'title' => 'Guest stay',
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'special_approval' => true,
        ]);

        $this->actingAs($manager)
            ->get(route('approvals.special'))
            ->assertOk()
            ->assertDontSee('Request changes', false)
            ->assertDontSee('Waiting on requester', false);

        $this->actingAs($manager)->post(route('approvals.special-decision', $reservation), [
            'decision' => 'request_changes',
            'comment' => 'Please change the stay dates',
        ])->assertRedirect(route('approvals.special'))
            ->assertSessionHasErrors(['decision' => 'Hostel reservations can only be approved or rejected.']);

        $this->assertSame(ReservationStatus::PENDING_APPROVAL->value, $reservation->fresh()->status);
    }

    public function test_resource_owner_does_not_see_hostel_room_approvals(): void
    {
        $owner = User::factory()->role('resource_owner')->create();
        $admin = User::factory()->role('admin')->create();
        $requester = User::factory()->role('slt_employee')->create();
        $hall = Resource::factory()->create(['status' => 'active', 'name_model' => 'Main Auditorium']);
        $hostelCategory = ResourceCategory::factory()->create(['name' => config('hostel.category_name')]);
        $hostelType = ResourceType::factory()->create([
            'resource_category_id' => $hostelCategory->id,
            'name' => config('hostel.bed_type_name'),
        ]);
        $room = Resource::factory()->create([
            'status' => 'active',
            'name_model' => 'Welisara Ladies Room 01',
            'resource_type_id' => $hostelType->id,
        ]);
        $this->pendingReservation($requester, $hall, 'Orientation in Main Auditorium');
        $hostelStay = $this->pendingReservation($requester, $room, 'Hostel guest stay');
        $hostelStay->update(['type' => ReservationType::HOSTEL->value]);

        $this->actingAs($owner)->get(route('approvals.index'))
            ->assertOk()
            ->assertSee('Orientation in Main Auditorium', false)
            ->assertSee('Main Auditorium', false)
            ->assertDontSee('Hostel guest stay', false)
            ->assertDontSee('Welisara Ladies Room 01', false)
            ->assertDontSee(config('hostel.category_name'), false);

        $this->actingAs($owner)
            ->post(route('approvals.decision', $hostelStay), [
                'decision' => 'approve',
                'comment' => 'Resource owner should not decide hostel stays',
            ])
            ->assertForbidden();

        $this->actingAs($admin)->get(route('approvals.index'))
            ->assertOk()
            ->assertSee('Hostel guest stay', false)
            ->assertSee(config('hostel.category_name'), false);
    }

    private function pendingReservation(User $requester, Resource $resource, string $title, bool $special = false): Reservation
    {
        $start = now('UTC')->addDay()->setTime(4, 30);
        $reservation = Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'location_id' => $resource->location_id,
            'title' => $title,
            'purpose' => $title,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'special_approval' => $special,
            'reservation_date' => now('Asia/Colombo')->addDay()->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '12:00:00',
        ]);
        ReservationItem::factory()->create([
            'reservation_id' => $reservation->id,
            'resource_id' => $resource->id,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addHours(2),
            'resource_name_snapshot' => $resource->name_model,
        ]);

        return $reservation;
    }
}
