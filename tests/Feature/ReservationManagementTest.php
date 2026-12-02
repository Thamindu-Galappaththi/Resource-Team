<?php

namespace Tests\Feature;

use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\ReservationType;
use App\Models\Location;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Resource;
use App\Models\User;
use App\Notifications\ReservationCreated;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ReservationManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_create_reservation_succeeds_and_submits_for_approval(): void
    {
        Notification::fake();

        $user = User::factory()->role('coordinator')->create();
        $resource = Resource::factory()->create(['name_model' => 'Hall A', 'status' => 'active']);

        $this->actingAs($user)->post(route('reservations.store'), $this->payload($resource, $user, [
            'purpose' => 'CCNA Batch 12 practical lab',
        ]))->assertRedirect();

        $this->assertDatabaseHas('reservations', [
            'requester_id' => $user->id,
            'purpose' => 'CCNA Batch 12 practical lab',
            'status' => ReservationStatus::PENDING_APPROVAL->value,
        ]);
        $this->assertDatabaseHas('reservation_items', [
            'resource_id' => $resource->id,
            'status' => 'held',
            'resource_name_snapshot' => 'Hall A',
        ]);
        $this->assertDatabaseHas('reservation_status_history', [
            'to_status' => ReservationStatus::PENDING_APPROVAL->value,
        ]);

        Notification::assertNotSentTo($user, ReservationCreated::class);
    }

    public function test_pending_overlap_is_allowed_and_approved_overlap_is_rejected(): void
    {
        $user = User::factory()->role('coordinator')->create();
        $admin = User::factory()->role('admin')->create();
        $resource = Resource::factory()->create(['status' => 'active']);
        $date = now()->addDay()->toDateString();
        $payload = $this->payload($resource, $user, [
            'reservation_date' => $date,
            'start_time' => '09:00',
            'end_time' => '12:00',
        ]);

        $this->actingAs($user)->post(route('reservations.store'), $payload)->assertRedirect();

        $this->actingAs($user)->getJson(route('reservations.availability', [
            'resource_ids' => [$resource->id],
            'reservation_date' => $date,
            'start_time' => '10:00',
            'end_time' => '11:00',
        ]))->assertOk()->assertJsonPath('available', true)->assertJsonPath('message', 'This slot is available.');

        $this->actingAs($user)->post(route('reservations.store'), $this->payload($resource, $user, [
            'reservation_date' => $date,
            'start_time' => '10:00',
            'end_time' => '11:00',
            'purpose' => 'Second pending request',
        ]))->assertRedirect();

        $this->assertDatabaseCount('reservations', 2);

        $first = Reservation::query()->orderBy('id')->first();
        $this->actingAs($admin)->post(route('approvals.decision', $first), [
            'decision' => 'approve',
            'comment' => 'Approved for the morning slot',
        ])->assertRedirect();

        $this->actingAs($user)->getJson(route('reservations.availability', [
            'resource_ids' => [$resource->id],
            'reservation_date' => $date,
            'start_time' => '10:00',
            'end_time' => '11:00',
        ]))->assertOk()->assertJsonPath('available', false)->assertJsonPath('message', 'This slot is not available.');

        $this->actingAs($user)
            ->from(route('reservations.create'))
            ->post(route('reservations.store'), $this->payload($resource, $user, [
                'reservation_date' => $date,
                'start_time' => '10:00',
                'end_time' => '11:00',
                'purpose' => 'Overlapping attempt',
            ]))
            ->assertSessionHasErrors('start_time');

        $this->assertDatabaseCount('reservations', 2);
    }

    public function test_back_to_back_slots_do_not_conflict(): void
    {
        $user = User::factory()->role('coordinator')->create();
        $resource = Resource::factory()->create(['status' => 'active']);

        $this->actingAs($user)->post(route('reservations.store'), $this->payload($resource, $user, [
            'start_time' => '09:00',
            'end_time' => '10:00',
            'purpose' => 'Morning session',
        ]))->assertRedirect();

        $this->actingAs($user)->post(route('reservations.store'), $this->payload($resource, $user, [
            'start_time' => '10:00',
            'end_time' => '11:00',
            'purpose' => 'Next session',
        ]))->assertRedirect();

        $this->assertDatabaseCount('reservations', 2);
    }

    public function test_past_date_is_rejected(): void
    {
        $user = User::factory()->role('slt_employee')->create();
        $resource = Resource::factory()->create(['status' => 'active']);

        $this->actingAs($user)
            ->from(route('reservations.create'))
            ->post(route('reservations.store'), $this->payload($resource, $user, [
                'reservation_date' => now()->subDay()->toDateString(),
            ]))
            ->assertSessionHasErrors('reservation_date');
    }

    public function test_missing_resource_only_reports_the_resource_field(): void
    {
        $user = User::factory()->role('coordinator')->create();
        $resource = Resource::factory()->create();

        $this->actingAs($user)
            ->from(route('reservations.create'))
            ->post(route('reservations.store'), [
                'location_id' => $resource->location_id,
                'category_id' => $resource->type->resource_category_id,
                'reservation_date' => now()->toDateString(),
                'start_time' => '09:00',
                'end_time' => '10:00',
                'purpose' => 'Missing resource',
            ])
            ->assertSessionHasErrors('resource_id')
            ->assertSessionDoesntHaveErrors('resource_ids');
    }

    public function test_inactive_resource_cannot_be_booked(): void
    {
        $user = User::factory()->role('coordinator')->create();
        $resource = Resource::factory()->create(['status' => 'under_maintenance']);

        $this->actingAs($user)
            ->post(route('reservations.store'), $this->payload($resource, $user))
            ->assertSessionHasErrors('resource_id');
    }

    public function test_cancel_requires_reason_and_releases_the_slot(): void
    {
        $user = User::factory()->role('coordinator')->create();
        $resource = Resource::factory()->create(['status' => 'active']);

        $this->actingAs($user)->post(route('reservations.store'), $this->payload($resource, $user));
        $reservation = Reservation::query()->first();

        $this->actingAs($user)
            ->post(route('reservations.cancel', $reservation), [])
            ->assertSessionHasErrors('cancellation_reason');

        $this->actingAs($user)
            ->post(route('reservations.cancel', $reservation), [
                'cancellation_reason' => 'Batch postponed',
            ])
            ->assertRedirect(route('reservations.index'));

        $this->assertDatabaseHas('reservations', [
            'id' => $reservation->id,
            'status' => ReservationStatus::CANCELLED->value,
        ]);
        $this->assertDatabaseHas('reservation_items', [
            'reservation_id' => $reservation->id,
            'status' => 'cancelled',
        ]);

        $this->actingAs($user)->post(route('reservations.store'), $this->payload($resource, $user, [
            'reservation_date' => now('Asia/Colombo')->addDays(2)->toDateString(),
        ]));
        $second = Reservation::query()->latest('id')->first();
        $this->actingAs($user)
            ->postJson(route('reservations.cancel', $second), [
                'cancellation_reason' => 'Room no longer needed',
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Reservation cancelled successfully.');
        $this->assertSame(ReservationStatus::CANCELLED->value, $second->fresh()->status);
    }

    public function test_pending_reservation_can_be_edited_without_bypassing_conflict_checks(): void
    {
        $user = User::factory()->role('coordinator')->create();
        $resource = Resource::factory()->create(['status' => 'active']);
        $date = now('Asia/Colombo')->addDays(3)->toDateString();

        $this->actingAs($user)->post(route('reservations.store'), $this->payload($resource, $user, [
            'reservation_date' => $date,
        ]));
        $reservation = Reservation::query()->firstOrFail();

        $this->actingAs($user)->putJson(route('reservations.update', $reservation), [
            'reservation_date' => $date,
            'start_time' => '13:00',
            'end_time' => '14:00',
            'purpose' => 'Updated session',
        ])->assertOk();

        $this->assertDatabaseHas('reservations', [
            'id' => $reservation->id,
            'start_time' => '13:00:00',
            'end_time' => '14:00:00',
            'purpose' => 'Updated session',
        ]);

        $this->actingAs($user)->post(route('reservations.store'), $this->payload($resource, $user, [
            'reservation_date' => $date,
            'start_time' => '15:00',
            'end_time' => '16:00',
        ]));
        $this->actingAs($user)->putJson(route('reservations.update', $reservation), [
            'reservation_date' => $date,
            'start_time' => '15:30',
            'end_time' => '16:30',
            'purpose' => 'Conflicting session',
        ])->assertUnprocessable();
    }

    public function test_cancelled_and_rejected_reservations_hide_cancel_for_admin(): void
    {
        $admin = User::factory()->role('admin')->create();
        $requester = User::factory()->role('slt_employee')->create();

        $cancelled = Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'status' => ReservationStatus::CANCELLED->value,
            'purpose' => 'Cancelled hall booking',
        ]);
        $rejected = Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'status' => ReservationStatus::REJECTED->value,
            'purpose' => 'Rejected hall booking',
        ]);
        $pending = Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'purpose' => 'Pending hall booking',
        ]);

        $this->actingAs($admin)
            ->getJson(route('reservations.feed'))
            ->assertOk()
            ->assertJsonFragment(['id' => $cancelled->id, 'can_cancel' => false])
            ->assertJsonFragment(['id' => $rejected->id, 'can_cancel' => false])
            ->assertJsonFragment(['id' => $pending->id, 'can_cancel' => true]);

        $this->get(route('reservations.show', $cancelled))
            ->assertOk()
            ->assertDontSee('Cancel reservation', false);
        $this->get(route('reservations.show', $rejected))
            ->assertOk()
            ->assertDontSee('Cancel reservation', false);
        $this->get(route('reservations.show', $pending))
            ->assertOk()
            ->assertSee('Cancel reservation', false);

        $this->post(route('reservations.cancel', $cancelled), [
            'cancellation_reason' => 'again',
        ])->assertForbidden();
        $this->post(route('reservations.cancel', $rejected), [
            'cancellation_reason' => 'again',
        ])->assertForbidden();
    }

    public function test_existing_reservations_modal_item_status_matches_reservation_status(): void
    {
        $admin = User::factory()->role('admin')->create();
        $requester = User::factory()->role('slt_employee')->create();
        $resource = Resource::factory()->create(['status' => 'active', 'name_model' => 'Welisara Single 101']);

        $pending = Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'purpose' => 'Pending hostel stay',
        ]);
        ReservationItem::factory()->create([
            'reservation_id' => $pending->id,
            'resource_id' => $resource->id,
            'resource_name_snapshot' => 'Welisara Single 101',
            'status' => 'cancelled',
        ]);

        $rejected = Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'status' => ReservationStatus::REJECTED->value,
            'purpose' => 'Rejected hostel stay',
        ]);
        ReservationItem::factory()->create([
            'reservation_id' => $rejected->id,
            'resource_id' => $resource->id,
            'resource_name_snapshot' => 'Welisara Single 101',
            'status' => 'cancelled',
        ]);

        $payload = $this->actingAs($admin)
            ->getJson(route('reservations.feed'))
            ->assertOk()
            ->json('reservations');
        $pendingRow = collect($payload)->firstWhere('purpose', 'Pending hostel stay');
        $rejectedRow = collect($payload)->firstWhere('purpose', 'Rejected hostel stay');
        $this->assertSame('Pending approval', $pendingRow['items'][0]['status']);
        $this->assertSame('Rejected', $rejectedRow['items'][0]['status']);
        $this->assertNotSame('Cancelled', $pendingRow['items'][0]['status']);
    }

    public function test_existing_reservations_feed_marks_special_approval_for_resource_owners(): void
    {
        $owner = User::factory()->role('resource_owner')->create();
        $requester = User::factory()->role('slt_employee')->create();
        $resource = Resource::factory()->create(['status' => 'active', 'name_model' => 'Mini Auditorium 1']);

        $special = Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'purpose' => 'Holiday chip calendar test',
            'special_approval' => true,
        ]);
        ReservationItem::factory()->create([
            'reservation_id' => $special->id,
            'resource_id' => $resource->id,
            'resource_name_snapshot' => 'Mini Auditorium 1',
        ]);

        $normal = Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'purpose' => 'Hands-on training',
            'special_approval' => false,
        ]);
        ReservationItem::factory()->create([
            'reservation_id' => $normal->id,
            'resource_id' => $resource->id,
            'resource_name_snapshot' => 'Mini Auditorium 1',
        ]);

        $payload = $this->actingAs($owner)
            ->getJson(route('reservations.feed'))
            ->assertOk()
            ->json('reservations');

        $specialRow = collect($payload)->firstWhere('id', $special->id);
        $normalRow = collect($payload)->firstWhere('id', $normal->id);

        $this->assertTrue($specialRow['special_approval']);
        $this->assertSame('pending_approval', $specialRow['status']);
        $this->assertFalse($normalRow['special_approval']);
    }

    public function test_existing_reservations_feed_includes_resource_owner_only_when_set(): void
    {
        $admin = User::factory()->role('admin')->create();
        $requester = User::factory()->role('slt_employee')->create();
        $owned = Resource::factory()->create([
            'status' => 'active',
            'name_model' => 'Owned Conference Hall',
            'resource_owner' => 'Hall Keeper',
        ]);
        $plain = Resource::factory()->create([
            'status' => 'active',
            'name_model' => 'Open Conference Hall',
            'resource_owner' => null,
        ]);

        $withOwner = Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'status' => ReservationStatus::APPROVED->value,
            'purpose' => 'Owned hall booking',
        ]);
        ReservationItem::factory()->create([
            'reservation_id' => $withOwner->id,
            'resource_id' => $owned->id,
            'resource_name_snapshot' => 'Owned Conference Hall',
        ]);

        $withoutOwner = Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'status' => ReservationStatus::APPROVED->value,
            'purpose' => 'Open hall booking',
        ]);
        ReservationItem::factory()->create([
            'reservation_id' => $withoutOwner->id,
            'resource_id' => $plain->id,
            'resource_name_snapshot' => 'Open Conference Hall',
        ]);

        $payload = $this->actingAs($admin)
            ->getJson(route('reservations.feed'))
            ->assertOk()
            ->json('reservations');
        $ownedRow = collect($payload)->firstWhere('purpose', 'Owned hall booking');
        $plainRow = collect($payload)->firstWhere('purpose', 'Open hall booking');

        $this->assertSame('Hall Keeper', $ownedRow['items'][0]['owner']);
        $this->assertNull($plainRow['items'][0]['owner']);

        $this->actingAs($admin)->get(route('reservations.show', $withOwner))
            ->assertOk()
            ->assertSee('Hall Keeper', false);
        $this->actingAs($admin)->get(route('reservations.show', $withoutOwner))
            ->assertOk()
            ->assertDontSee('>Owner<', false);
    }

    public function test_existing_reservations_filter_catalog_maps_resource_category(): void
    {
        $user = User::factory()->role('coordinator')->create();
        $resource = Resource::factory()->create(['name_model' => 'Audio Mixer Pro']);

        $this->actingAs($user)->get(route('reservations.index'))
            ->assertOk()
            ->assertSee('filterCatalog', false)
            ->assertSee('Audio Mixer Pro', false)
            ->assertSee('"category_id":"'.$resource->type->resource_category_id.'"', false);
    }

    public function test_existing_reservations_filter_by_status(): void
    {
        $admin = User::factory()->role('admin')->create();
        $requester = User::factory()->role('slt_employee')->create();

        Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'purpose' => 'Pending hall booking',
        ]);
        Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'status' => ReservationStatus::CANCELLED->value,
            'purpose' => 'Cancelled hall booking',
        ]);

        $this->actingAs($admin)
            ->get(route('reservations.index', ['status' => ReservationStatus::PENDING_APPROVAL->value]))
            ->assertOk()
            ->assertSee('Pending hall booking')
            ->assertDontSee('Cancelled hall booking');

        $this->actingAs($admin)
            ->getJson(route('reservations.feed', ['status' => ReservationStatus::PENDING_APPROVAL->value]))
            ->assertOk()
            ->assertJsonFragment(['purpose' => 'Pending hall booking'])
            ->assertJsonMissing(['purpose' => 'Cancelled hall booking']);

        $this->actingAs($admin)
            ->getJson(route('reservations.index', ['search' => 'tt']))
            ->assertOk()
            ->assertHeader('content-type', 'text/html; charset=UTF-8')
            ->assertSee('Existing Reservations', false);
    }

    public function test_calendar_and_create_pages_render(): void
    {
        $user = User::factory()->role('coordinator')->create();

        $this->actingAs($user)->get(route('reservations.calendar'))
            ->assertOk()
            ->assertSee('Reservation Calendar')
            ->assertSee('reservationCalendar')
            ->assertSee('id="refreshCalendarButton"', false)
            ->assertSee('data-slt-employee="0"', false)
            ->assertDontSee('is-slt-calendar', false)
            ->assertSee('fullcalendar@6.1.19', false)
            ->assertSee('js/reservation-calendar.js', false)
            ->assertSeeInOrder([
                'id="calendar-location"',
                'id="calendar-category"',
                'id="calendar-resource"',
                'id="calendar-status"',
            ], false);
        $this->actingAs($user)->get(route('reservations.create'))
            ->assertOk()
            ->assertSee('Purpose of Reservation')
            ->assertSee('Select a time range')
            ->assertSee('data-cu-multiple', false);
        $this->actingAs($user)->get(route('reservations.index'))->assertOk()->assertSee('Existing Reservations');
    }

    public function test_calendar_json_returns_month_payload(): void
    {
        $user = User::factory()->role('coordinator')->create();

        $this->actingAs($user)
            ->getJson(route('reservations.calendar.stats', ['year' => 2026, 'month' => 10]))
            ->assertOk()
            ->assertJsonPath('year', 2026)
            ->assertJsonPath('month', 10)
            ->assertJsonStructure(['label', 'cells', 'stats', 'reservationsByDate', 'holidaysByDate', 'prev', 'next'])
            ->assertJsonPath('holidaysByDate.2026-10-25.kind', 'poya');
    }

    public function test_calendar_events_include_each_resource_item(): void
    {
        $user = User::factory()->role('coordinator')->create();
        $hallA = Resource::factory()->create(['name_model' => 'Hall A']);
        $hallB = Resource::factory()->create([
            'name_model' => 'Hall B',
            'location_id' => $hallA->location_id,
            'resource_type_id' => $hallA->resource_type_id,
        ]);

        $this->actingAs($user)->post(route('reservations.store'), $this->payload($hallA, $user, [
            'resource_id' => $hallA->id,
            'resource_ids' => [$hallA->id, $hallB->id],
            'purpose' => 'Dual hall booking',
        ]))->assertRedirect();

        $events = $this->actingAs($user)
            ->getJson(route('reservations.calendar.events', [
                'start' => now()->startOfMonth()->toIso8601String(),
                'end' => now()->endOfMonth()->addDay()->toIso8601String(),
            ]))
            ->assertOk()
            ->json();

        $resources = collect($events)->pluck('extendedProps.resource')->filter();
        $this->assertTrue($resources->contains(fn ($name) => str_contains((string) $name, 'Hall A')));
        $this->assertTrue($resources->contains(fn ($name) => str_contains((string) $name, 'Hall B')));
    }

    public function test_nebula_sms_user_cannot_create_but_can_view_list(): void
    {
        $user = User::factory()->role('nebula_sms_user')->create();

        $this->actingAs($user)->get(route('reservations.create'))->assertForbidden();
        $this->actingAs($user)->get(route('reservations.index'))->assertOk();
        $this->actingAs($user)->get(route('reservations.calendar'))->assertOk();
    }

    public function test_location_dropdown_uses_campus_order(): void
    {
        $user = User::factory()->role('coordinator')->create();
        \App\Models\Location::factory()->create(['name' => 'Peradeniya']);
        \App\Models\Location::factory()->create(['name' => 'Welisara']);
        \App\Models\Location::factory()->create(['name' => 'Moratuwa']);

        $response = $this->actingAs($user)->getJson(route('reservations.lookups'));

        $response->assertOk();
        $this->assertSame(
            ['Welisara', 'Moratuwa', 'Peradeniya'],
            collect($response->json('locations'))->pluck('name')->all()
        );
    }

    public function test_calendar_filter_catalog_maps_resource_location_and_category(): void
    {
        $user = User::factory()->role('coordinator')->create();
        $resource = Resource::factory()->create(['name_model' => 'Audio Mixer Pro']);

        $this->actingAs($user)->get(route('reservations.calendar'))
            ->assertOk()
            ->assertSee('filterCatalog', false)
            ->assertSee('"name":"Audio Mixer Pro"', false)
            ->assertSee('"location_id":"'.$resource->location_id.'"', false)
            ->assertSee('"category_id":"'.$resource->type->resource_category_id.'"', false);
    }

    public function test_resource_owner_can_download_this_weeks_approved_sheet(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-11 10:00:00', 'Asia/Colombo'));

        $owner = User::factory()->role('resource_owner')->create(['name' => 'Owned Lab Manager']);
        $requester = User::factory()->role('slt_employee')->create(['name' => 'Nadeesha Perera']);
        $location = Location::factory()->create(['name' => 'Welisara']);
        $resource = Resource::factory()->create([
            'name_model' => 'Main Auditorium',
            'location_id' => $location->id,
        ]);

        $approved = Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'location_id' => $location->id,
            'status' => ReservationStatus::APPROVED->value,
            'title' => 'CCNA special lab',
            'purpose' => 'Batch 12 extra hours',
            'lecturer_name' => 'Mr. Silva',
            'special_approval' => true,
            'attendee_count' => 18,
            'reservation_date' => '2026-11-12',
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
        ]);
        ReservationItem::factory()->create([
            'reservation_id' => $approved->id,
            'resource_id' => $resource->id,
            'resource_name_snapshot' => 'Main Auditorium',
        ]);

        Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'location_id' => $location->id,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'purpose' => 'Pending should stay off the sheet',
            'reservation_date' => '2026-11-13',
        ]);
        Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'type' => ReservationType::HOSTEL->value,
            'status' => ReservationStatus::APPROVED->value,
            'purpose' => 'Hostel stay stays off the sheet',
            'reservation_date' => '2026-11-12',
        ]);

        $this->actingAs($owner)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('This week’s approved bookings', false)
            ->assertSee('Download PDF', false)
            ->assertSee('Download image', false);

        $pdf = $this->actingAs($owner)->get(route('reservations.week-sheet', ['format' => 'pdf']));
        $pdf->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('content-type'));
        $this->assertStringContainsString('weekly-reservations-2026-11-09.pdf', (string) $pdf->headers->get('content-disposition'));

        $this->actingAs($owner)
            ->get(route('reservations.week-sheet', ['format' => 'png']))
            ->assertOk()
            ->assertSee('Weekly approved reservations', false)
            ->assertSee('CCNA special lab', false)
            ->assertSee('Batch 12 extra hours', false)
            ->assertSee('Lecturer: Mr. Silva', false)
            ->assertSee('Special approval', false)
            ->assertSee('18 attendees', false)
            ->assertSee('Main Auditorium', false)
            ->assertSee('Nadeesha Perera', false)
            ->assertDontSee('Pending should stay off the sheet', false)
            ->assertDontSee('Hostel stay stays off the sheet', false);

        $this->actingAs(User::factory()->role('slt_employee')->create())
            ->get(route('reservations.week-sheet'))
            ->assertForbidden();

        Carbon::setTestNow();
    }

    public function test_past_pending_resource_reservations_expire_and_hostel_requests_stay_pending(): void
    {
        $owner = User::factory()->role('resource_owner')->create();
        $resource = Resource::factory()->create(['status' => 'active', 'name_model' => 'Owner Hall']);
        $timezone = config('reservations.display_timezone', 'Asia/Colombo');
        $yesterday = now($timezone)->subDay();

        $past = Reservation::factory()->create([
            'type' => ReservationType::STANDARD->value,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'reservation_date' => $yesterday->toDateString(),
            'title' => 'Yesterday pending lab',
            'location_id' => $resource->location_id,
        ]);
        $item = ReservationItem::factory()->create([
            'reservation_id' => $past->id,
            'resource_id' => $resource->id,
            'status' => ReservationItemStatus::HELD->value,
            'starts_at' => $yesterday->copy()->setTime(9, 0)->utc(),
            'ends_at' => $yesterday->copy()->setTime(11, 0)->utc(),
        ]);
        $today = Reservation::factory()->create([
            'type' => ReservationType::STANDARD->value,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'reservation_date' => now($timezone)->toDateString(),
            'title' => 'Today pending lab',
        ]);
        $hostel = Reservation::factory()->create([
            'type' => ReservationType::HOSTEL->value,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'reservation_date' => $yesterday->toDateString(),
            'title' => 'Past hostel stay',
        ]);

        $this->actingAs($owner)->get(route('reservations.calendar'))->assertOk();

        $this->assertSame(ReservationStatus::EXPIRED->value, $past->fresh()->status);
        $this->assertSame(ReservationItemStatus::CANCELLED->value, $item->fresh()->status);
        $this->assertSame(ReservationStatus::PENDING_APPROVAL->value, $today->fresh()->status);
        $this->assertSame(ReservationStatus::PENDING_APPROVAL->value, $hostel->fresh()->status);
        $this->assertDatabaseHas('reservation_status_history', [
            'reservation_id' => $past->id,
            'to_status' => ReservationStatus::EXPIRED->value,
        ]);

        $events = $this->actingAs($owner)
            ->getJson(route('resources.calendar.events', [
                'start' => $yesterday->copy()->subDay()->toIso8601String(),
                'end' => now($timezone)->addDay()->toIso8601String(),
            ]))
            ->assertOk()
            ->json();

        $pastEvent = collect($events)->first(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $past->id);
        $this->assertNotNull($pastEvent);
        $this->assertSame(ReservationStatus::EXPIRED->value, $pastEvent['extendedProps']['statusValue']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Resource $resource, User $user, array $overrides = []): array
    {
        return array_merge([
            'resource_id' => $resource->id,
            'resource_ids' => [$resource->id],
            'requester_id' => $user->id,
            'location_id' => $resource->location_id,
            'category_id' => $resource->type->resource_category_id,
            'reservation_date' => now()->addDay()->toDateString(),
            'start_time' => '09:00',
            'end_time' => '12:00',
            'title' => 'Networking training',
            'purpose' => 'Training session',
            'attendee_count' => 10,
        ], $overrides);
    }
}
