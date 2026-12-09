<?php

namespace Tests\Feature;

use App\Enums\ReservationStatus;
use App\Enums\ReservationType;
use App\Models\HostelStayDetail;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Resource;
use App\Models\ResourceCategory;
use App\Models\ResourcePaymentInvoice;
use App\Models\ResourceType;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_reports_page_and_feed_load_with_redesigned_analytics_structure(): void
    {
        $admin = User::factory()->role('admin')->create();

        $this->actingAs($admin)
            ->get(route('reports.index'))
            ->assertOk()
            ->assertSee('Reports &amp; Analysis', false)
            ->assertSee('Resource Usage Breakdown')
            ->assertDontSee('Review need or reallocate space')
            ->assertSee('rpt-filter-form');

        $this->actingAs($admin)
            ->getJson(route('reports.feed'))
            ->assertOk()
            ->assertJsonPath('has_filters', false)
            ->assertJsonStructure([
                'filters' => ['from_date', 'to_date', 'usage_filter'],
                'html',
                'charts' => ['trend', 'category', 'locations', 'top_resources', 'revenue', 'canteen_trend'],
                'export' => ['utilization', 'reservations', 'invoices', 'lecturers', 'hostel', 'canteen'],
                'data' => ['summary', 'period', 'utilization_pager', 'reservation_pager', 'occupancy_heatmap', 'financial', 'hostel', 'canteen'],
            ]);
    }

    public function test_reports_feed_filters_without_leaving_json_endpoint(): void
    {
        $admin = User::factory()->role('admin')->create();
        $resource = Resource::factory()->create(['status' => 'active', 'name_model' => 'Hall A']);
        $date = now('Asia/Colombo')->toDateString();

        $reservation = Reservation::factory()->create([
            'requester_id' => $admin->id,
            'created_by_user_id' => $admin->id,
            'status' => ReservationStatus::PENDING_APPROVAL->value,
            'purpose' => 'Unique filter purpose 88',
            'reservation_date' => $date,
        ]);
        ReservationItem::factory()->create([
            'reservation_id' => $reservation->id,
            'resource_id' => $resource->id,
            'resource_name_snapshot' => 'Hall A',
        ]);

        $payload = $this->actingAs($admin)
            ->getJson(route('reports.feed', [
                'from_date' => $date,
                'to_date' => $date,
                'search' => 'Unique filter purpose 88',
            ]))
            ->assertOk()
            ->assertJsonPath('has_filters', true)
            ->json();

        $this->assertStringContainsString('Unique filter purpose 88', $payload['html']);
        $this->assertSame(1, $payload['data']['summary']['total_reservations']);
        $this->assertStringContainsString('search=Unique', $payload['export']['reservations']);
    }

    public function test_confirmed_hours_exclude_cancelled_bookings_and_sort_most_used_first(): void
    {
        $admin = User::factory()->role('admin')->create();
        $hallA = Resource::factory()->create(['status' => 'active', 'name_model' => 'Alpha Unused Hall']);
        $hallB = Resource::factory()->create(['status' => 'active', 'name_model' => 'Zeta Active Hall']);
        $date = now('Asia/Colombo')->toDateString();

        $approved = Reservation::factory()->create([
            'requester_id' => $admin->id,
            'created_by_user_id' => $admin->id,
            'location_id' => $hallB->location_id,
            'status' => ReservationStatus::APPROVED->value,
            'reservation_date' => $date,
            'start_time' => '09:00:00',
            'end_time' => '13:00:00',
        ]);
        ReservationItem::factory()->create([
            'reservation_id' => $approved->id,
            'resource_id' => $hallB->id,
            'resource_name_snapshot' => $hallB->name_model,
            'starts_at' => Carbon::parse($date.' 09:00:00', 'Asia/Colombo')->utc(),
            'ends_at' => Carbon::parse($date.' 13:00:00', 'Asia/Colombo')->utc(),
        ]);

        $cancelled = Reservation::factory()->create([
            'requester_id' => $admin->id,
            'created_by_user_id' => $admin->id,
            'location_id' => $hallA->location_id,
            'status' => ReservationStatus::CANCELLED->value,
            'reservation_date' => $date,
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
        ]);
        ReservationItem::factory()->create([
            'reservation_id' => $cancelled->id,
            'resource_id' => $hallA->id,
            'resource_name_snapshot' => $hallA->name_model,
            'starts_at' => Carbon::parse($date.' 09:00:00', 'Asia/Colombo')->utc(),
            'ends_at' => Carbon::parse($date.' 17:00:00', 'Asia/Colombo')->utc(),
        ]);

        $payload = $this->actingAs($admin)
            ->getJson(route('reports.feed', ['from_date' => $date, 'to_date' => $date]))
            ->assertOk()
            ->json();

        // Only the 4h approved booking counts, not the 8h cancelled one
        $this->assertEquals(4.0, $payload['data']['summary']['total_hours_booked']);
        // Most-used resource comes first despite alphabetical order
        $this->assertSame('Zeta Active Hall', $payload['data']['resource_utilization'][0]['name']);
        $this->assertEquals(4.0, $payload['data']['resource_utilization'][0]['booked_hours']);
        $this->assertSame('Unused', $payload['data']['resource_utilization'][1]['usage_label']);

        // Usage filter pills narrow the table cleanly
        $usedOnly = $this->actingAs($admin)
            ->getJson(route('reports.feed', ['from_date' => $date, 'to_date' => $date, 'usage_filter' => 'used']))
            ->assertOk()
            ->json();
        $this->assertCount(1, $usedOnly['data']['resource_utilization']);
        $this->assertSame('Zeta Active Hall', $usedOnly['data']['resource_utilization'][0]['name']);
    }

    public function test_resource_matrix_paginates(): void
    {
        $admin = User::factory()->role('admin')->create();
        Resource::factory()->count(12)->create(['status' => 'active']);

        $first = $this->actingAs($admin)
            ->getJson(route('reports.feed'))
            ->assertOk()
            ->json();

        $this->assertCount(10, $first['data']['resource_utilization']);
        $this->assertSame(12, $first['data']['utilization_pager']['total']);
        $this->assertSame(2, $first['data']['utilization_pager']['last']);

        $second = $this->actingAs($admin)
            ->getJson(route('reports.feed', ['util_page' => 2]))
            ->assertOk()
            ->json();

        $this->assertCount(2, $second['data']['resource_utilization']);
        $this->assertSame(11, $second['data']['utilization_pager']['from']);
    }

    public function test_finance_includes_resource_invoices_and_exports_csv(): void
    {
        $admin = User::factory()->role('admin')->create();
        $date = now('Asia/Colombo')->toDateString();

        $resPaid = Reservation::factory()->create([
            'requester_id' => $admin->id,
            'created_by_user_id' => $admin->id,
            'status' => ReservationStatus::APPROVED->value,
            'reservation_date' => $date,
        ]);
        $resUnpaid = Reservation::factory()->create([
            'requester_id' => $admin->id,
            'created_by_user_id' => $admin->id,
            'status' => ReservationStatus::APPROVED->value,
            'reservation_date' => $date,
        ]);

        ResourcePaymentInvoice::create([
            'reservation_id' => $resPaid->id,
            'invoice_number' => 'INV-2026-0001',
            'status' => 'paid',
            'fee_breakdown' => ['total' => 15000.00],
            'issued_at' => now('Asia/Colombo'),
            'paid_at' => now('Asia/Colombo'),
            'payment_method' => 'bank_transfer',
        ]);
        ResourcePaymentInvoice::create([
            'reservation_id' => $resUnpaid->id,
            'invoice_number' => 'INV-2026-0002',
            'status' => 'unpaid',
            'fee_breakdown' => ['total' => 5000.00],
            'issued_at' => now('Asia/Colombo'),
        ]);

        $payload = $this->actingAs($admin)
            ->getJson(route('reports.feed', ['from_date' => $date, 'to_date' => $date]))
            ->assertOk()
            ->json();

        $this->assertEquals(20000.0, $payload['data']['financial']['invoices']['total_invoiced_lkr']);
        $this->assertEquals(15000.0, $payload['data']['financial']['invoices']['paid_lkr']);
        $this->assertEquals(5000.0, $payload['data']['financial']['invoices']['unpaid_lkr']);
        $this->assertEquals(75.0, $payload['data']['financial']['invoices']['collection_rate']);

        $csv = $this->actingAs($admin)
            ->get(route('reports.export', [
                'export_type' => 'invoices',
                'from_date' => $date,
                'to_date' => $date,
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->streamedContent();

        $this->assertStringContainsString('INV-2026-0001', $csv);
        $this->assertStringContainsString('INV-2026-0002', $csv);
    }

    public function test_export_reservation_log_includes_matching_rows(): void
    {
        $admin = User::factory()->role('admin')->create();
        $date = now('Asia/Colombo')->toDateString();
        Reservation::factory()->create([
            'requester_id' => $admin->id,
            'created_by_user_id' => $admin->id,
            'status' => ReservationStatus::APPROVED->value,
            'purpose' => 'Export me 42',
            'reference' => 'RRS-2026-EXP001',
            'reservation_date' => $date,
        ]);

        $csv = $this->actingAs($admin)
            ->get(route('reports.export', [
                'export_type' => 'reservations',
                'from_date' => $date,
                'to_date' => $date,
            ]))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8')
            ->streamedContent();

        $this->assertStringContainsString('RRS-2026-EXP001', $csv);
        $this->assertStringContainsString('Export me 42', $csv);
    }

    public function test_hostel_stays_do_not_inflate_resource_hours_and_include_check_times(): void
    {
        $admin = User::factory()->role('admin')->create();
        $tz = 'Asia/Colombo';
        $date = now($tz)->toDateString();
        $hall = Resource::factory()->create(['status' => 'active', 'name_model' => 'Board Room']);
        $hostelCategory = ResourceCategory::factory()->create(['name' => config('hostel.category_name')]);
        $hostelType = ResourceType::factory()->create(['resource_category_id' => $hostelCategory->id]);
        $hostelRoom = Resource::factory()->create([
            'status' => 'active',
            'name_model' => 'Welisara Hostel Block',
            'resource_type_id' => $hostelType->id,
        ]);

        $hallBooking = Reservation::factory()->create([
            'requester_id' => $admin->id,
            'created_by_user_id' => $admin->id,
            'location_id' => $hall->location_id,
            'status' => ReservationStatus::APPROVED->value,
            'reservation_date' => $date,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);
        ReservationItem::factory()->create([
            'reservation_id' => $hallBooking->id,
            'resource_id' => $hall->id,
            'resource_name_snapshot' => $hall->name_model,
            'starts_at' => Carbon::parse($date.' 09:00:00', $tz)->utc(),
            'ends_at' => Carbon::parse($date.' 11:00:00', $tz)->utc(),
        ]);

        $checkIn = Carbon::parse($date.' 14:00:00', $tz)->utc();
        $checkOut = Carbon::parse($date.' 10:30:00', $tz)->addDay()->utc();
        $hostelStay = Reservation::factory()->create([
            'requester_id' => $admin->id,
            'created_by_user_id' => $admin->id,
            'location_id' => $hostelRoom->location_id,
            'type' => ReservationType::HOSTEL->value,
            'status' => ReservationStatus::APPROVED->value,
            'reservation_date' => $date,
            'start_time' => '14:00:00',
            'end_time' => '10:30:00',
            'reference' => 'HST-2026-REP001',
        ]);
        ReservationItem::factory()->create([
            'reservation_id' => $hostelStay->id,
            'resource_id' => $hostelRoom->id,
            'resource_name_snapshot' => $hostelRoom->name_model,
            'starts_at' => $checkIn,
            'ends_at' => $checkOut,
        ]);
        HostelStayDetail::factory()->create([
            'reservation_id' => $hostelStay->id,
            'guest_name' => 'Report Guest',
            'check_in_at' => $checkIn,
            'check_out_at' => $checkOut,
        ]);

        $payload = $this->actingAs($admin)
            ->getJson(route('reports.feed', ['from_date' => $date, 'to_date' => $date]))
            ->assertOk()
            ->json();

        $this->assertEquals(2.0, $payload['data']['summary']['total_hours_booked']);
        $this->assertFalse(collect($payload['data']['resource_utilization'])->contains(
            fn (array $row) => $row['name'] === 'Welisara Hostel Block'
        ));
        $this->assertStringContainsString('14:00', $payload['html']);
        $this->assertStringContainsString('10:30', $payload['html']);
    }
}
