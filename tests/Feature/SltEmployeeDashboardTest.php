<?php

namespace Tests\Feature;

use App\Enums\CanteenReservationStatus;
use App\Enums\ReservationStatus;
use App\Enums\ReservationType;
use App\Models\CanteenReservation;
use App\Models\HostelStayDetail;
use App\Models\Location;
use App\Models\MealMenu;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Resource;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SltEmployeeDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_resource_my_requests_only_lists_own_bookings(): void
    {
        $employee = User::factory()->role('slt_employee')->create();
        $other = User::factory()->role('slt_employee')->create();

        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'title' => 'My projector booking',
            'status' => ReservationStatus::PENDING_APPROVAL->value,
        ]);
        Reservation::factory()->create([
            'requester_id' => $other->id,
            'title' => 'Secret other booking',
        ]);
        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'type' => ReservationType::HOSTEL->value,
            'title' => 'Should stay on hostel list',
        ]);

        $this->actingAs($employee)
            ->get(route('reservations.mine'))
            ->assertOk()
            ->assertSee('My Normal Requests')
            ->assertSee('Reference')
            ->assertSee('Request')
            ->assertSee('Details')
            ->assertSee('My projector booking')
            ->assertDontSee('Secret other booking')
            ->assertDontSee('Should stay on hostel list');
    }

    public function test_my_requests_show_newest_created_first(): void
    {
        $employee = User::factory()->role('slt_employee')->create();

        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'title' => 'Older hall booking',
            'reservation_date' => now()->addDays(10)->toDateString(),
            'created_at' => now()->subDay(),
        ]);
        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'title' => 'Newer hall booking',
            'reservation_date' => now()->addDay()->toDateString(),
            'created_at' => now(),
        ]);
        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'type' => ReservationType::HOSTEL->value,
            'title' => 'Older hostel stay',
            'reservation_date' => now()->addDays(10)->toDateString(),
            'created_at' => now()->subDay(),
        ]);
        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'type' => ReservationType::HOSTEL->value,
            'title' => 'Newer hostel stay',
            'reservation_date' => now()->addDay()->toDateString(),
            'created_at' => now(),
        ]);

        $resourceHtml = $this->actingAs($employee)
            ->get(route('reservations.mine'))
            ->assertOk()
            ->assertSee('Newer hall booking')
            ->assertSee('Older hall booking')
            ->getContent();
        $this->assertLessThan(
            strpos($resourceHtml, 'Older hall booking'),
            strpos($resourceHtml, 'Newer hall booking')
        );

        $hostelHtml = $this->actingAs($employee)
            ->get(route('hostel.mine'))
            ->assertOk()
            ->assertSee('Newer hostel stay')
            ->assertSee('Older hostel stay')
            ->getContent();
        $this->assertLessThan(
            strpos($hostelHtml, 'Older hostel stay'),
            strpos($hostelHtml, 'Newer hostel stay')
        );
    }

    public function test_hostel_my_requests_only_lists_own_hostel_bookings(): void
    {
        $employee = User::factory()->role('slt_employee')->create();
        $other = User::factory()->role('slt_employee')->create();

        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'type' => ReservationType::HOSTEL->value,
            'title' => 'My hostel stay',
        ]);
        Reservation::factory()->create([
            'requester_id' => $other->id,
            'type' => ReservationType::HOSTEL->value,
            'title' => 'Other hostel stay',
        ]);
        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'title' => 'Lab booking',
        ]);

        $this->actingAs($employee)
            ->get(route('hostel.mine'))
            ->assertOk()
            ->assertSee('My Hostel Requests')
            ->assertSee('Guest')
            ->assertSee('Stay dates')
            ->assertSee('My hostel stay')
            ->assertDontSee('Other hostel stay')
            ->assertDontSee('Lab booking');
    }

    public function test_canteen_my_requests_only_lists_own_meal_orders(): void
    {
        $employee = User::factory()->role('slt_employee')->create();
        $other = User::factory()->role('slt_employee')->create();

        CanteenReservation::factory()->create([
            'requested_by_user_id' => $employee->id,
            'reservation_name' => 'Team lunch order',
            'meal_type' => 'breakfast',
            'number_of_orders' => 15,
            'status' => CanteenReservationStatus::PENDING->value,
            'created_at' => now()->subHour(),
        ]);
        CanteenReservation::factory()->create([
            'requested_by_user_id' => $employee->id,
            'reservation_name' => 'Newest canteen order',
            'meal_type' => 'lunch',
            'number_of_orders' => 7,
            'status' => CanteenReservationStatus::PENDING->value,
            'created_at' => now(),
        ]);
        CanteenReservation::factory()->create([
            'requested_by_user_id' => $other->id,
            'reservation_name' => 'Secret canteen order',
        ]);

        $html = $this->actingAs($employee)
            ->get(route('canteen.mine'))
            ->assertOk()
            ->assertSee('My Canteen Requests')
            ->assertSee('Reference')
            ->assertSee('Details')
            ->assertSee('Team lunch order')
            ->assertSee('15 orders')
            ->assertSee('7 orders')
            ->assertSee('slt-table__title', false)
            ->assertSee('data-reason="1"', false)
            ->assertDontSee('Breakfast', false)
            ->assertDontSee('Lunch', false)
            ->assertDontSee('Secret canteen order')
            ->getContent();

        $this->assertLessThan(
            strpos($html, 'Team lunch order'),
            strpos($html, 'Newest canteen order')
        );
    }

    public function test_my_requests_ajax_pagination_returns_table_fragment(): void
    {
        $employee = User::factory()->role('slt_employee')->create();

        foreach (range(1, 12) as $index) {
            Reservation::factory()->create([
                'requester_id' => $employee->id,
                'title' => 'Resource booking '.$index,
                'reservation_date' => now()->subDays($index)->toDateString(),
            ]);
        }

        $this->actingAs($employee)
            ->get(route('reservations.mine'))
            ->assertOk()
            ->assertSee('Showing 1–10 of 12')
            ->assertSee('id="slt-results"', false)
            ->assertDontSee('slt-action--inline');

        $this->actingAs($employee)
            ->get(route('reservations.mine', ['page' => 2]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee('Showing 11–12 of 12')
            ->assertSee('id="slt-results"', false)
            ->assertDontSee('My Normal Requests')
            ->assertSee('Resource booking 1')
            ->assertSee('Resource booking 2')
            ->assertDontSee('>Resource booking 12<', false)
            ->assertDontSee('partial=1', false);

        $this->actingAs($employee)
            ->get(route('reservations.mine', ['page' => 2, 'partial' => 1]))
            ->assertOk()
            ->assertSee('Showing 11–12 of 12')
            ->assertDontSee('My Normal Requests');

        $queries = 0;
        \Illuminate\Support\Facades\DB::listen(static function () use (&$queries) {
            $queries++;
        });

        $this->actingAs($employee)
            ->get(route('reservations.mine', ['page' => 2, 'partial' => 1]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertSee('Showing 11–12 of 12');

        $this->assertLessThanOrEqual(15, $queries);
    }

    public function test_employees_cannot_open_staff_lists_or_see_list_buttons(): void
    {
        $employee = User::factory()->role('slt_employee')->create();

        $this->actingAs($employee)->get(route('reservations.index'))
            ->assertForbidden()
            ->assertSee('Page not available')
            ->assertSee('Calendar, Create, or My Requests')
            ->assertDontSee('This page is not available for your role.');
        $this->actingAs($employee)->get(route('reservations.feed'))->assertForbidden();
        $this->actingAs($employee)->get(route('hostel.index'))
            ->assertForbidden()
            ->assertSee('Page not available');
        $this->actingAs($employee)->get(route('canteen.index'))->assertForbidden()->assertSee('Page not available');
        $this->actingAs($employee)->get(route('canteen.dashboard'))->assertForbidden();
        $this->actingAs($employee)->get(route('canteen.forecast', ['date' => now()->toDateString()]))->assertForbidden();

        $this->actingAs($employee)
            ->get(route('reservations.create'))
            ->assertOk()
            ->assertDontSee('Existing Reservations');
        $this->actingAs($employee)
            ->get(route('hostel.create'))
            ->assertOk()
            ->assertDontSee('Hostel Reservations');
        $this->actingAs($employee)
            ->get(route('canteen.create'))
            ->assertOk()
            ->assertDontSee('All reservations');
    }

    public function test_guests_cannot_open_my_requests(): void
    {
        $this->get(route('reservations.mine'))->assertRedirect(route('login'));
        $this->get(route('hostel.mine'))->assertRedirect(route('login'));
        $this->get(route('canteen.mine'))->assertRedirect(route('login'));
    }

    public function test_module_dashboards_show_only_that_sections_actions(): void
    {
        $employee = User::factory()->role('slt_employee')->create();

        $this->actingAs($employee)
            ->get(route('hostel.home'))
            ->assertOk()
            ->assertSee('Hostel Reservation')
            ->assertSee('Reservation Calendar')
            ->assertSee('Create Reservation')
            ->assertSee('My Requests')
            ->assertSee(route('hostel.calendar', absolute: false))
            ->assertDontSee(route('reservations.create', absolute: false));

        $this->actingAs($employee)
            ->get(route('canteen.home'))
            ->assertOk()
            ->assertSee('Canteen Reservation')
            ->assertSee(route('canteen.calendar', absolute: false))
            ->assertSee(route('canteen.create', absolute: false));
    }

    public function test_hostel_and_canteen_calendars_render_for_employees(): void
    {
        $employee = User::factory()->role('slt_employee')->create();

        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'type' => ReservationType::HOSTEL->value,
            'title' => 'My hostel stay',
            'reservation_date' => now()->toDateString(),
        ]);

        CanteenReservation::factory()->create([
            'requested_by_user_id' => $employee->id,
            'reservation_name' => 'Team lunch order',
            'reservation_date' => now()->toDateString(),
        ]);

        $other = User::factory()->role('slt_employee')->create();
        Reservation::factory()->create([
            'requester_id' => $other->id,
            'type' => ReservationType::HOSTEL->value,
            'title' => 'Other hostel stay',
            'reservation_date' => now()->toDateString(),
        ]);
        CanteenReservation::factory()->create([
            'requested_by_user_id' => $other->id,
            'reservation_name' => 'Secret canteen title',
            'reservation_date' => now()->toDateString(),
        ]);

        $this->actingAs($employee)
            ->get(route('hostel.calendar'))
            ->assertOk()
            ->assertSee('Hostel Reservation Calendar')
            ->assertSee('Create Reservation')
            ->assertSee('is-slt-calendar', false)
            ->assertSee('reservation-calendar.js?v=33', false)
            ->assertDontSee('All locations')
            ->assertSee(route('hostel.create', absolute: false));

        $hostelMine = Reservation::query()->where('title', 'My hostel stay')->first();
        $hostelOther = Reservation::query()->where('title', 'Other hostel stay')->first();
        $range = [
            'start' => now()->subDay()->toDateString(),
            'end' => now()->addMonths(2)->toDateString(),
        ];
        $hostelEvents = collect($this->actingAs($employee)
            ->getJson(route('hostel.calendar.events', $range))
            ->assertOk()
            ->json());
        $mineHostel = $hostelEvents->first(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $hostelMine->id);
        $otherHostel = $hostelEvents->first(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $hostelOther->id);
        $this->assertNotNull($mineHostel);
        $this->assertNotNull($otherHostel);
        $this->assertSame('My hostel stay', $mineHostel['title']);
        $this->assertNotEmpty($mineHostel['extendedProps']['url'] ?? null);
        $this->assertEmpty($otherHostel['extendedProps']['url'] ?? null);
        $this->assertNotSame('Other hostel stay', $otherHostel['title']);

        $this->actingAs($employee)
            ->get(route('canteen.calendar'))
            ->assertOk()
            ->assertSee('Canteen Reservation Calendar')
            ->assertSee('Create Reservation')
            ->assertSee('is-slt-calendar', false)
            ->assertSee('reservation-calendar.js?v=33', false)
            ->assertDontSee('All locations')
            ->assertSee(route('canteen.create', absolute: false));

        $canteenMine = CanteenReservation::query()->where('reservation_name', 'Team lunch order')->first();
        $canteenOther = CanteenReservation::query()->where('reservation_name', 'Secret canteen title')->first();
        $canteenEvents = collect($this->actingAs($employee)
            ->getJson(route('canteen.calendar.events', $range))
            ->assertOk()
            ->json());
        $mineCanteen = $canteenEvents->first(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $canteenMine->id);
        $otherCanteen = $canteenEvents->first(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $canteenOther->id);
        $this->assertNotNull($mineCanteen);
        $this->assertNotNull($otherCanteen);
        $this->assertSame('Team lunch order', $mineCanteen['title']);
        $this->assertNotEmpty($mineCanteen['extendedProps']['url'] ?? null);
        $this->assertEmpty($otherCanteen['extendedProps']['url'] ?? null);
        $this->assertNotSame('Secret canteen title', $otherCanteen['title']);
    }

    public function test_canteen_calendar_labels_use_the_meal_plan_not_the_meal_type(): void
    {
        $employee = User::factory()->role('slt_employee')->create();
        $menu = MealMenu::query()->create([
            'name' => 'Rice and curry',
            'image_path' => 'meal-menus/rice.jpg',
        ]);
        $location = Location::factory()->create(['name' => 'Welisara']);
        $reservation = CanteenReservation::factory()->create([
            'requested_by_user_id' => $employee->id,
            'reservation_name' => 'Team lunch order',
            'location_id' => $location->id,
            'meal_type' => 'lunch',
            'meal_menu_id' => $menu->id,
            'reservation_date' => now()->toDateString(),
        ]);

        $event = collect($this->actingAs($employee)
            ->getJson(route('canteen.calendar.events', [
                'start' => now()->subDay()->toDateString(),
                'end' => now()->addMonths(2)->toDateString(),
            ]))
            ->assertOk()
            ->json())
            ->first(fn ($row) => ($row['extendedProps']['reservationId'] ?? null) === $reservation->id);

        $this->assertNotNull($event);
        $this->assertSame('Rice and curry', $event['extendedProps']['resource']);
        $this->assertNotSame('Lunch', $event['extendedProps']['resource']);
        $this->assertNotSame('Breakfast', $event['extendedProps']['resource']);
        $this->assertNotSame('Welisara', $event['extendedProps']['resource']);
    }

    public function test_normal_calendar_hides_hostel_stays_for_slt_employees(): void
    {
        $employee = User::factory()->role('slt_employee')->create();

        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'title' => 'Lab session',
            'reservation_date' => now()->toDateString(),
        ]);
        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'type' => ReservationType::HOSTEL->value,
            'title' => 'Guest wing stay',
            'reservation_date' => now()->toDateString(),
        ]);

        $stats = $this->actingAs($employee)
            ->getJson(route('reservations.calendar.stats'))
            ->assertOk()
            ->json();
        $encoded = json_encode($stats);

        $this->assertStringContainsString('Lab session', $encoded);
        $this->assertStringNotContainsString('Guest wing stay', $encoded);

        $hostelEvents = json_encode($this->actingAs($employee)
            ->getJson(route('hostel.calendar.events', [
                'start' => now()->subDay()->toDateString(),
                'end' => now()->addMonths(2)->toDateString(),
            ]))
            ->assertOk()
            ->json());
        $this->assertStringContainsString('Guest wing stay', $hostelEvents);
        $this->assertStringNotContainsString('Lab session', $hostelEvents);
    }

    public function test_calendar_stat_cards_count_only_the_logged_in_employees_bookings(): void
    {
        $employee = User::factory()->role('slt_employee')->create();
        $other = User::factory()->role('slt_employee')->create();
        $today = now(config('reservations.display_timezone', 'Asia/Colombo'))->toDateString();

        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'title' => 'My lab booking',
            'reservation_date' => $today,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
        ]);
        Reservation::factory()->create([
            'requester_id' => $other->id,
            'title' => 'Other lab booking',
            'reservation_date' => $today,
            'status' => ReservationStatus::APPROVED->value,
        ]);
        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'type' => ReservationType::HOSTEL->value,
            'title' => 'My hostel stay',
            'reservation_date' => $today,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
        ]);
        Reservation::factory()->create([
            'requester_id' => $other->id,
            'type' => ReservationType::HOSTEL->value,
            'title' => 'Other hostel stay',
            'reservation_date' => $today,
            'status' => ReservationStatus::APPROVED->value,
        ]);
        CanteenReservation::factory()->create([
            'requested_by_user_id' => $employee->id,
            'reservation_name' => 'My lunch order',
            'reservation_date' => $today,
            'status' => CanteenReservationStatus::PENDING->value,
        ]);
        CanteenReservation::factory()->create([
            'requested_by_user_id' => $other->id,
            'reservation_name' => 'Other lunch order',
            'reservation_date' => $today,
            'status' => CanteenReservationStatus::APPROVED->value,
        ]);

        $this->actingAs($employee)
            ->getJson(route('reservations.calendar.stats'))
            ->assertOk()
            ->assertJsonPath('stats.month', 1)
            ->assertJsonPath('stats.today', 1)
            ->assertJsonPath('stats.pending', 1)
            ->assertJsonPath('stats.approved', 0);

        $this->actingAs($employee)
            ->getJson(route('hostel.calendar.stats'))
            ->assertOk()
            ->assertJsonPath('stats.month', 1)
            ->assertJsonPath('stats.today', 1)
            ->assertJsonPath('stats.pending', 1)
            ->assertJsonPath('stats.approved', 0);

        $this->actingAs($employee)
            ->getJson(route('canteen.calendar.stats'))
            ->assertOk()
            ->assertJsonPath('stats.month', 1)
            ->assertJsonPath('stats.today', 1)
            ->assertJsonPath('stats.pending', 1)
            ->assertJsonPath('stats.approved', 0);
    }

    public function test_calendar_filters_only_list_and_return_the_employees_own_bookings(): void
    {
        $employee = User::factory()->role('slt_employee')->create();
        $other = User::factory()->role('slt_employee')->create();
        $mineResource = Resource::factory()->create(['name_model' => 'My Lab Room']);
        $mineResource->location->update(['name' => 'Employee Campus']);
        $mineResource->type->category->update(['name' => 'Employee Labs']);
        $otherResource = Resource::factory()->create(['name_model' => 'Secret Hall']);
        $otherResource->location->update(['name' => 'Other Campus']);
        $otherResource->type->category->update(['name' => 'Other Halls']);

        $mine = $this->calendarBooking($employee, $mineResource, 'My lab booking');
        $theirs = $this->calendarBooking($other, $otherResource, 'Secret other booking');
        $range = [
            'start' => now()->subDay()->toIso8601String(),
            'end' => now()->addMonths(2)->toIso8601String(),
        ];

        $this->actingAs($employee)
            ->get(route('reservations.calendar'))
            ->assertOk()
            ->assertSee('is-slt-calendar', false)
            ->assertSee('reservation-calendar.js?v=33', false)
            ->assertDontSee('All locations')
            ->assertDontSee('id="calendar-location"', false)
            ->assertDontSee('id="refreshCalendarButton"', false);

        $filtered = collect($this->actingAs($employee)
            ->getJson(route('reservations.calendar.events', $range + [
                'location_id' => $mineResource->location_id,
            ]))
            ->assertOk()
            ->json());
        $this->assertTrue($filtered->contains(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $mine->id));
        $this->assertFalse($filtered->contains(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $theirs->id));
    }

    public function test_create_page_does_not_prefill_start_and_end_times(): void
    {
        $employee = User::factory()->role('slt_employee')->create();

        $this->actingAs($employee)
            ->get(route('reservations.create'))
            ->assertOk()
            ->assertDontSee('value="09:00"', false)
            ->assertDontSee('value="10:00"', false);
    }

    public function test_slt_calendar_hides_cancelled_bookings_and_my_requests_have_actions(): void
    {
        $employee = User::factory()->role('slt_employee')->create();
        $resource = Resource::factory()->create(['status' => 'active', 'name_model' => 'Hall A']);
        $pending = $this->calendarBooking($employee, $resource, 'Pending hall');
        $cancelled = $this->calendarBooking($employee, $resource, 'Cancelled hall');
        $cancelled->update(['status' => ReservationStatus::CANCELLED->value]);

        $range = [
            'start' => now()->subDay()->toIso8601String(),
            'end' => now()->addMonths(2)->toIso8601String(),
        ];
        $events = collect($this->actingAs($employee)
            ->getJson(route('reservations.calendar.events', $range))
            ->assertOk()
            ->json());
        $this->assertTrue($events->contains(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $pending->id));
        $this->assertFalse($events->contains(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $cancelled->id));

        $this->actingAs($employee)
            ->get(route('reservations.mine'))
            ->assertOk()
            ->assertSee('Actions')
            ->assertSee('ti-eye', false)
            ->assertSee('ti-pencil', false)
            ->assertSee('ti-trash', false)
            ->assertSee(route('reservations.edit', $pending, false), false);

        $this->actingAs($employee)
            ->get(route('reservations.show', $pending))
            ->assertOk()
            ->assertSee('Back to My Normal Requests');

        $this->actingAs($employee)
            ->get(route('reservations.edit', $pending))
            ->assertOk()
            ->assertSee('Edit Normal Reservation')
            ->assertSee('Back to My Normal Requests');
    }

    public function test_slt_calendars_hide_reservations_before_today(): void
    {
        $employee = User::factory()->role('slt_employee')->create();
        $admin = User::factory()->role('admin')->create();
        $timezone = config('reservations.display_timezone', 'Asia/Colombo');
        $today = now($timezone)->startOfDay();
        $yesterday = $today->copy()->subDay();
        $tomorrow = $today->copy()->addDay();
        $resource = Resource::factory()->create(['status' => 'active', 'name_model' => 'Hall B']);

        $pastResource = $this->calendarBooking($employee, $resource, 'Yesterday lab', $yesterday);
        $futureResource = $this->calendarBooking($employee, $resource, 'Tomorrow lab', $tomorrow);

        $pastHostel = Reservation::factory()->create([
            'requester_id' => $employee->id,
            'type' => ReservationType::HOSTEL->value,
            'title' => 'Ended hostel stay',
            'reservation_date' => $yesterday->toDateString(),
            'status' => ReservationStatus::PENDING_APPROVAL->value,
        ]);
        HostelStayDetail::factory()->create([
            'reservation_id' => $pastHostel->id,
            'check_in_at' => $yesterday->copy()->setTime(14, 0),
            'check_out_at' => $yesterday->copy()->setTime(18, 0),
        ]);
        $ongoingHostel = Reservation::factory()->create([
            'requester_id' => $employee->id,
            'type' => ReservationType::HOSTEL->value,
            'title' => 'Ongoing hostel stay',
            'reservation_date' => $yesterday->toDateString(),
            'status' => ReservationStatus::PENDING_APPROVAL->value,
        ]);
        HostelStayDetail::factory()->create([
            'reservation_id' => $ongoingHostel->id,
            'check_in_at' => $yesterday->copy()->setTime(14, 0),
            'check_out_at' => $tomorrow->copy()->setTime(10, 0),
        ]);

        $pastCanteen = CanteenReservation::factory()->create([
            'requested_by_user_id' => $employee->id,
            'reservation_name' => 'Yesterday lunch',
            'reservation_date' => $yesterday->toDateString(),
            'status' => CanteenReservationStatus::PENDING->value,
        ]);
        $futureCanteen = CanteenReservation::factory()->create([
            'requested_by_user_id' => $employee->id,
            'reservation_name' => 'Tomorrow lunch',
            'reservation_date' => $tomorrow->toDateString(),
            'status' => CanteenReservationStatus::PENDING->value,
        ]);

        $range = [
            'start' => $yesterday->toIso8601String(),
            'end' => $today->copy()->addMonths(2)->toIso8601String(),
        ];

        $resourceEvents = collect($this->actingAs($employee)
            ->getJson(route('reservations.calendar.events', $range))
            ->assertOk()
            ->json());
        $this->assertFalse($resourceEvents->contains(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $pastResource->id));
        $this->assertTrue($resourceEvents->contains(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $futureResource->id));

        $adminEvents = collect($this->actingAs($admin)
            ->getJson(route('reservations.calendar.events', $range))
            ->assertOk()
            ->json());
        $this->assertTrue($adminEvents->contains(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $pastResource->id));

        $hostelEvents = collect($this->actingAs($employee)
            ->getJson(route('hostel.calendar.events', $range))
            ->assertOk()
            ->json());
        $this->assertFalse($hostelEvents->contains(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $pastHostel->id));
        $ongoing = $hostelEvents->first(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $ongoingHostel->id);
        $this->assertNotNull($ongoing);
        $this->assertTrue(Carbon::parse($ongoing['start'])->timezone($timezone)->startOfDay()->gte($today));

        $canteenEvents = collect($this->actingAs($employee)
            ->getJson(route('canteen.calendar.events', $range))
            ->assertOk()
            ->json());
        $this->assertFalse($canteenEvents->contains(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $pastCanteen->id));
        $this->assertTrue($canteenEvents->contains(fn ($event) => ($event['extendedProps']['reservationId'] ?? null) === $futureCanteen->id));
    }

    private function calendarBooking(User $requester, Resource $resource, string $title, ?Carbon $on = null): Reservation
    {
        $local = $on?->copy()->timezone('Asia/Colombo') ?? now('Asia/Colombo')->addDay();
        $start = $local->copy()->setTime(10, 0)->utc();
        $reservation = Reservation::factory()->create([
            'requester_id' => $requester->id,
            'created_by_user_id' => $requester->id,
            'location_id' => $resource->location_id,
            'title' => $title,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'reservation_date' => $local->toDateString(),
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
