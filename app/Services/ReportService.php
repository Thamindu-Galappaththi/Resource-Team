<?php

namespace App\Services;

use App\Enums\CanteenReservationStatus;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\ReservationType;
use App\Models\BookingLockDay;
use App\Models\CanteenReservation;
use App\Models\HostelStayDetail;
use App\Models\LecturerPayable;
use App\Models\LectureSession;
use App\Models\Location;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Resource;
use App\Models\ResourceCategory;
use App\Models\ResourcePaymentInvoice;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ReportService
{
    /** Statuses representing confirmed/active bookings that actually occupy resources. */
    public const CONFIRMED_STATUSES = [
        ReservationStatus::APPROVED->value,
        ReservationStatus::CONFIRMED->value,
        ReservationStatus::IN_PROGRESS->value,
        ReservationStatus::COMPLETED->value,
    ];

    /** Statuses still waiting on workflow action. */
    public const PENDING_STATUSES = [
        ReservationStatus::PENDING_APPROVAL->value,
        ReservationStatus::CHANGES_REQUESTED->value,
    ];

    /** Statuses representing bookings that did not proceed. */
    public const INACTIVE_STATUSES = [
        ReservationStatus::CANCELLED->value,
        ReservationStatus::REJECTED->value,
        ReservationStatus::EXPIRED->value,
    ];

    public function __construct(private readonly HostelBedCapacity $bedCapacity) {}

    public function getReportData(array $filters): array
    {
        $timezone = config('reservations.display_timezone', 'Asia/Colombo');
        $now = now($timezone);

        $fromDate = ! empty($filters['from_date'])
            ? Carbon::parse($filters['from_date'], $timezone)->startOfDay()
            : $now->copy()->subDays(29)->startOfDay();

        $toDate = ! empty($filters['to_date'])
            ? Carbon::parse($filters['to_date'], $timezone)->endOfDay()
            : $now->copy()->endOfDay();

        if ($fromDate->gt($toDate)) {
            [$fromDate, $toDate] = [$toDate->copy()->startOfDay(), $fromDate->copy()->endOfDay()];
        }

        $locationId = ! empty($filters['location_id']) ? (int) $filters['location_id'] : null;
        $categoryId = ! empty($filters['resource_category_id']) ? (int) $filters['resource_category_id'] : null;
        $status = ! empty($filters['status']) ? (string) $filters['status'] : null;
        $search = ! empty($filters['search']) ? trim((string) $filters['search']) : null;
        $usageFilter = ! empty($filters['usage_filter']) ? (string) $filters['usage_filter'] : 'all';
        if (! in_array($usageFilter, ['all', 'used', 'unused', 'maintenance'], true)) {
            $usageFilter = 'all';
        }

        $daysInPeriod = max(1, (int) round(
            $fromDate->copy()->startOfDay()->diffInDays($toDate->copy()->startOfDay())
        ) + 1);
        $workingDays = $this->countWorkingDays($fromDate, $toDate);

        // Previous period of identical calendar length for trend deltas
        $prevTo = $fromDate->copy()->subDay()->endOfDay();
        $prevFrom = $fromDate->copy()->subDays($daysInPeriod)->startOfDay();

        $selectedLocationName = $locationId
            ? Location::query()->whereKey($locationId)->value('name')
            : null;

        // Filtered reservation query (applies all reservation-level filters)
        $rq = $this->reservationQuery($fromDate, $toDate, $locationId, $categoryId, $status, $search);

        // Summary counts
        $allReservations = (clone $rq)
            ->with(['requester', 'location', 'hostelStay'])
            ->orderByDesc('reservation_date')
            ->orderByDesc('start_time')
            ->get();

        $total = $allReservations->count();
        $approved = $allReservations->whereIn('status', self::CONFIRMED_STATUSES)->count();
        $pending = $allReservations->whereIn('status', self::PENDING_STATUSES)->count();
        $cancelled = $allReservations->whereIn('status', self::INACTIVE_STATUSES)->count();
        $specialApprovalCount = $allReservations->where('special_approval', true)->count();

        // Approval rate among decided submissions (approved + rejected + cancelled) or total if non-zero
        $decided = $approved + $cancelled;
        $approvalRate = $decided > 0
            ? round(($approved / $decided) * 100, 1)
            : ($total > 0 ? round(($approved / $total) * 100, 1) : 0.0);

        // Confirmed booked hours (strictly excluding cancelled/rejected/expired/draft unless user explicitly filtered by that status)
        $confirmedItems = $this->reservationItemsQuery($fromDate, $toDate, $locationId, $categoryId, $status, $search)
            ->when(! $status, fn (Builder $q) => $q->whereHas('reservation', fn (Builder $rqInner) => $rqInner->whereIn('status', self::CONFIRMED_STATUSES)))
            ->where('status', '!=', ReservationItemStatus::CANCELLED->value)
            ->get();

        $totalMinutes = $confirmedItems->sum(fn (ReservationItem $item) => $this->clampedMinutes($item, $fromDate, $toDate, $timezone));
        $totalHrsBooked = round($totalMinutes / 60, 1);

        $activeResources = Resource::query()
            ->where('status', 'active')
            ->when($locationId, fn (Builder $q) => $q->where('location_id', $locationId))
            ->when($categoryId, fn (Builder $q) => $q->whereHas('type', fn (Builder $tq) => $tq->where('resource_category_id', $categoryId)))
            ->tap(fn (Builder $q) => $this->excludeHostelResources($q))
            ->count();

        $maintenanceResources = Resource::query()
            ->where('status', 'under_maintenance')
            ->when($locationId, fn (Builder $q) => $q->where('location_id', $locationId))
            ->when($categoryId, fn (Builder $q) => $q->whereHas('type', fn (Builder $tq) => $tq->where('resource_category_id', $categoryId)))
            ->tap(fn (Builder $q) => $this->excludeHostelResources($q))
            ->count();

        $totalCapacityHours = max(1, $activeResources * $workingDays * 8);
        $overallUtilization = $activeResources > 0
            ? min(100, round(($totalHrsBooked / $totalCapacityHours) * 100, 1))
            : 0.0;

        // Previous-period baseline for Overview KPI deltas
        $prevReservations = $this->reservationQuery($prevFrom, $prevTo, $locationId, $categoryId, $status, $search)
            ->get(['id', 'status']);
        $prevApproved = $prevReservations->whereIn('status', self::CONFIRMED_STATUSES)->count();
        $prevCancelled = $prevReservations->whereIn('status', self::INACTIVE_STATUSES)->count();
        $prevDecided = $prevApproved + $prevCancelled;
        $prevApprovalRate = $prevDecided > 0 ? round(($prevApproved / $prevDecided) * 100, 1) : 0.0;

        $prevItems = $this->reservationItemsQuery($prevFrom, $prevTo, $locationId, $categoryId, $status, $search)
            ->when(! $status, fn (Builder $q) => $q->whereHas('reservation', fn (Builder $rqInner) => $rqInner->whereIn('status', self::CONFIRMED_STATUSES)))
            ->where('status', '!=', ReservationItemStatus::CANCELLED->value)
            ->get();
        $prevHrsBooked = round($prevItems->sum(fn (ReservationItem $item) => $this->clampedMinutes($item, $prevFrom, $prevTo, $timezone)) / 60, 1);

        // Domain modules
        $allResourceUtilization = $this->buildResourceUtilization($fromDate, $toDate, $locationId, $categoryId, $workingDays, $timezone);
        $usageCounts = [
            'all' => $allResourceUtilization->count(),
            'used' => $allResourceUtilization->where('total_bookings', '>', 0)->where('status', '!=', 'under_maintenance')->count(),
            'unused' => $allResourceUtilization->where('total_bookings', 0)->where('status', '!=', 'under_maintenance')->count(),
            'maintenance' => $allResourceUtilization->where('status', 'under_maintenance')->count(),
        ];

        $filteredResourceUtilization = match ($usageFilter) {
            'used' => $allResourceUtilization->filter(fn (array $r) => $r['total_bookings'] > 0 && $r['status'] !== 'under_maintenance')->values(),
            'unused' => $allResourceUtilization->filter(fn (array $r) => $r['total_bookings'] === 0 && $r['status'] !== 'under_maintenance')->values(),
            'maintenance' => $allResourceUtilization->filter(fn (array $r) => $r['status'] === 'under_maintenance')->values(),
            default => $allResourceUtilization,
        };

        $topResources = $allResourceUtilization
            ->filter(fn (array $r) => $r['booked_hours'] > 0)
            ->take(10)
            ->values();

        $campusComparison = $this->buildLocationSummary($fromDate, $toDate, $locationId, $categoryId, $workingDays, $timezone);
        $occupancyHeatmap = $this->buildOccupancyHeatmap($fromDate, $toDate, $locationId, $categoryId, $timezone);
        $approvalHealth = $this->buildApprovalHealth($allReservations);
        $bookingTrend = $this->buildBookingTrend($allReservations, $fromDate, $toDate);
        $categoryBreakdown = $this->buildCategoryBreakdown($fromDate, $toDate, $locationId, $status);
        $bookingAnalytics = $this->buildBookingAnalytics($allReservations);
        $financial = $this->buildFinancial($fromDate, $toDate, $prevFrom, $prevTo, $locationId, $selectedLocationName, $categoryId);
        $hostel = $this->buildHostel($fromDate, $toDate, $locationId, $timezone);
        $canteen = $this->buildCanteen($fromDate, $toDate, $locationId);

        // Operational attention flags (strictly factual, no prescriptive guesses)
        $attentionItems = $this->buildAttentionItems(
            $approvalHealth,
            $financial,
            $canteen,
            $maintenanceResources
        );

        return [
            'filters' => [
                'from_date' => $fromDate->toDateString(),
                'to_date' => $toDate->toDateString(),
                'location_id' => $locationId,
                'resource_category_id' => $categoryId,
                'status' => $status,
                'search' => $search,
                'usage_filter' => $usageFilter,
            ],
            'period' => [
                'days_count' => $daysInPeriod,
                'working_days' => $workingDays,
                'prev_from_date' => $prevFrom->toDateString(),
                'prev_to_date' => $prevTo->toDateString(),
            ],
            'summary' => [
                'total_reservations' => $total,
                'approved_count' => $approved,
                'pending_count' => $pending,
                'cancelled_count' => $cancelled,
                'special_approval_count' => $specialApprovalCount,
                'approval_rate' => $approvalRate,
                'total_hours_booked' => $totalHrsBooked,
                'active_resources_count' => $activeResources,
                'maintenance_resources_count' => $maintenanceResources,
                'utilization_rate' => $overallUtilization,
                'days_count' => $daysInPeriod,
                'working_days' => $workingDays,
                'deltas' => [
                    'bookings' => $this->percentDelta($approved, $prevApproved),
                    'hours' => $this->percentDelta($totalHrsBooked, $prevHrsBooked),
                    'approval_rate' => round($approvalRate - $prevApprovalRate, 1),
                    'revenue' => $this->percentDelta(
                        $financial['invoices']['paid_lkr'],
                        $financial['invoices']['prev_paid_lkr']
                    ),
                    'payables' => $this->percentDelta(
                        $financial['lecturers']['total_payable_lkr'],
                        $financial['lecturers']['prev_total_payable_lkr']
                    ),
                ],
            ],
            'attention_items' => $attentionItems,
            // Location & Overview charts
            'campus_comparison' => $campusComparison,
            'location_chart' => [
                'labels' => array_column($campusComparison, 'name'),
                'bookings' => array_column($campusComparison, 'bookings_count'),
                'hours' => array_column($campusComparison, 'hours_booked'),
            ],
            // Tab 2 – Resource Usage
            'resource_utilization' => $filteredResourceUtilization,
            'usage_counts' => $usageCounts,
            'top_resources_chart' => [
                'labels' => $topResources->map(fn (array $r) => $r['name'].' ('.$r['location'].')')->all(),
                'hours' => $topResources->pluck('booked_hours')->all(),
                'bookings' => $topResources->pluck('total_bookings')->all(),
            ],
            'occupancy_heatmap' => $occupancyHeatmap,
            // Tab 3 – Bookings & Approvals
            'reservations' => $allReservations,
            'approval_health' => $approvalHealth,
            'booking_trend' => $bookingTrend,
            'category_breakdown' => $categoryBreakdown,
            'booking_analytics' => $bookingAnalytics,
            // Tab 4 – Finance (Invoices + Lecturer Payables)
            'financial' => $financial,
            // Tab 5 – Hostel
            'hostel' => $hostel,
            // Tab 6 – Canteen
            'canteen' => $canteen,
        ];
    }

    // -----------------------------------------------------------------------
    // SHARED QUERY HELPERS
    // -----------------------------------------------------------------------

    private function reservationQuery(
        Carbon $from,
        Carbon $to,
        ?int $locationId,
        ?int $categoryId,
        ?string $status,
        ?string $search
    ): Builder {
        return Reservation::query()
            ->whereDate('reservation_date', '>=', $from->toDateString())
            ->whereDate('reservation_date', '<=', $to->toDateString())
            ->when($locationId, fn (Builder $q) => $q->where('location_id', $locationId))
            ->when($status, fn (Builder $q) => $q->where('status', $status))
            ->when($categoryId, function (Builder $q) use ($categoryId) {
                $q->whereHas('items.resource.type', fn (Builder $tq) => $tq->where('resource_category_id', $categoryId));
            })
            ->when($search, function (Builder $q) use ($search) {
                $q->where(function (Builder $sq) use ($search) {
                    $sq->where('title', 'like', "%{$search}%")
                        ->orWhere('purpose', 'like', "%{$search}%")
                        ->orWhere('reference', 'like', "%{$search}%")
                        ->orWhereHas('requester', fn (Builder $uq) => $uq->where('name', 'like', "%{$search}%"));
                });
            });
    }

    private function reservationItemsQuery(
        Carbon $from,
        Carbon $to,
        ?int $locationId,
        ?int $categoryId,
        ?string $status,
        ?string $search
    ): Builder {
        return ReservationItem::query()
            ->whereHas('reservation', function (Builder $q) use ($from, $to, $locationId, $status, $search) {
                $q->whereDate('reservation_date', '>=', $from->toDateString())
                    ->whereDate('reservation_date', '<=', $to->toDateString())
                    ->tap(fn (Builder $inner) => $this->excludeHostelReservations($inner))
                    ->when($locationId, fn (Builder $lq) => $lq->where('location_id', $locationId))
                    ->when($status, fn (Builder $sq) => $sq->where('status', $status))
                    ->when($search, function (Builder $sq) use ($search) {
                        $sq->where(function (Builder $inner) use ($search) {
                            $inner->where('title', 'like', "%{$search}%")
                                ->orWhere('purpose', 'like', "%{$search}%")
                                ->orWhere('reference', 'like', "%{$search}%")
                                ->orWhereHas('requester', fn (Builder $uq) => $uq->where('name', 'like', "%{$search}%"));
                        });
                    });
            })
            ->when($categoryId, function (Builder $q) use ($categoryId) {
                $q->whereHas('resource.type', fn (Builder $tq) => $tq->where('resource_category_id', $categoryId));
            });
    }

    private function excludeHostelReservations(Builder $query): Builder
    {
        return $query->where(function (Builder $inner) {
            $inner->whereNull('type')
                ->orWhere('type', '!=', ReservationType::HOSTEL->value);
        });
    }

    private function excludeHostelResources(Builder $query): Builder
    {
        $hostelCategory = (string) config('hostel.category_name');

        return $query->whereDoesntHave('type.category', fn (Builder $category) => $category->where('name', $hostelCategory));
    }

    private function countWorkingDays(Carbon $from, Carbon $to): int
    {
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();
        $workdays = 0;
        $totalDays = 0;

        while ($cursor->lte($end)) {
            $totalDays++;
            if (! $cursor->isWeekend()) {
                $workdays++;
            }
            $cursor->addDay();
        }

        // If user specifically picked a weekend-only range, use total calendar days
        return max(1, $workdays > 0 ? $workdays : $totalDays);
    }

    private function clampedMinutes(ReservationItem $item, Carbon $from, Carbon $to, string $timezone): int
    {
        if (! $item->starts_at || ! $item->ends_at) {
            return 0;
        }

        $start = $item->starts_at->copy()->timezone($timezone);
        $end = $item->ends_at->copy()->timezone($timezone);

        if ($end->lte($start)) {
            return 0;
        }

        $clampedStart = $start->lt($from) ? $from : $start;
        $clampedEnd = $end->gt($to) ? $to : $end;

        if ($clampedEnd->lte($clampedStart)) {
            // Fallback when reservation_date is inside range but starts_at/ends_at slightly spans
            return (int) max(0, $start->diffInMinutes($end));
        }

        return (int) max(0, $clampedStart->diffInMinutes($clampedEnd));
    }

    private function percentDelta(float|int $current, float|int $previous): ?float
    {
        if ($previous == 0) {
            return $current > 0 ? 100.0 : 0.0;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }

    // -----------------------------------------------------------------------
    // ATTENTION FLAGS (FACTUAL ONLY)
    // -----------------------------------------------------------------------

    private function buildAttentionItems(
        array $approvalHealth,
        array $financial,
        array $canteen,
        int $maintenanceResources
    ): array {
        $items = [];

        if ($approvalHealth['stale_pending'] > 0) {
            $count = $approvalHealth['stale_pending'];
            $items[] = [
                'tone' => 'danger',
                'icon' => 'ti-clock-exclamation',
                'label' => 'Overdue Approvals',
                'message' => "{$count} pending ".($count === 1 ? 'reservation has' : 'reservations have').' been waiting longer than 24 hours.',
                'tab' => 'bookings',
            ];
        }

        if ($financial['invoices']['unpaid_count'] > 0) {
            $count = $financial['invoices']['unpaid_count'];
            $amt = number_format($financial['invoices']['unpaid_lkr'], 2);
            $items[] = [
                'tone' => 'warning',
                'icon' => 'ti-receipt-off',
                'label' => 'Unpaid Invoices',
                'message' => "{$count} resource ".($count === 1 ? 'invoice' : 'invoices')." totaling LKR {$amt} remain unpaid.",
                'tab' => 'financial',
            ];
        }

        if ($financial['lecturers']['unpaid_count'] > 0) {
            $count = $financial['lecturers']['unpaid_count'];
            $amt = number_format($financial['lecturers']['total_unpaid_lkr'], 2);
            $items[] = [
                'tone' => 'warning',
                'icon' => 'ti-coin-off',
                'label' => 'Unpaid Lecturer Fees',
                'message' => "{$count} lecturer ".($count === 1 ? 'payable' : 'payables')." totaling LKR {$amt} pending settlement.",
                'tab' => 'financial',
            ];
        }

        if ($canteen['pending'] > 0) {
            $count = $canteen['pending'];
            $items[] = [
                'tone' => 'info',
                'icon' => 'ti-chef-hat',
                'label' => 'Pending Canteen Orders',
                'message' => "{$count} canteen ".($count === 1 ? 'order awaits' : 'orders await').' kitchen confirmation.',
                'tab' => 'canteen',
            ];
        }

        if ($maintenanceResources > 0) {
            $items[] = [
                'tone' => 'secondary',
                'icon' => 'ti-tool',
                'label' => 'Under Maintenance',
                'message' => "{$maintenanceResources} ".($maintenanceResources === 1 ? 'resource is' : 'resources are').' currently marked under maintenance.',
                'tab' => 'resources',
            ];
        }

        return $items;
    }

    // -----------------------------------------------------------------------
    // LOCATION SUMMARY (OVERVIEW)
    // -----------------------------------------------------------------------

    private function buildLocationSummary(
        Carbon $from,
        Carbon $to,
        ?int $locId,
        ?int $catId,
        int $workingDays,
        string $timezone
    ): array {
        $locations = Location::query()
            ->ordered()
            ->when($locId, fn (Builder $q) => $q->whereKey($locId))
            ->get();

        $resourcesByLoc = Resource::query()
            ->where('status', 'active')
            ->when($locId, fn (Builder $q) => $q->where('location_id', $locId))
            ->when($catId, fn (Builder $q) => $q->whereHas('type', fn (Builder $tq) => $tq->where('resource_category_id', $catId)))
            ->tap(fn (Builder $q) => $this->excludeHostelResources($q))
            ->get(['id', 'location_id'])
            ->groupBy('location_id');

        $reservationsByLoc = Reservation::query()
            ->whereDate('reservation_date', '>=', $from->toDateString())
            ->whereDate('reservation_date', '<=', $to->toDateString())
            ->tap(fn (Builder $q) => $this->excludeHostelReservations($q))
            ->when($locId, fn (Builder $q) => $q->where('location_id', $locId))
            ->when($catId, fn (Builder $q) => $q->whereHas('items.resource.type', fn (Builder $tq) => $tq->where('resource_category_id', $catId)))
            ->get(['id', 'location_id', 'status'])
            ->groupBy('location_id');

        $itemsByLoc = ReservationItem::query()
            ->with('reservation:id,location_id,status')
            ->where('status', '!=', ReservationItemStatus::CANCELLED->value)
            ->whereHas('reservation', function (Builder $q) use ($from, $to, $locId) {
                $q->whereDate('reservation_date', '>=', $from->toDateString())
                    ->whereDate('reservation_date', '<=', $to->toDateString())
                    ->whereIn('status', self::CONFIRMED_STATUSES)
                    ->when($locId, fn (Builder $lq) => $lq->where('location_id', $locId));
            })
            ->when($catId, fn (Builder $q) => $q->whereHas('resource.type', fn (Builder $tq) => $tq->where('resource_category_id', $catId)))
            ->get()
            ->groupBy(fn (ReservationItem $item) => $item->reservation?->location_id);

        $invoicesByLoc = ResourcePaymentInvoice::query()
            ->with('reservation:id,location_id')
            ->whereDate('issued_at', '>=', $from->toDateString())
            ->whereDate('issued_at', '<=', $to->toDateString())
            ->whereHas('reservation', fn (Builder $q) => $q->when($locId, fn (Builder $lq) => $lq->where('location_id', $locId)))
            ->when($catId, fn (Builder $q) => $q->whereHas('reservation.items.resource.type', fn (Builder $tq) => $tq->where('resource_category_id', $catId)))
            ->get()
            ->groupBy(fn (ResourcePaymentInvoice $inv) => $inv->reservation?->location_id);

        return $locations->map(function (Location $loc) use (
            $resourcesByLoc,
            $reservationsByLoc,
            $itemsByLoc,
            $invoicesByLoc,
            $workingDays,
            $from,
            $to,
            $timezone
        ) {
            $resCount = $resourcesByLoc->get($loc->id, collect())->count();
            $locReservations = $reservationsByLoc->get($loc->id, collect());
            $confirmedCount = $locReservations->whereIn('status', self::CONFIRMED_STATUSES)->count();
            $pendingCount = $locReservations->whereIn('status', self::PENDING_STATUSES)->count();

            $locItems = $itemsByLoc->get($loc->id, collect());
            $hours = round($locItems->sum(fn (ReservationItem $item) => $this->clampedMinutes($item, $from, $to, $timezone)) / 60, 1);

            $capHours = max(1, $resCount * $workingDays * 8);
            $pct = $resCount > 0 ? min(100, round(($hours / $capHours) * 100, 1)) : 0.0;

            $locInvoices = $invoicesByLoc->get($loc->id, collect());
            $revenuePaid = round($locInvoices->where('status', 'paid')->sum(fn (ResourcePaymentInvoice $inv) => (float) data_get($inv->fee_breakdown, 'total', 0)), 2);

            return [
                'id' => $loc->id,
                'name' => $loc->name,
                'resource_count' => $resCount,
                'bookings_count' => $confirmedCount,
                'total_submissions' => $locReservations->count(),
                'pending_count' => $pendingCount,
                'hours_booked' => $hours,
                'utilization_pct' => $pct,
                'revenue_paid_lkr' => $revenuePaid,
            ];
        })->values()->all();
    }

    // -----------------------------------------------------------------------
    // TAB 2 – RESOURCE USAGE & OCCUPANCY HEATMAP
    // -----------------------------------------------------------------------

    private function buildResourceUtilization(
        Carbon $from,
        Carbon $to,
        ?int $locId,
        ?int $catId,
        int $workingDays,
        string $timezone
    ): Collection {
        $resources = Resource::query()
            ->with(['type.category', 'location'])
            ->when($locId, fn (Builder $q) => $q->where('location_id', $locId))
            ->when($catId, fn (Builder $q) => $q->whereHas('type', fn (Builder $tq) => $tq->where('resource_category_id', $catId)))
            ->tap(fn (Builder $q) => $this->excludeHostelResources($q))
            ->orderBy('name_model')
            ->get();

        if ($resources->isEmpty()) {
            return collect();
        }

        $resourceIds = $resources->pluck('id');

        // Subtract per-resource locked days from working-day capacity
        $lockedByResource = BookingLockDay::query()
            ->whereIn('resource_id', $resourceIds)
            ->whereDate('lock_date', '>=', $from->toDateString())
            ->whereDate('lock_date', '<=', $to->toDateString())
            ->get(['resource_id', 'lock_date'])
            ->groupBy('resource_id')
            ->map(fn (Collection $locks) => $locks->filter(fn (BookingLockDay $l) => $l->lock_date && ! $l->lock_date->isWeekend())->count());

        $itemsByResource = ReservationItem::query()
            ->with('reservation:id,reservation_date,status')
            ->whereIn('resource_id', $resourceIds)
            ->where('status', '!=', ReservationItemStatus::CANCELLED->value)
            ->whereHas('reservation', function (Builder $q) use ($from, $to) {
                $q->whereDate('reservation_date', '>=', $from->toDateString())
                    ->whereDate('reservation_date', '<=', $to->toDateString())
                    ->whereIn('status', self::CONFIRMED_STATUSES);
            })
            ->get()
            ->groupBy('resource_id');

        return $resources->map(function (Resource $r) use ($itemsByResource, $lockedByResource, $workingDays, $from, $to, $timezone) {
            $items = $itemsByResource->get($r->id, collect());
            $lockedDays = (int) ($lockedByResource->get($r->id, 0));
            $effectiveWorkingDays = max(1, $workingDays - $lockedDays);
            $capHours = $effectiveWorkingDays * 8;

            $mins = $items->sum(fn (ReservationItem $item) => $this->clampedMinutes($item, $from, $to, $timezone));
            $hours = round($mins / 60, 1);
            $bookingsCount = $items->pluck('reservation_id')->unique()->count();
            $activeDays = $items->map(fn (ReservationItem $item) => $item->reservation?->reservation_date?->toDateString())
                ->filter()
                ->unique()
                ->count();
            $avgDuration = $bookingsCount > 0 ? round($hours / $bookingsCount, 1) : 0.0;
            $pct = $capHours > 0 ? min(100, round(($hours / $capHours) * 100, 1)) : 0.0;

            [$usageLabel, $usageTone] = match (true) {
                $r->status === 'under_maintenance' => ['Maintenance', 'secondary'],
                $r->status !== 'active' => [Resource::STATUSES[$r->status] ?? ucfirst($r->status), 'secondary'],
                $bookingsCount === 0 => ['Unused', 'neutral'],
                $pct >= 60 => ['High', 'danger'],
                $pct >= 25 => ['Moderate', 'primary'],
                default => ['Low', 'info'],
            };

            return [
                'id' => $r->id,
                'name' => $r->name_model,
                'serial_number' => $r->serial_number,
                'category' => $r->type?->category?->name ?? '—',
                'type' => $r->type?->name ?? '—',
                'location' => $r->location?->name ?? '—',
                'status' => $r->status,
                'status_label' => Resource::STATUSES[$r->status] ?? ucfirst(str_replace('_', ' ', (string) $r->status)),
                'total_bookings' => $bookingsCount,
                'booked_hours' => $hours,
                'active_days' => $activeDays,
                'avg_duration_hrs' => $avgDuration,
                'capacity_hours' => $capHours,
                'locked_days' => $lockedDays,
                'utilization_pct' => $pct,
                'usage_label' => $usageLabel,
                'usage_tone' => $usageTone,
            ];
        })->sort(function (array $a, array $b) {
            return [$b['booked_hours'], $b['total_bookings'], $a['name']]
                <=> [$a['booked_hours'], $a['total_bookings'], $b['name']];
        })->values();
    }

    /**
     * True Day-of-Week × 2-Hour Slot occupancy matrix counting every slot a confirmed non-hostel booking spans.
     */
    private function buildOccupancyHeatmap(
        Carbon $from,
        Carbon $to,
        ?int $locId,
        ?int $catId,
        string $timezone
    ): array {
        $days = [
            1 => 'Mon',
            2 => 'Tue',
            3 => 'Wed',
            4 => 'Thu',
            5 => 'Fri',
            6 => 'Sat',
            7 => 'Sun',
        ];
        $slots = [
            ['key' => '08-10', 'label' => '08:00–10:00', 'start' => 8, 'end' => 10],
            ['key' => '10-12', 'label' => '10:00–12:00', 'start' => 10, 'end' => 12],
            ['key' => '12-14', 'label' => '12:00–14:00', 'start' => 12, 'end' => 14],
            ['key' => '14-16', 'label' => '14:00–16:00', 'start' => 14, 'end' => 16],
            ['key' => '16-18', 'label' => '16:00–18:00', 'start' => 16, 'end' => 18],
            ['key' => '18-20', 'label' => '18:00–20:00', 'start' => 18, 'end' => 20],
        ];

        $matrix = [];
        $dayTotals = [];
        $slotTotals = [];
        foreach ($days as $dayNum => $dayLabel) {
            $dayTotals[$dayNum] = 0;
            foreach ($slots as $slot) {
                $matrix[$dayNum][$slot['key']] = 0;
                $slotTotals[$slot['key']] = $slotTotals[$slot['key']] ?? 0;
            }
        }

        $items = ReservationItem::query()
            ->with('reservation:id,type,reservation_date,start_time,end_time')
            ->where('status', '!=', ReservationItemStatus::CANCELLED->value)
            ->whereHas('reservation', function (Builder $q) use ($from, $to, $locId) {
                $q->whereDate('reservation_date', '>=', $from->toDateString())
                    ->whereDate('reservation_date', '<=', $to->toDateString())
                    ->whereIn('status', self::CONFIRMED_STATUSES)
                    ->where('type', '!=', ReservationType::HOSTEL->value)
                    ->when($locId, fn (Builder $lq) => $lq->where('location_id', $locId));
            })
            ->when($catId, fn (Builder $q) => $q->whereHas('resource.type', fn (Builder $tq) => $tq->where('resource_category_id', $catId)))
            ->get(['id', 'reservation_id', 'starts_at', 'ends_at']);

        foreach ($items as $item) {
            if (! $item->starts_at || ! $item->ends_at) {
                continue;
            }
            $start = $item->starts_at->copy()->timezone($timezone);
            $end = $item->ends_at->copy()->timezone($timezone);
            if ($end->lte($start)) {
                continue;
            }

            $dayNum = (int) $start->isoWeekday();
            $startHour = $start->hour + ($start->minute / 60);
            $endHour = $start->isSameDay($end) ? ($end->hour + ($end->minute / 60)) : 20.0;

            foreach ($slots as $slot) {
                if ($startHour < $slot['end'] && $endHour > $slot['start']) {
                    $matrix[$dayNum][$slot['key']]++;
                    $dayTotals[$dayNum]++;
                    $slotTotals[$slot['key']]++;
                }
            }
        }

        $maxCell = 0;
        foreach ($matrix as $row) {
            foreach ($row as $val) {
                if ($val > $maxCell) {
                    $maxCell = $val;
                }
            }
        }

        $rows = [];
        foreach ($days as $dayNum => $dayLabel) {
            $cells = [];
            foreach ($slots as $slot) {
                $count = $matrix[$dayNum][$slot['key']];
                $intensity = $maxCell > 0 ? (int) ceil(($count / $maxCell) * 4) : 0;
                $cells[] = [
                    'slot' => $slot['label'],
                    'count' => $count,
                    'level' => $count === 0 ? 0 : max(1, min(4, $intensity)),
                ];
            }
            $rows[] = [
                'day' => $dayLabel,
                'total' => $dayTotals[$dayNum],
                'cells' => $cells,
            ];
        }

        $busiestDay = null;
        if (max($dayTotals) > 0) {
            $topDayNum = array_keys($dayTotals, max($dayTotals))[0];
            $busiestDay = $days[$topDayNum].' ('.$dayTotals[$topDayNum].' slot-bookings)';
        }

        $busiestSlot = null;
        if (max($slotTotals) > 0) {
            $topSlotKey = array_keys($slotTotals, max($slotTotals))[0];
            $slotLabel = collect($slots)->firstWhere('key', $topSlotKey)['label'] ?? $topSlotKey;
            $busiestSlot = $slotLabel.' ('.$slotTotals[$topSlotKey].' slot-bookings)';
        }

        return [
            'slots' => array_column($slots, 'label'),
            'rows' => $rows,
            'max_cell' => $maxCell,
            'busiest_day' => $busiestDay,
            'busiest_slot' => $busiestSlot,
        ];
    }

    // -----------------------------------------------------------------------
    // TAB 3 – BOOKINGS & APPROVALS
    // -----------------------------------------------------------------------

    private function buildApprovalHealth(Collection $reservations): array
    {
        $pending = $reservations->where('status', ReservationStatus::PENDING_APPROVAL->value);
        $changesRequested = $reservations->where('status', ReservationStatus::CHANGES_REQUESTED->value);
        $approved = $reservations->whereIn('status', self::CONFIRMED_STATUSES);
        $cancelled = $reservations->whereIn('status', self::INACTIVE_STATUSES);

        $turns = $approved
            ->filter(fn (Reservation $r) => $r->submitted_at && $r->approved_at)
            ->map(fn (Reservation $r) => round(max(0, $r->submitted_at->diffInMinutes($r->approved_at)) / 60, 1))
            ->sort()
            ->values();

        $avgTurnaround = $turns->isNotEmpty() ? round($turns->average(), 1) : 0.0;
        $medianTurnaround = $turns->isNotEmpty()
            ? round((float) $turns->get((int) floor($turns->count() / 2)), 1)
            : 0.0;

        $stale = $pending
            ->filter(fn (Reservation $r) => $r->submitted_at && $r->submitted_at->diffInHours(now()) >= 24)
            ->count();

        $reasonGroups = [
            'conflict' => ['label' => 'Scheduling Conflict / Overlap', 'count' => 0, 'icon' => 'ti-calendar-off', 'tone' => 'danger'],
            'withdrawn' => ['label' => 'Cancelled by Requester / Admin', 'count' => 0, 'icon' => 'ti-user-minus', 'tone' => 'warning'],
            'rejected' => ['label' => 'Rejected by Approver', 'count' => 0, 'icon' => 'ti-circle-x', 'tone' => 'danger'],
            'expired' => ['label' => 'Expired Before Approval', 'count' => 0, 'icon' => 'ti-clock-x', 'tone' => 'secondary'],
        ];

        foreach ($cancelled as $r) {
            $reason = strtolower((string) $r->cancellation_reason);
            if ($r->status === ReservationStatus::EXPIRED->value) {
                $reasonGroups['expired']['count']++;
            } elseif (str_contains($reason, 'conflict') || str_contains($reason, 'overlap')) {
                $reasonGroups['conflict']['count']++;
            } elseif ($r->status === ReservationStatus::REJECTED->value) {
                $reasonGroups['rejected']['count']++;
            } else {
                $reasonGroups['withdrawn']['count']++;
            }
        }

        return [
            'pending_count' => $pending->count(),
            'changes_requested_count' => $changesRequested->count(),
            'stale_pending' => $stale,
            'avg_turnaround_hrs' => $avgTurnaround,
            'median_turnaround_hrs' => $medianTurnaround,
            'special_approval_count' => $reservations->where('special_approval', true)->count(),
            'cancellation_causes' => array_values($reasonGroups),
        ];
    }

    private function buildBookingAnalytics(Collection $reservations): array
    {
        $total = max(1, $reservations->count());

        $byStatus = collect(ReservationStatus::listFilters())->map(function (ReservationStatus $case) use ($reservations, $total) {
            $count = $reservations->where('status', $case->value)->count();

            return [
                'status' => $case->value,
                'label' => $case->label(),
                'badge' => $case->badgeClass(),
                'count' => $count,
                'pct' => round(($count / $total) * 100, 1),
            ];
        })->values()->all();

        $byType = $reservations
            ->groupBy(fn (Reservation $r) => $r->type ?: ReservationType::STANDARD->value)
            ->map(fn (Collection $group, string $type) => [
                'type' => ucfirst(str_replace('_', ' ', $type)),
                'total' => $group->count(),
                'confirmed' => $group->whereIn('status', self::CONFIRMED_STATUSES)->count(),
            ])
            ->sortByDesc('total')
            ->values()
            ->all();

        $topRequesters = $reservations
            ->filter(fn (Reservation $r) => $r->requester !== null)
            ->groupBy('requester_id')
            ->map(function (Collection $group) {
                $first = $group->first();

                return [
                    'name' => $first->requester?->name ?? 'Unknown',
                    'total' => $group->count(),
                    'confirmed' => $group->whereIn('status', self::CONFIRMED_STATUSES)->count(),
                    'cancelled' => $group->whereIn('status', self::INACTIVE_STATUSES)->count(),
                ];
            })
            ->sortByDesc('total')
            ->take(6)
            ->values()
            ->all();

        return [
            'by_status' => $byStatus,
            'by_type' => $byType,
            'top_requesters' => $topRequesters,
        ];
    }

    private function buildBookingTrend(Collection $reservations, Carbon $from, Carbon $to): array
    {
        $labels = [];
        $approved = [];
        $pending = [];
        $cancelled = [];

        $diff = (int) round($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()));
        $cursor = $from->copy()->startOfDay();
        $endDay = $to->copy()->startOfDay();

        $groupedByDate = $reservations->groupBy(fn (Reservation $r) => $r->reservation_date?->toDateString() ?? '');

        while ($cursor->lte($endDay)) {
            if ($diff <= 31) {
                $dStr = $cursor->toDateString();
                $bucket = $groupedByDate->get($dStr, collect());
                $labels[] = $cursor->format('d M');
                $approved[] = $bucket->whereIn('status', self::CONFIRMED_STATUSES)->count();
                $pending[] = $bucket->whereIn('status', self::PENDING_STATUSES)->count();
                $cancelled[] = $bucket->whereIn('status', self::INACTIVE_STATUSES)->count();
                $cursor->addDay();
            } else {
                $wEnd = $cursor->copy()->addDays(6);
                if ($wEnd->gt($endDay)) {
                    $wEnd = $endDay->copy();
                }
                $wStartStr = $cursor->toDateString();
                $wEndStr = $wEnd->toDateString();
                $bucket = $reservations->filter(function (Reservation $r) use ($wStartStr, $wEndStr) {
                    $d = $r->reservation_date?->toDateString();

                    return $d !== null && $d >= $wStartStr && $d <= $wEndStr;
                });

                $labels[] = $cursor->format('d M');
                $approved[] = $bucket->whereIn('status', self::CONFIRMED_STATUSES)->count();
                $pending[] = $bucket->whereIn('status', self::PENDING_STATUSES)->count();
                $cancelled[] = $bucket->whereIn('status', self::INACTIVE_STATUSES)->count();
                $cursor->addDays(7);
            }
        }

        return [
            'labels' => $labels,
            'approved' => $approved,
            'pending' => $pending,
            'cancelled' => $cancelled,
        ];
    }

    private function buildCategoryBreakdown(Carbon $from, Carbon $to, ?int $locId, ?string $status): array
    {
        $colors = ['#1769c2', '#16a77a', '#d97706', '#7c3aed', '#0284c7', '#e11d48', '#059669', '#64748b'];

        $counts = ReservationItem::query()
            ->with('resource.type.category')
            ->where('status', '!=', ReservationItemStatus::CANCELLED->value)
            ->whereHas('reservation', function (Builder $q) use ($from, $to, $locId, $status) {
                $q->whereDate('reservation_date', '>=', $from->toDateString())
                    ->whereDate('reservation_date', '<=', $to->toDateString())
                    ->tap(fn (Builder $inner) => $this->excludeHostelReservations($inner))
                    ->when($locId, fn (Builder $lq) => $lq->where('location_id', $locId))
                    ->when($status, fn (Builder $sq) => $sq->where('status', $status))
                    ->when(! $status, fn (Builder $sq) => $sq->whereIn('status', self::CONFIRMED_STATUSES));
            })
            ->get()
            ->groupBy(fn (ReservationItem $item) => $item->resource?->type?->category?->name ?? 'Other')
            ->map(fn (Collection $group) => $group->count())
            ->sortDesc();

        $labels = $counts->keys()->values()->all();
        $series = $counts->values()->all();

        return [
            'labels' => $labels,
            'series' => $series,
            'colors' => array_slice($colors, 0, count($labels)),
        ];
    }

    // -----------------------------------------------------------------------
    // TAB 4 – FINANCE (RESOURCE INVOICES + LECTURER PAYABLES)
    // -----------------------------------------------------------------------

    private function buildFinancial(
        Carbon $from,
        Carbon $to,
        Carbon $prevFrom,
        Carbon $prevTo,
        ?int $locId,
        ?string $locName,
        ?int $catId
    ): array {
        // 1. Resource Payment Invoices (Incoming Revenue)
        $invoiceQuery = ResourcePaymentInvoice::query()
            ->with(['reservation.requester', 'reservation.location'])
            ->whereDate('issued_at', '>=', $from->toDateString())
            ->whereDate('issued_at', '<=', $to->toDateString())
            ->when($locId, fn (Builder $q) => $q->whereHas('reservation', fn (Builder $rq) => $rq->where('location_id', $locId)))
            ->when($catId, fn (Builder $q) => $q->whereHas('reservation.items.resource.type', fn (Builder $tq) => $tq->where('resource_category_id', $catId)))
            ->orderByDesc('issued_at');

        $invoices = $invoiceQuery->get();

        $invoiceAmount = fn (ResourcePaymentInvoice $inv): float => (float) data_get($inv->fee_breakdown, 'total', 0);
        $totalInvoiced = round($invoices->sum($invoiceAmount), 2);
        $paidInvoices = $invoices->where('status', 'paid');
        $unpaidInvoices = $invoices->where('status', '!=', 'paid');
        $paidLkr = round($paidInvoices->sum($invoiceAmount), 2);
        $unpaidLkr = round($unpaidInvoices->sum($invoiceAmount), 2);
        $collectionRate = $totalInvoiced > 0 ? round(($paidLkr / $totalInvoiced) * 100, 1) : 0.0;

        // Previous period paid revenue for Overview delta
        $prevPaidLkr = round(
            ResourcePaymentInvoice::query()
                ->where('status', 'paid')
                ->whereDate('issued_at', '>=', $prevFrom->toDateString())
                ->whereDate('issued_at', '<=', $prevTo->toDateString())
                ->when($locId, fn (Builder $q) => $q->whereHas('reservation', fn (Builder $rq) => $rq->where('location_id', $locId)))
                ->when($catId, fn (Builder $q) => $q->whereHas('reservation.items.resource.type', fn (Builder $tq) => $tq->where('resource_category_id', $catId)))
                ->get(['fee_breakdown'])
                ->sum($invoiceAmount),
            2
        );

        // Monthly revenue chart (last 6 months ending at $to)
        $monthAnchor = $to->copy()->startOfMonth();
        $months = collect(range(5, 0))->mapWithKeys(function (int $offset) use ($monthAnchor) {
            $m = $monthAnchor->copy()->subMonths($offset);

            return [$m->format('Y-m') => ['label' => $m->format('M Y'), 'paid' => 0.0, 'unpaid' => 0.0]];
        });

        $chartStart = $monthAnchor->copy()->subMonths(5)->startOfMonth();
        $chartEnd = $monthAnchor->copy()->endOfMonth();
        $monthlyInvoices = ResourcePaymentInvoice::query()
            ->whereDate('issued_at', '>=', $chartStart->toDateString())
            ->whereDate('issued_at', '<=', $chartEnd->toDateString())
            ->when($locId, fn (Builder $q) => $q->whereHas('reservation', fn (Builder $rq) => $rq->where('location_id', $locId)))
            ->when($catId, fn (Builder $q) => $q->whereHas('reservation.items.resource.type', fn (Builder $tq) => $tq->where('resource_category_id', $catId)))
            ->get(['status', 'fee_breakdown', 'issued_at']);

        foreach ($monthlyInvoices as $inv) {
            $key = $inv->issued_at?->format('Y-m');
            if ($key && $months->has($key)) {
                $bucket = $months->get($key);
                $amt = $invoiceAmount($inv);
                if ($inv->status === 'paid') {
                    $bucket['paid'] = round($bucket['paid'] + $amt, 2);
                } else {
                    $bucket['unpaid'] = round($bucket['unpaid'] + $amt, 2);
                }
                $months->put($key, $bucket);
            }
        }

        $invoiceRows = $invoices->map(fn (ResourcePaymentInvoice $inv) => [
            'invoice_number' => $inv->invoice_number,
            'reference' => $inv->reservation?->reference ?? '—',
            'reservation_url' => $inv->reservation ? $inv->reservation->destinationUrl() : null,
            'location' => $inv->reservation?->location?->name ?? '—',
            'requester' => $inv->reservation?->requester?->name ?? '—',
            'issued_date' => $inv->issued_at?->format('d M Y') ?? '—',
            'total_lkr' => round($invoiceAmount($inv), 2),
            'status' => $inv->status === 'paid' ? 'Paid' : 'Unpaid',
            'is_paid' => $inv->status === 'paid',
            'payment_method' => $inv->payment_method ? ucfirst(str_replace('_', ' ', $inv->payment_method)) : '—',
        ])->values();

        // 2. Lecturer Payables (Outgoing Fees) — now properly scoped by location when selected
        $payables = LecturerPayable::query()
            ->with(['lecturer.resource', 'lectureSession'])
            ->whereHas('lectureSession', function (Builder $q) use ($from, $to, $locId, $locName) {
                $q->whereDate('session_date', '>=', $from->toDateString())
                    ->whereDate('session_date', '<=', $to->toDateString())
                    ->when($locId && $locName, function (Builder $lq) use ($locId, $locName) {
                        $lq->where(function (Builder $inner) use ($locId, $locName) {
                            $inner->where('location', $locName)
                                ->orWhereHas('lecturer.resource', fn (Builder $rq) => $rq->where('location_id', $locId));
                        });
                    });
            })
            ->get();

        $totalPayable = round($payables->sum('net_amount_minor') / 100, 2);
        $paidPayables = $payables->where('status', 'paid');
        $unpaidPayables = $payables->where('status', '!=', 'paid');
        $totalPaid = round($paidPayables->sum('net_amount_minor') / 100, 2);
        $totalUnpaid = round($unpaidPayables->sum('net_amount_minor') / 100, 2);

        $prevTotalPayable = round(
            LecturerPayable::query()
                ->whereHas('lectureSession', function (Builder $q) use ($prevFrom, $prevTo, $locId, $locName) {
                    $q->whereDate('session_date', '>=', $prevFrom->toDateString())
                        ->whereDate('session_date', '<=', $prevTo->toDateString())
                        ->when($locId && $locName, function (Builder $lq) use ($locId, $locName) {
                            $lq->where(function (Builder $inner) use ($locId, $locName) {
                                $inner->where('location', $locName)
                                    ->orWhereHas('lecturer.resource', fn (Builder $rq) => $rq->where('location_id', $locId));
                            });
                        });
                })
                ->sum('net_amount_minor') / 100,
            2
        );

        $byLecturer = $payables->groupBy('lecturer_id')->map(function (Collection $group) {
            $first = $group->first();
            $unpaid = round($group->where('status', '!=', 'paid')->sum('net_amount_minor') / 100, 2);

            return [
                'name' => $first->lecturer?->name ?? 'Unknown',
                'sessions' => $group->count(),
                'total_hours' => round($group->sum('hours'), 1),
                'total_lkr' => round($group->sum('net_amount_minor') / 100, 2),
                'paid_lkr' => round($group->where('status', 'paid')->sum('net_amount_minor') / 100, 2),
                'unpaid_lkr' => $unpaid,
                'status' => $unpaid > 0 ? 'has_unpaid' : 'all_paid',
            ];
        })->sortByDesc('total_lkr')->values();

        $sessionsQuery = LectureSession::query()
            ->whereDate('session_date', '>=', $from->toDateString())
            ->whereDate('session_date', '<=', $to->toDateString())
            ->when($locId && $locName, function (Builder $lq) use ($locId, $locName) {
                $lq->where(function (Builder $inner) use ($locId, $locName) {
                    $inner->where('location', $locName)
                        ->orWhereHas('lecturer.resource', fn (Builder $rq) => $rq->where('location_id', $locId));
                });
            });

        $sessionsCount = (clone $sessionsQuery)->count();
        $totalLectureHours = round((float) (clone $sessionsQuery)->sum('hours'), 1);

        return [
            // Preserved top-level lecturer keys for backward compatibility
            'total_payable_lkr' => $totalPayable,
            'total_paid_lkr' => $totalPaid,
            'total_unpaid_lkr' => $totalUnpaid,
            'total_sessions' => $sessionsCount,
            'total_hours' => $totalLectureHours,
            'payable_count' => $payables->count(),
            'unpaid_count' => $unpaidPayables->count(),
            'by_lecturer' => $byLecturer,
            // Structured Revenue & Outgoing summary
            'invoices' => [
                'total_invoiced_lkr' => $totalInvoiced,
                'paid_lkr' => $paidLkr,
                'unpaid_lkr' => $unpaidLkr,
                'prev_paid_lkr' => $prevPaidLkr,
                'collection_rate' => $collectionRate,
                'invoice_count' => $invoices->count(),
                'paid_count' => $paidInvoices->count(),
                'unpaid_count' => $unpaidInvoices->count(),
                'rows' => $invoiceRows,
                'monthly_chart' => [
                    'labels' => $months->pluck('label')->values()->all(),
                    'paid' => $months->pluck('paid')->values()->all(),
                    'unpaid' => $months->pluck('unpaid')->values()->all(),
                ],
            ],
            'lecturers' => [
                'total_payable_lkr' => $totalPayable,
                'prev_total_payable_lkr' => $prevTotalPayable,
                'total_paid_lkr' => $totalPaid,
                'total_unpaid_lkr' => $totalUnpaid,
                'total_sessions' => $sessionsCount,
                'total_hours' => $totalLectureHours,
                'payable_count' => $payables->count(),
                'unpaid_count' => $unpaidPayables->count(),
            ],
            'net_position_lkr' => round($paidLkr - $totalPaid, 2),
        ];
    }

    // -----------------------------------------------------------------------
    // TAB 5 – HOSTEL (STAY OVERLAP + LIVE BED CAPACITY)
    // -----------------------------------------------------------------------

    private function buildHostel(Carbon $from, Carbon $to, ?int $locId, string $timezone): array
    {
        $now = now($timezone);

        // Exclude cancelled/rejected/expired reservations from hostel operational metrics
        $stays = HostelStayDetail::query()
            ->with(['reservation.location', 'reservation.requester'])
            ->whereHas('reservation', function (Builder $q) use ($locId) {
                $q->whereNotIn('status', self::INACTIVE_STATUSES)
                    ->where('status', '!=', ReservationStatus::DRAFT->value)
                    ->when($locId, fn (Builder $lq) => $lq->where('location_id', $locId));
            })
            ->where(function (Builder $q) use ($from, $to) {
                // Stay overlaps the selected date window, or falls back to reservation_date when timestamps missing
                $q->where(function (Builder $overlap) use ($from, $to) {
                    $overlap->whereNotNull('check_in_at')
                        ->whereDate('check_in_at', '<=', $to->toDateString())
                        ->where(function (Builder $out) use ($from) {
                            $out->whereNull('check_out_at')
                                ->orWhereDate('check_out_at', '>=', $from->toDateString());
                        });
                })->orWhere(function (Builder $fallback) use ($from, $to) {
                    $fallback->whereNull('check_in_at')
                        ->whereHas('reservation', function (Builder $rq) use ($from, $to) {
                            $rq->whereDate('reservation_date', '>=', $from->toDateString())
                                ->whereDate('reservation_date', '<=', $to->toDateString());
                        });
                });
            })
            ->orderByDesc('check_in_at')
            ->get();

        $activeNow = $stays->filter(function (HostelStayDetail $s) use ($now) {
            if (! $s->check_in_at) {
                return false;
            }
            $in = $s->check_in_at->copy()->timezone($now->getTimezone());
            $out = $s->check_out_at?->copy()->timezone($now->getTimezone());

            return $in->lte($now) && ($out === null || $out->gt($now))
                && in_array($s->reservation?->status, self::CONFIRMED_STATUSES, true);
        })->count();

        $completed = $stays->filter(function (HostelStayDetail $s) use ($now) {
            return $s->check_out_at !== null && $s->check_out_at->copy()->timezone($now->getTimezone())->lte($now);
        })->count();

        $upcoming = $stays->filter(function (HostelStayDetail $s) use ($now) {
            return $s->check_in_at === null || $s->check_in_at->copy()->timezone($now->getTimezone())->gt($now);
        })->count();

        $totalGuests = (int) $stays->sum('number_of_guests');

        $avgStay = $stays->filter(fn (HostelStayDetail $s) => $s->check_in_at && $s->check_out_at)
            ->map(fn (HostelStayDetail $s) => max(1, (int) round($s->check_in_at->diffInHours($s->check_out_at) / 24)))
            ->average();

        $byCategory = $stays->groupBy(fn (HostelStayDetail $s) => $s->bedGroupLabel() ?? 'Unspecified')
            ->map(fn (Collection $group, string $name) => [
                'category' => $name,
                'total_stays' => $group->count(),
                'guests' => (int) $group->sum('number_of_guests'),
            ])
            ->sortByDesc('guests')
            ->values();

        // Current bed occupancy from HostelBedCapacity
        $selectedLocName = $locId ? Location::query()->whereKey($locId)->value('name') : null;
        $bedMap = collect($this->bedCapacity->bedMap($now))
            ->when($selectedLocName, fn (Collection $c) => $c->filter(fn (array $loc) => $loc['location'] === $selectedLocName))
            ->values();

        $bedSummaryRows = [];
        $totalBeds = 0;
        $occupiedBeds = 0;
        foreach ($bedMap as $locData) {
            foreach ($locData['groups'] as $group) {
                $cap = (int) $group['capacity'];
                $occ = (int) $group['occupied'];
                $pend = (int) $group['pending'];
                $avail = (int) $group['available'];
                $totalBeds += $cap;
                $occupiedBeds += $occ;

                $bedSummaryRows[] = [
                    'location' => $locData['location'],
                    'group' => $group['label'],
                    'capacity' => $cap,
                    'occupied' => $occ,
                    'pending' => $pend,
                    'available' => $avail,
                    'occupancy_pct' => $cap > 0 ? round(($occ / $cap) * 100, 1) : 0.0,
                ];
            }
        }

        $stayRows = $stays->map(fn (HostelStayDetail $s) => [
            'reference' => $s->reservation?->reference ?? '—',
            'url' => $s->reservation ? route('hostel.show', $s->reservation) : null,
            'guest' => $s->displayGuestName() ?: ($s->reservation?->requester?->name ?? '—'),
            'location' => $s->reservation?->location?->name ?? '—',
            'bed_group' => $s->bedGroupLabel() ?? 'Unspecified',
            'guests' => (int) ($s->number_of_guests ?? 1),
            'check_in' => $s->check_in_at?->copy()->timezone($timezone)->format('d M Y H:i') ?? '—',
            'check_out' => $s->check_out_at?->copy()->timezone($timezone)->format('d M Y H:i') ?? '—',
            'status' => $s->reservation?->statusEnum()->label() ?? '—',
            'status_badge' => $s->reservation?->statusEnum()->badgeClass() ?? 'bg-secondary',
        ])->values();

        return [
            'total_stays' => $stays->count(),
            'checked_in' => $activeNow,
            'checked_out' => $completed,
            'upcoming' => $upcoming,
            'total_guests' => $totalGuests,
            'avg_stay_days' => $avgStay ? round((float) $avgStay, 1) : 0.0,
            'total_beds' => $totalBeds,
            'occupied_beds' => $occupiedBeds,
            'occupancy_pct' => $totalBeds > 0 ? round(($occupiedBeds / $totalBeds) * 100, 1) : 0.0,
            'bed_summary' => $bedSummaryRows,
            'by_category' => $byCategory,
            'stays' => $stayRows,
        ];
    }

    // -----------------------------------------------------------------------
    // TAB 6 – CANTEEN
    // -----------------------------------------------------------------------

    private function buildCanteen(Carbon $from, Carbon $to, ?int $locId): array
    {
        $orders = CanteenReservation::query()
            ->with(['location', 'requestedBy', 'mealMenu'])
            ->whereDate('reservation_date', '>=', $from->toDateString())
            ->whereDate('reservation_date', '<=', $to->toDateString())
            ->when($locId, fn (Builder $q) => $q->where('location_id', $locId))
            ->orderByDesc('reservation_date')
            ->orderByDesc('reservation_time')
            ->get();

        $totalOrders = $orders->count();
        $inactiveCanteenStatuses = [
            CanteenReservationStatus::CANCELLED->value,
            CanteenReservationStatus::REJECTED->value,
            CanteenReservationStatus::EXPIRED->value,
        ];
        $validOrders = $orders->whereNotIn('status', $inactiveCanteenStatuses);
        $totalMeals = (int) $validOrders->sum('number_of_orders');
        $confirmed = $orders->whereIn('status', [
            CanteenReservationStatus::APPROVED->value,
            CanteenReservationStatus::CONFIRMED->value,
            CanteenReservationStatus::COMPLETED->value,
        ])->count();
        $pending = $orders->where('status', CanteenReservationStatus::PENDING->value)->count();
        $cancelled = $orders->whereIn('status', $inactiveCanteenStatuses)->count();

        $byMealType = $validOrders->groupBy('meal_type')
            ->map(fn (Collection $group, string $type) => [
                'type' => $group->first()?->mealTypeLabel() ?? ucfirst(str_replace('_', ' ', $type ?: 'Other')),
                'orders' => $group->count(),
                'meals' => (int) $group->sum('number_of_orders'),
            ])
            ->sortByDesc('meals')
            ->values();

        $byLocation = $validOrders->groupBy(fn (CanteenReservation $o) => $o->location?->name ?? 'Unspecified')
            ->map(fn (Collection $group, string $name) => [
                'location' => $name,
                'orders' => $group->count(),
                'meals' => (int) $group->sum('number_of_orders'),
            ])
            ->sortByDesc('meals')
            ->values();

        $threshold = (int) config('canteen.large_group_threshold', 50);
        $largeGroups = $validOrders->where('number_of_orders', '>=', $threshold)->count();

        $daysPeriod = max(1, (int) round($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay())) + 1);
        $dailyAvg = round($totalMeals / $daysPeriod, 1);

        // Daily meals trend chart
        $trendLabels = [];
        $trendMeals = [];
        $groupedByDate = $validOrders->groupBy(fn (CanteenReservation $o) => $o->reservation_date?->toDateString() ?? '');
        $cursor = $from->copy()->startOfDay();
        $endDay = $to->copy()->startOfDay();
        while ($cursor->lte($endDay)) {
            if ($daysPeriod <= 31) {
                $dStr = $cursor->toDateString();
                $trendLabels[] = $cursor->format('d M');
                $trendMeals[] = (int) $groupedByDate->get($dStr, collect())->sum('number_of_orders');
                $cursor->addDay();
            } else {
                $wEnd = $cursor->copy()->addDays(6);
                if ($wEnd->gt($endDay)) {
                    $wEnd = $endDay->copy();
                }
                $wStartStr = $cursor->toDateString();
                $wEndStr = $wEnd->toDateString();
                $trendLabels[] = $cursor->format('d M');
                $trendMeals[] = (int) $validOrders->filter(function (CanteenReservation $o) use ($wStartStr, $wEndStr) {
                    $d = $o->reservation_date?->toDateString();

                    return $d !== null && $d >= $wStartStr && $d <= $wEndStr;
                })->sum('number_of_orders');
                $cursor->addDays(7);
            }
        }

        $orderRows = $orders->map(fn (CanteenReservation $o) => [
            'reference' => $o->reservation_ref ?? '—',
            'url' => route('canteen.show', $o),
            'name' => $o->reservation_name ?: '—',
            'requester' => $o->requestedBy?->name ?? '—',
            'location' => $o->location?->name ?? '—',
            'meal_type' => $o->mealTypeLabel(),
            'date' => $o->reservation_date?->format('d M Y') ?? '—',
            'time' => $o->serviceTimeInput() ?: '—',
            'meals' => (int) ($o->number_of_orders ?? 0),
            'status' => $o->statusEnum()->label(),
            'status_badge' => $o->statusEnum()->badgeClass(),
        ])->values();

        return [
            'total_orders' => $totalOrders,
            'total_meals' => $totalMeals,
            'confirmed' => $confirmed,
            'pending' => $pending,
            'cancelled' => $cancelled,
            'daily_avg' => $dailyAvg,
            'large_groups' => $largeGroups,
            'large_group_threshold' => $threshold,
            'by_meal_type' => $byMealType,
            'by_location' => $byLocation,
            'trend_chart' => [
                'labels' => $trendLabels,
                'meals' => $trendMeals,
            ],
            'orders' => $orderRows,
        ];
    }
}
