<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NavigationAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_admin_can_open_brd_navigation_pages(): void
    {
        $admin = User::factory()->role('admin')->create();

        $this->actingAs($admin)->get(route('dashboard'))->assertOk();
        $this->actingAs($admin)->get(route('approvals.index'))->assertOk()->assertSee('Approvals');
        $this->actingAs($admin)->get(route('approvals.special'))->assertOk();
        $this->actingAs($admin)->get(route('hostel.index'))->assertOk()->assertSee('Hostel Reservations');
        $this->actingAs($admin)->get(route('hostel.create'))->assertOk();
        $this->actingAs($admin)->get(route('canteen.dashboard'))->assertOk();
        $this->actingAs($admin)->get(route('canteen.create'))->assertOk();
        $this->actingAs($admin)->get(route('canteen.index'))->assertOk();
        $this->actingAs($admin)->get(route('payments.lecture-fees'))->assertOk();
        $this->actingAs($admin)->get(route('payments.resources'))->assertOk();
        $this->actingAs($admin)->get(route('reports.index'))->assertOk();
    }

    public function test_canteen_role_can_view_canteen_pages_but_cannot_create(): void
    {
        $user = User::factory()->role('canteen')->create();

        $this->actingAs($user)->get(route('canteen.dashboard'))->assertOk();
        $this->actingAs($user)->get(route('canteen.index'))->assertOk();
        $this->actingAs($user)->get(route('canteen.create'))->assertForbidden();
        $this->actingAs($user)->get(route('resources.create'))->assertForbidden();
        $this->actingAs($user)->get(route('hostel.create'))->assertForbidden();
    }

    public function test_nebula_sms_user_only_reaches_view_only_reservation_pages(): void
    {
        $user = User::factory()->role('nebula_sms_user')->create();

        $this->actingAs($user)->get(route('dashboard'))->assertOk();
        $this->actingAs($user)->get(route('reservations.calendar'))->assertOk();
        $this->actingAs($user)->get(route('reservations.index'))->assertOk();
        $this->actingAs($user)->get(route('reservations.create'))->assertForbidden();
        $this->actingAs($user)->get(route('create.user'))->assertForbidden();
        $this->actingAs($user)->get(route('canteen.dashboard'))->assertForbidden();
        $this->actingAs($user)->get(route('payments.lecture-fees'))->assertForbidden();
        $this->actingAs($user)->get(route('reports.index'))->assertForbidden();
        $this->actingAs($user)->get(route('hostel.index'))->assertForbidden();
    }

    public function test_resource_owner_can_open_approvals_and_special_approvals(): void
    {
        $user = User::factory()->role('resource_owner')->create();

        $this->actingAs($user)->get(route('approvals.index'))->assertOk();
        $this->actingAs($user)->get(route('approvals.special'))->assertOk();
        $this->actingAs($user)->get(route('resources.create'))->assertOk();
    }

    public function test_hostel_manager_can_view_hostel_list_and_create(): void
    {
        $user = User::factory()->role('hostel_manager')->create();

        $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
        $calendar = strpos($html, 'hide-menu">Reservation Calendar');
        $hostel = strpos($html, 'nav-small-cap-text">HOSTEL');
        $approvals = strpos($html, 'nav-small-cap-text">APPROVALS');
        $special = strpos($html, 'hide-menu">Special Approvals');
        $this->assertNotFalse($calendar);
        $this->assertNotFalse($hostel);
        $this->assertNotFalse($approvals);
        $this->assertNotFalse($special);
        $this->assertLessThan($hostel, $calendar);
        $this->assertLessThan($approvals, $hostel);
        $this->assertLessThan($special, $approvals);

        $this->actingAs($user)->get(route('hostel.index'))->assertOk();
        $this->actingAs($user)->get(route('hostel.create'))->assertOk();
        $this->actingAs($user)->get(route('reservations.calendar'))->assertOk();
        $this->actingAs($user)->get(route('approvals.special'))->assertOk();
        $this->actingAs($user)->get(route('approvals.index'))->assertForbidden();
    }

    public function test_management_can_open_reports_and_payments_only(): void
    {
        $user = User::factory()->role('management')->create();

        $this->actingAs($user)->get(route('reports.index'))->assertOk();
        $this->actingAs($user)->get(route('payments.resources'))->assertOk();
        $this->actingAs($user)->get(route('user.management'))->assertForbidden();
        $this->actingAs($user)->get(route('canteen.create'))->assertForbidden();
    }

    public function test_admin_dashboard_sidebar_lists_brd_modules(): void
    {
        $admin = User::factory()->role('admin')->create();

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Create User')
            ->assertSee('User Management')
            ->assertSee('Reservation Calendar')
            ->assertSee('Create Reservations')
            ->assertSee('Existing Reservations')
            ->assertSee('Create Resources')
            ->assertSee('Existing Resources')
            ->assertSee('Resource Calendar')
            ->assertSee('Approvals')
            ->assertSee('Special Approvals')
            ->assertSee('Hostel Reservations')
            ->assertSee('Create Hostel Reservation')
            ->assertSee('Canteen Dashboard')
            ->assertSee('Create Canteen Reservation')
            ->assertSee('Existing Canteen Reservations')
            ->assertSee('Lecture Fees')
            ->assertSee('Resource Payments')
            ->assertSee('Resource Rates')
            ->assertSee('Reports & Analytics', false)
            ->assertDontSee('hide-menu">Maintenance', false);
    }

    public function test_slt_employee_sidebar_hides_staff_lists_and_shows_request_shortcuts(): void
    {
        $user = User::factory()->role('slt_employee')->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('hide-menu">Dashboard', false)
            ->assertDontSee('Reservation Calendar')
            ->assertDontSee('Create Reservations')
            ->assertDontSee('Create Hostel Reservation')
            ->assertDontSee('Create Canteen Reservation')
            ->assertDontSee('My Requests')
            ->assertDontSee('Existing Reservations')
            ->assertDontSee('Hostel Reservations')
            ->assertDontSee('Canteen Dashboard')
            ->assertDontSee('Existing Canteen Reservations');

        $this->actingAs($user)
            ->get(route('hostel.home'))
            ->assertOk()
            ->assertSee('HOSTEL RESERVATION')
            ->assertSee('Reservation Calendar')
            ->assertSee('Create Reservation')
            ->assertSee('My Requests')
            ->assertDontSee('Create Canteen Reservation')
            ->assertDontSee('Existing Reservations');
    }

    public function test_canteen_sidebar_does_not_show_create_canteen_reservation(): void
    {
        $user = User::factory()->role('canteen')->create();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Canteen Dashboard')
            ->assertSee('Existing Canteen Reservations')
            ->assertDontSee('Create Canteen Reservation')
            ->assertDontSee('Create Resources');
    }
}
