<?php

namespace Tests\Feature;

use App\Enums\CanteenReservationStatus;
use App\Enums\ReservationStatus;
use App\Enums\ReservationType;
use App\Models\CanteenReservation;
use App\Models\HostelStayDetail;
use App\Models\Reservation;
use App\Models\User;
use App\Services\DashboardService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RoleDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_each_role_sees_its_own_dashboard_title_without_placeholders(): void
    {
        $titles = [
            'developer' => 'Developer Dashboard',
            'super_admin' => 'Super Admin Dashboard',
            'admin' => 'Admin Dashboard',
            'coordinator' => 'Coordinator Dashboard',
            'resource_owner' => 'Resource Owner Dashboard',
            'slt_employee' => 'Resource Reservation System',
            'nebula_sms_user' => 'Nebula SMS User Dashboard',
            'management' => 'Management Dashboard',
            'canteen' => 'Canteen Dashboard',
            'hostel_manager' => 'Hostel Manager Dashboard',
        ];

        foreach ($titles as $slug => $title) {
            $user = User::factory()->role($slug)->create();

            $this->actingAs($user)
                ->get(route('dashboard'))
                ->assertOk()
                ->assertSee($title)
                ->assertDontSee('Placeholder. This widget will be connected in a later module.');
        }
    }

    public function test_developer_dashboard_shows_live_platform_metrics(): void
    {
        $developer = User::factory()->role('developer')->create();
        User::factory()->role('admin')->create();
        Reservation::factory()->create(['title' => 'Platform lab booking']);

        $this->actingAs($developer)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Active users')
            ->assertSee('Exceptions')
            ->assertSee('Users by role')
            ->assertSee('Platform lab booking')
            ->assertSee('User management');
    }

    public function test_employee_dashboard_shows_reservation_hub_cards(): void
    {
        $employee = User::factory()->role('slt_employee')->create();
        $other = User::factory()->role('admin')->create();

        Reservation::factory()->create([
            'requester_id' => $employee->id,
            'created_by_user_id' => $employee->id,
            'title' => 'My projector booking',
            'status' => ReservationStatus::PENDING_APPROVAL->value,
        ]);

        Reservation::factory()->create([
            'requester_id' => $other->id,
            'created_by_user_id' => $other->id,
            'title' => 'Secret other booking',
        ]);

        $this->actingAs($employee)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Resource Reservation System')
            ->assertSee('Normal Reservation')
            ->assertSee('Hostel Reservation')
            ->assertSee('Canteen Reservation')
            ->assertSee(route('reservations.home', absolute: false))
            ->assertSee(route('hostel.home', absolute: false))
            ->assertSee(route('canteen.home', absolute: false))
            ->assertDontSee('Secret other booking')
            ->assertDontSee('Create Hostel Reservation');
    }

    public function test_sms_user_dashboard_is_view_only(): void
    {
        $user = User::factory()->role('nebula_sms_user')->create();

        Reservation::factory()->create([
            'requester_id' => $user->id,
            'created_by_user_id' => $user->id,
            'title' => 'Classroom observation',
            'status' => ReservationStatus::CONFIRMED->value,
            'reservation_date' => now()->addDay()->toDateString(),
        ]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Classroom observation')
            ->assertSee('My schedule')
            ->assertDontSee('New reservation');
    }

    public function test_hostel_manager_dashboard_uses_hostel_metrics(): void
    {
        $manager = User::factory()->role('hostel_manager')->create();

        Reservation::factory()->create([
            'type' => ReservationType::HOSTEL->value,
            'title' => 'Guest wing stay',
            'status' => ReservationStatus::PENDING_APPROVAL->value,
        ]);

        $this->actingAs($manager)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Beds ready')
            ->assertSee('Check-ins today')
            ->assertSee('Guest wing stay')
            ->assertSee('Hostel bookings')
            ->assertSee('Special approvals')
            ->assertSee('Create hostel reservation')
            ->assertSee('Today\'s guest list (PDF)')
            ->assertSee('Guest list PDF')
            ->assertDontSee('New reservation');
    }

    public function test_hostel_manager_check_ins_today_counts_colombo_arrivals_only(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Colombo'));
        $manager = User::factory()->role('hostel_manager')->create();
        $tz = 'Asia/Colombo';

        $arrivesToday = Reservation::factory()->create([
            'type' => ReservationType::HOSTEL->value,
            'status' => ReservationStatus::APPROVED->value,
            'title' => 'Arrives today',
        ]);
        HostelStayDetail::factory()->create([
            'reservation_id' => $arrivesToday->id,
            'check_in_at' => Carbon::parse('2026-12-01 14:00:00', $tz)->utc(),
            'check_out_at' => Carbon::parse('2026-12-03 10:30:00', $tz)->utc(),
        ]);

        $arrivesTomorrowUtcLooksLikeToday = Reservation::factory()->create([
            'type' => ReservationType::HOSTEL->value,
            'status' => ReservationStatus::APPROVED->value,
            'title' => 'Arrives tomorrow morning',
        ]);
        HostelStayDetail::factory()->create([
            'reservation_id' => $arrivesTomorrowUtcLooksLikeToday->id,
            'check_in_at' => Carbon::parse('2026-12-02 00:30:00', $tz)->utc(),
            'check_out_at' => Carbon::parse('2026-12-04 10:30:00', $tz)->utc(),
        ]);

        $pendingToday = Reservation::factory()->create([
            'type' => ReservationType::HOSTEL->value,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'title' => 'Pending arrival today',
        ]);
        HostelStayDetail::factory()->create([
            'reservation_id' => $pendingToday->id,
            'check_in_at' => Carbon::parse('2026-12-01 09:00:00', $tz)->utc(),
            'check_out_at' => Carbon::parse('2026-12-02 10:30:00', $tz)->utc(),
        ]);

        $kpis = app(DashboardService::class)->for($manager)['kpis'];
        $checkIns = collect($kpis)->firstWhere('label', 'Check-ins today');

        $this->assertSame(1, $checkIns['value']);
    }

    public function test_canteen_dashboard_shows_order_volume(): void
    {
        $user = User::factory()->role('canteen')->create();

        CanteenReservation::factory()->create([
            'reservation_name' => 'Batch 12 lunch',
            'reservation_date' => now()->toDateString(),
            'number_of_orders' => 40,
            'status' => CanteenReservationStatus::PENDING->value,
        ]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Expected today')
            ->assertSee('Batch 12 lunch')
            ->assertSee('Existing orders')
            ->assertDontSee('New order');
    }

    public function test_canteen_status_chart_counts_confirmed_orders_as_approved(): void
    {
        $user = User::factory()->role('canteen')->create();

        CanteenReservation::factory()->create(['status' => CanteenReservationStatus::APPROVED->value]);
        CanteenReservation::factory()->create(['status' => CanteenReservationStatus::CONFIRMED->value]);

        $response = $this->actingAs($user)->get(route('dashboard'))->assertOk();

        preg_match('/id="rd-dash-data"[^>]*>(.*?)<\/script>/s', $response->getContent(), $matches);
        $breakdown = collect(json_decode($matches[1] ?? '[]', true)['breakdown'] ?? []);
        $approved = $breakdown->where('label', 'Approved');

        $this->assertCount(1, $approved);
        $this->assertSame(2, $approved->first()['value']);
    }

    public function test_admin_dashboard_links_to_daily_operations(): void
    {
        $admin = User::factory()->role('admin')->create();

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Pending approvals')
            ->assertSee('Create reservation')
            ->assertSee('Available resources');
    }

    public function test_header_greeting_uses_sri_lanka_time_of_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-20 16:14:00', 'Asia/Colombo'));
        $admin = User::factory()->role('admin')->create(['name' => 'Admin User']);

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Good evening', false)
            ->assertSee('Admin User')
            ->assertDontSee('Good afternoon', false);

        Carbon::setTestNow();
    }
}
