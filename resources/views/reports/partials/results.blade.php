@php
    $summary = $data['summary'];
    $deltas = $summary['deltas'] ?? [];
    $invoices = $data['financial']['invoices'];
    $lecturers = $data['financial']['lecturers'];
    $usageCounts = $data['usage_counts'] ?? ['all' => 0, 'used' => 0, 'unused' => 0, 'maintenance' => 0];
    $currentUsageFilter = $data['filters']['usage_filter'] ?? 'all';
    $heatmap = $data['occupancy_heatmap'];

    $formatDelta = function (?float $val, string $suffix = '%'): array {
        if ($val === null || $val == 0.0) {
            return ['text' => '0'.$suffix.' vs prior', 'class' => 'flat', 'icon' => 'ti-minus'];
        }
        $prefix = $val > 0 ? '+' : '';
        return [
            'text' => $prefix.$val.$suffix.' vs prior',
            'class' => $val > 0 ? 'up' : 'down',
            'icon' => $val > 0 ? 'ti-trending-up' : 'ti-trending-down',
        ];
    };

    $dBookings = $formatDelta($deltas['bookings'] ?? 0);
    $dHours = $formatDelta($deltas['hours'] ?? 0);
    $dApproval = $formatDelta($deltas['approval_rate'] ?? 0, ' pts');
    $dRevenue = $formatDelta($deltas['revenue'] ?? 0);
    $dPayables = $formatDelta($deltas['payables'] ?? 0);
@endphp

<div class="rpt-tabbar" id="rptTabBar" role="tablist">
    <button type="button" class="rpt-tab active" data-tab="overview" role="tab">
        <i class="ti ti-layout-dashboard me-1"></i><span>Overview</span>
    </button>
    <button type="button" class="rpt-tab" data-tab="resources" role="tab">
        <i class="ti ti-building-community me-1"></i><span>Resource Usage</span>
    </button>
    <button type="button" class="rpt-tab" data-tab="bookings" role="tab">
        <i class="ti ti-calendar-event me-1"></i><span>Bookings &amp; Approvals</span>
    </button>
    <button type="button" class="rpt-tab" data-tab="financial" role="tab">
        <i class="ti ti-currency-dollar me-1"></i><span>Finance</span>
    </button>
    <button type="button" class="rpt-tab" data-tab="hostel" role="tab">
        <i class="ti ti-home me-1"></i><span>Hostel</span>
    </button>
    <button type="button" class="rpt-tab" data-tab="canteen" role="tab">
        <i class="ti ti-chef-hat me-1"></i><span>Canteen</span>
    </button>
</div>

{{-- ===================================================================== --}}
{{-- TAB 1: OVERVIEW (EXECUTIVE SUMMARY)                                   --}}
{{-- ===================================================================== --}}
<div class="rpt-tab-pane active" id="pane-overview">
    <div class="rpt-kpi-grid">
        <div class="rpt-kpi">
            <div class="rpt-kpi-top">
                <div class="rpt-kpi-label">Confirmed Bookings</div>
                <span class="rpt-delta {{ $dBookings['class'] }}"><i class="ti {{ $dBookings['icon'] }}"></i>{{ $dBookings['text'] }}</span>
            </div>
            <div class="rpt-kpi-value" style="color:#1769c2">{{ number_format($summary['approved_count']) }}</div>
            <div class="rpt-kpi-sub">
                {{ number_format($summary['total_reservations']) }} total &bull; {{ $summary['pending_count'] }} pending &bull; {{ $summary['cancelled_count'] }} inactive
            </div>
        </div>

        <div class="rpt-kpi">
            <div class="rpt-kpi-top">
                <div class="rpt-kpi-label">Confirmed Hours</div>
                <span class="rpt-delta {{ $dHours['class'] }}"><i class="ti {{ $dHours['icon'] }}"></i>{{ $dHours['text'] }}</span>
            </div>
            <div class="rpt-kpi-value">{{ number_format($summary['total_hours_booked'], 1) }}<span class="rpt-kpi-unit">h</span></div>
            <div class="rpt-kpi-sub">
                {{ $summary['utilization_rate'] }}% working-day load across {{ $summary['active_resources_count'] }} active resources
            </div>
        </div>

        <div class="rpt-kpi">
            <div class="rpt-kpi-top">
                <div class="rpt-kpi-label">Approval Rate</div>
                <span class="rpt-delta {{ $dApproval['class'] }}"><i class="ti {{ $dApproval['icon'] }}"></i>{{ $dApproval['text'] }}</span>
            </div>
            <div class="rpt-kpi-value" style="color:#16a77a">{{ $summary['approval_rate'] }}%</div>
            <div class="rpt-kpi-sub">
                Avg {{ $data['approval_health']['avg_turnaround_hrs'] }}h turnaround &bull; {{ $data['approval_health']['stale_pending'] }} overdue &gt;24h
            </div>
        </div>

        <div class="rpt-kpi">
            <div class="rpt-kpi-top">
                <div class="rpt-kpi-label">Resource Revenue</div>
                <span class="rpt-delta {{ $dRevenue['class'] }}"><i class="ti {{ $dRevenue['icon'] }}"></i>{{ $dRevenue['text'] }}</span>
            </div>
            <div class="rpt-kpi-value rpt-kpi-money" style="color:#0f766e">LKR {{ number_format($invoices['paid_lkr'], 2) }}</div>
            <div class="rpt-kpi-sub">
                {{ $invoices['collection_rate'] }}% collected &bull; LKR {{ number_format($invoices['unpaid_lkr'], 2) }} unpaid
            </div>
        </div>

        <div class="rpt-kpi">
            <div class="rpt-kpi-top">
                <div class="rpt-kpi-label">Lecturer Payables</div>
                <span class="rpt-delta {{ $dPayables['class'] }}"><i class="ti {{ $dPayables['icon'] }}"></i>{{ $dPayables['text'] }}</span>
            </div>
            <div class="rpt-kpi-value rpt-kpi-money" style="color:#7c3aed">LKR {{ number_format($lecturers['total_payable_lkr'], 2) }}</div>
            <div class="rpt-kpi-sub">
                {{ $lecturers['total_sessions'] }} sessions ({{ $lecturers['total_hours'] }}h) &bull; LKR {{ number_format($lecturers['total_unpaid_lkr'], 2) }} unpaid
            </div>
        </div>

        <div class="rpt-kpi">
            <div class="rpt-kpi-top">
                <div class="rpt-kpi-label">Hostel &amp; Canteen</div>
                <span class="rpt-delta flat">Period totals</span>
            </div>
            <div class="rpt-kpi-value">{{ number_format($data['canteen']['total_meals']) }}<span class="rpt-kpi-unit"> meals</span></div>
            <div class="rpt-kpi-sub">
                {{ $data['hostel']['total_guests'] }} hostel guests ({{ $data['hostel']['occupancy_pct'] }}% beds occupied today)
            </div>
        </div>
    </div>

    @if(!empty($data['attention_items']))
        <div class="rpt-card mb-4">
            <div class="rpt-card-head py-2">
                <div class="rpt-card-title fs-6"><i class="ti ti-bell-ringing text-warning"></i> Attention Needed</div>
                <span class="small text-muted">Click an item to open the relevant report tab</span>
            </div>
            <div class="rpt-card-body py-3">
                <div class="rpt-attention-grid">
                    @foreach($data['attention_items'] as $item)
                        <button type="button" class="rpt-attention-card tone-{{ $item['tone'] }}" data-jump-tab="{{ $item['tab'] }}">
                            <i class="ti {{ $item['icon'] }} rpt-attention-icon"></i>
                            <div class="text-start">
                                <div class="rpt-attention-label">{{ $item['label'] }}</div>
                                <div class="rpt-attention-msg">{{ $item['message'] }}</div>
                            </div>
                        </button>
                    @endforeach
                </div>
            </div>
        </div>
    @endif

    <div class="row g-3 mb-4">
        <div class="col-lg-8">
            <div class="rpt-card h-100 mb-0">
                <div class="rpt-card-head">
                    <div>
                        <div class="rpt-card-title"><i class="ti ti-chart-line text-primary"></i> Booking Volume Trend</div>
                        <div class="rpt-card-desc">Confirmed, pending, and cancelled/rejected bookings across the selected period.</div>
                    </div>
                </div>
                <div class="rpt-card-body rpt-chart-box rpt-chart-tall">
                    <canvas id="trendChart"></canvas>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="rpt-card h-100 mb-0">
                <div class="rpt-card-head">
                    <div>
                        <div class="rpt-card-title"><i class="ti ti-chart-donut text-primary"></i> Demand by Category</div>
                        <div class="rpt-card-desc">Confirmed resource bookings by category.</div>
                    </div>
                </div>
                <div class="rpt-card-body rpt-chart-box rpt-chart-tall">
                    @if(empty($data['category_breakdown']['series']))
                        <div class="rpt-empty py-5"><i class="ti ti-chart-donut"></i><p class="mb-0">No confirmed category bookings in this period.</p></div>
                    @else
                        <canvas id="catChart"></canvas>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-lg-5">
            <div class="rpt-card h-100 mb-0">
                <div class="rpt-card-head">
                    <div>
                        <div class="rpt-card-title"><i class="ti ti-map-pin text-primary"></i> Activity by Location</div>
                        <div class="rpt-card-desc">Confirmed bookings and booked hours per campus.</div>
                    </div>
                </div>
                <div class="rpt-card-body rpt-chart-box rpt-chart-med">
                    @if(empty($data['campus_comparison']))
                        <div class="rpt-empty py-4"><i class="ti ti-map-pin"></i><p class="mb-0">No location data available.</p></div>
                    @else
                        <canvas id="locationChart"></canvas>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="rpt-card h-100 mb-0">
                <div class="rpt-card-head">
                    <div>
                        <div class="rpt-card-title"><i class="ti ti-building text-primary"></i> Location Summary</div>
                        <div class="rpt-card-desc">Factual snapshot per campus for the selected date range.</div>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="rpt-tbl">
                        <thead>
                            <tr>
                                <th>Location</th>
                                <th class="text-end">Active Resources</th>
                                <th class="text-end">Confirmed</th>
                                <th class="text-end">Pending</th>
                                <th class="text-end">Booked Hours</th>
                                <th class="text-end">Revenue Paid (LKR)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($data['campus_comparison'] as $loc)
                                <tr>
                                    <td data-label="Location"><strong><i class="ti ti-map-pin me-1 text-primary"></i>{{ $loc['name'] }}</strong></td>
                                    <td data-label="Active Resources" class="text-end">{{ $loc['resource_count'] }}</td>
                                    <td data-label="Confirmed" class="text-end fw-semibold text-primary">{{ $loc['bookings_count'] }}</td>
                                    <td data-label="Pending" class="text-end">
                                        @if($loc['pending_count'] > 0)
                                            <span class="badge bg-warning text-dark">{{ $loc['pending_count'] }}</span>
                                        @else
                                            <span class="text-muted">0</span>
                                        @endif
                                    </td>
                                    <td data-label="Booked Hours" class="text-end">{{ number_format($loc['hours_booked'], 1) }} h</td>
                                    <td data-label="Revenue Paid (LKR)" class="text-end fw-semibold">{{ number_format($loc['revenue_paid_lkr'], 2) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-center text-muted py-4">No locations found.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- ===================================================================== --}}
{{-- TAB 2: RESOURCE USAGE & OCCUPANCY HEATMAP                             --}}
{{-- ===================================================================== --}}
<div class="rpt-tab-pane" id="pane-resources">
    @if(!empty($data['top_resources_chart']['labels']))
        <div class="rpt-card">
            <div class="rpt-card-head">
                <div>
                    <div class="rpt-card-title"><i class="ti ti-trophy text-primary"></i> Top Used Resources (Booked Hours)</div>
                    <div class="rpt-card-desc">Top 10 facilities/assets ranked by confirmed hours in the selected period.</div>
                </div>
            </div>
            <div class="rpt-card-body rpt-chart-box rpt-chart-med">
                <canvas id="topResourcesChart"></canvas>
            </div>
        </div>
    @endif

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div>
                <div class="rpt-card-title"><i class="ti ti-building-community text-primary"></i> Resource Usage Breakdown</div>
                <div class="rpt-card-desc">Sorted by most-booked hours first. Working-day load excludes weekends and resource lock days.</div>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <div class="rpt-seg-group" role="group" aria-label="Filter resource usage">
                    <button type="button" class="rpt-seg-btn {{ $currentUsageFilter === 'all' ? 'active' : '' }}" data-usage-filter="all">All ({{ $usageCounts['all'] }})</button>
                    <button type="button" class="rpt-seg-btn {{ $currentUsageFilter === 'used' ? 'active' : '' }}" data-usage-filter="used">Used ({{ $usageCounts['used'] }})</button>
                    <button type="button" class="rpt-seg-btn {{ $currentUsageFilter === 'unused' ? 'active' : '' }}" data-usage-filter="unused">Unused ({{ $usageCounts['unused'] }})</button>
                    <button type="button" class="rpt-seg-btn {{ $currentUsageFilter === 'maintenance' ? 'active' : '' }}" data-usage-filter="maintenance">Maintenance ({{ $usageCounts['maintenance'] }})</button>
                </div>
                <a href="{{ $export['utilization'] ?? route('reports.export', ['export_type' => 'utilization']) }}" class="btn btn-sm btn-outline-primary rpt-export-link" data-export="utilization">
                    <i class="ti ti-download me-1"></i> Export CSV
                </a>
            </div>
        </div>
        <div class="table-responsive">
            <table class="rpt-tbl">
                <thead>
                    <tr>
                        <th>Resource</th>
                        <th>Location</th>
                        <th>Category</th>
                        <th class="text-end">Bookings</th>
                        <th class="text-end">Booked Hours</th>
                        <th class="text-end">Active Days</th>
                        <th>Working-Day Load</th>
                        <th>Usage Level</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($data['resource_utilization'] as $res)
                        <tr>
                            <td data-label="Resource">
                                <strong>{{ $res['name'] }}</strong>
                                @if($res['serial_number'])<span class="text-muted small ms-1">({{ $res['serial_number'] }})</span>@endif
                                <div class="small text-muted">{{ $res['type'] }}</div>
                            </td>
                            <td data-label="Location"><span class="small text-muted"><i class="ti ti-map-pin me-1"></i>{{ $res['location'] }}</span></td>
                            <td data-label="Category"><span class="small">{{ $res['category'] }}</span></td>
                            <td data-label="Bookings" class="text-end"><strong>{{ $res['total_bookings'] }}</strong></td>
                            <td data-label="Booked Hours" class="text-end">
                                <strong>{{ number_format($res['booked_hours'], 1) }} h</strong>
                                <div class="small text-muted">of {{ $res['capacity_hours'] }} h</div>
                            </td>
                            <td data-label="Active Days" class="text-end">
                                {{ $res['active_days'] }} {{ $res['active_days'] === 1 ? 'day' : 'days' }}
                                @if($res['avg_duration_hrs'] > 0)
                                    <div class="small text-muted">~{{ $res['avg_duration_hrs'] }}h avg</div>
                                @endif
                            </td>
                            <td data-label="Working-Day Load">
                                <div class="d-flex align-items-center gap-2">
                                    <div class="rpt-bar-wrap">
                                        @if($res['utilization_pct'] > 0)
                                            <div class="rpt-bar-fill {{ $res['utilization_pct'] >= 60 ? 'high' : ($res['utilization_pct'] >= 25 ? 'med' : 'low') }}"
                                                 style="width:{{ max(3, min(100, $res['utilization_pct'])) }}%"></div>
                                        @endif
                                    </div>
                                    <strong class="small">{{ $res['utilization_pct'] }}%</strong>
                                </div>
                            </td>
                            <td data-label="Usage Level">
                                <span class="rpt-tier-pill tone-{{ $res['usage_tone'] }}">{{ $res['usage_label'] }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center text-muted py-4"><i class="ti ti-folder-x me-1"></i> No resources match this filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="rpt-card-body pt-0">
            @include('reports.partials.pager', ['pager' => $data['utilization_pager'] ?? []])
        </div>
    </div>

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div>
                <div class="rpt-card-title"><i class="ti ti-clock text-primary"></i> Day &times; Time Slot Occupancy Heatmap</div>
                <div class="rpt-card-desc">Counts every 2-hour block spanned by confirmed non-hostel bookings.</div>
            </div>
            @if($heatmap['busiest_day'] || $heatmap['busiest_slot'])
                <div class="d-flex flex-wrap gap-2 small">
                    @if($heatmap['busiest_day'])
                        <span class="badge bg-primary-subtle text-primary px-2 py-1">Busiest day: {{ $heatmap['busiest_day'] }}</span>
                    @endif
                    @if($heatmap['busiest_slot'])
                        <span class="badge bg-warning-subtle text-warning px-2 py-1">Peak window: {{ $heatmap['busiest_slot'] }}</span>
                    @endif
                </div>
            @endif
        </div>
        <div class="rpt-card-body">
            <div class="table-responsive rpt-heatmap-wrap">
                <table class="rpt-heatmap-table">
                    <thead>
                        <tr>
                            <th>Day</th>
                            @foreach($heatmap['slots'] as $slotLabel)
                                <th class="text-center">{{ $slotLabel }}</th>
                            @endforeach
                            <th class="text-end">Day Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($heatmap['rows'] as $row)
                            <tr>
                                <td class="fw-semibold">{{ $row['day'] }}</td>
                                @foreach($row['cells'] as $cell)
                                    <td>
                                        <div class="rpt-hm-cell lvl-{{ $cell['level'] }}" title="{{ $row['day'] }} {{ $cell['slot'] }}: {{ $cell['count'] }} bookings">
                                            {{ $cell['count'] }}
                                        </div>
                                    </td>
                                @endforeach
                                <td class="text-end fw-semibold text-muted">{{ $row['total'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="rpt-hm-legend mt-2">
                <span class="small text-muted">Lower activity</span>
                <span class="rpt-hm-swatch lvl-0"></span>
                <span class="rpt-hm-swatch lvl-1"></span>
                <span class="rpt-hm-swatch lvl-2"></span>
                <span class="rpt-hm-swatch lvl-3"></span>
                <span class="rpt-hm-swatch lvl-4"></span>
                <span class="small text-muted">Higher activity</span>
            </div>
        </div>
    </div>
</div>

{{-- ===================================================================== --}}
{{-- TAB 3: BOOKINGS & APPROVALS                                           --}}
{{-- ===================================================================== --}}
<div class="rpt-tab-pane" id="pane-bookings">
    <div class="rpt-kpi-grid rpt-kpi-grid-tight mb-4">
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Avg Approval Turnaround</div>
            <div class="rpt-kpi-value" style="color:#1769c2">{{ $data['approval_health']['avg_turnaround_hrs'] }}<span class="rpt-kpi-unit">h</span></div>
            <div class="rpt-kpi-sub">Median: {{ $data['approval_health']['median_turnaround_hrs'] }}h</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Awaiting Approval</div>
            <div class="rpt-kpi-value" style="color:#f59e0b">{{ $data['approval_health']['pending_count'] }}</div>
            <div class="rpt-kpi-sub">{{ $data['approval_health']['changes_requested_count'] }} awaiting requester changes</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Overdue &gt;24h</div>
            <div class="rpt-kpi-value" style="color:{{ $data['approval_health']['stale_pending'] > 0 ? '#dc3545' : '#16a77a' }}">{{ $data['approval_health']['stale_pending'] }}</div>
            <div class="rpt-kpi-sub">pending beyond 24 hours</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Special Approvals</div>
            <div class="rpt-kpi-value" style="color:#7c3aed">{{ $data['approval_health']['special_approval_count'] }}</div>
            <div class="rpt-kpi-sub">flagged in selected period</div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-lg-4">
            <div class="rpt-card h-100 mb-0">
                <div class="rpt-card-head"><div class="rpt-card-title"><i class="ti ti-chart-bar text-primary"></i> Breakdown by Status</div></div>
                <div class="rpt-card-body">
                    @foreach($data['booking_analytics']['by_status'] as $st)
                        <div class="rpt-stat-bar-row">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="badge {{ $st['badge'] }}">{{ $st['label'] }}</span>
                                <span class="small fw-semibold">{{ $st['count'] }} <span class="text-muted">({{ $st['pct'] }}%)</span></span>
                            </div>
                            <div class="rpt-stat-track">
                                <div class="rpt-stat-fill" style="width:{{ $st['pct'] }}%"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="rpt-card h-100 mb-0">
                <div class="rpt-card-head"><div class="rpt-card-title"><i class="ti ti-users text-primary"></i> Top Requesters</div></div>
                <div class="table-responsive">
                    <table class="rpt-tbl">
                        <thead><tr><th>Requester</th><th class="text-end">Total</th><th class="text-end">Confirmed</th><th class="text-end">Inactive</th></tr></thead>
                        <tbody>
                            @forelse($data['booking_analytics']['top_requesters'] as $req)
                                <tr>
                                    <td data-label="Requester"><strong>{{ $req['name'] }}</strong></td>
                                    <td data-label="Total" class="text-end">{{ $req['total'] }}</td>
                                    <td data-label="Confirmed" class="text-end text-success fw-semibold">{{ $req['confirmed'] }}</td>
                                    <td data-label="Inactive" class="text-end text-muted">{{ $req['cancelled'] }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="text-center text-muted py-4">No requester activity in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="rpt-card h-100 mb-0">
                <div class="rpt-card-head"><div class="rpt-card-title"><i class="ti ti-alert-circle text-danger"></i> Inactive &amp; Cancellation Breakdown</div></div>
                <div class="table-responsive">
                    <table class="rpt-tbl">
                        <thead><tr><th>Outcome / Cause</th><th class="text-end">Count</th></tr></thead>
                        <tbody>
                            @foreach($data['approval_health']['cancellation_causes'] as $cause)
                                <tr>
                                    <td data-label="Outcome / Cause"><i class="ti {{ $cause['icon'] }} me-1 text-{{ $cause['tone'] }}"></i>{{ $cause['label'] }}</td>
                                    <td data-label="Count" class="text-end">
                                        <span class="badge bg-{{ $cause['tone'] }}-subtle text-{{ $cause['tone'] }}">{{ $cause['count'] }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div>
                <div class="rpt-card-title"><i class="ti ti-list-check text-primary"></i> Reservation Report</div>
                <div class="rpt-card-desc">All reservations matching your filters.</div>
            </div>
            <a href="{{ $export['reservations'] ?? route('reports.export', ['export_type' => 'reservations']) }}" class="btn btn-sm btn-outline-primary rpt-export-link" data-export="reservations">
                <i class="ti ti-download me-1"></i> Export CSV
            </a>
        </div>
        <div class="table-responsive">
            <table class="rpt-tbl">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Purpose</th>
                        <th>Type</th>
                        <th>Requester</th>
                        <th>Schedule</th>
                        <th>Location</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($data['reservation_rows'] as $row)
                        <tr>
                            <td data-label="Reference">
                                <a href="{{ $row['url'] }}" class="fw-bold text-decoration-none">{{ $row['reference'] }}</a>
                                @if($row['special_approval'])
                                    <span class="badge bg-purple-subtle text-purple ms-1">Special</span>
                                @endif
                            </td>
                            <td data-label="Purpose">{{ $row['purpose'] }}</td>
                            <td data-label="Type"><span class="small text-muted">{{ $row['type'] }}</span></td>
                            <td data-label="Requester">{{ $row['requester'] }}</td>
                            <td data-label="Schedule">{{ $row['date'] }} <span class="text-muted small">{{ $row['time'] }}</span></td>
                            <td data-label="Location">{{ $row['location'] }}</td>
                            <td data-label="Status"><span class="badge {{ $row['status_badge'] }}">{{ $row['status'] }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted py-4"><i class="ti ti-folder-x me-1"></i> No reservations match this filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="rpt-card-body pt-0">
            @include('reports.partials.pager', ['pager' => $data['reservation_pager'] ?? []])
        </div>
    </div>
</div>

{{-- ===================================================================== --}}
{{-- TAB 4: FINANCE (RESOURCE INVOICES + LECTURER PAYABLES)                --}}
{{-- ===================================================================== --}}
<div class="rpt-tab-pane" id="pane-financial">
    <div class="rpt-section-heading mb-3">
        <i class="ti ti-receipt text-primary"></i> Resource Booking Revenue (Invoices)
    </div>

    <div class="rpt-kpi-grid rpt-kpi-grid-tight mb-3">
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Total Invoiced</div>
            <div class="rpt-kpi-value rpt-kpi-money">LKR {{ number_format($invoices['total_invoiced_lkr'], 2) }}</div>
            <div class="rpt-kpi-sub">{{ $invoices['invoice_count'] }} invoices issued</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Collected (Paid)</div>
            <div class="rpt-kpi-value rpt-kpi-money" style="color:#16a77a">LKR {{ number_format($invoices['paid_lkr'], 2) }}</div>
            <div class="rpt-kpi-sub">{{ $invoices['paid_count'] }} paid invoices</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Outstanding (Unpaid)</div>
            <div class="rpt-kpi-value rpt-kpi-money" style="color:#dc3545">LKR {{ number_format($invoices['unpaid_lkr'], 2) }}</div>
            <div class="rpt-kpi-sub">{{ $invoices['unpaid_count'] }} unpaid invoices</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Collection Rate</div>
            <div class="rpt-kpi-value" style="color:#1769c2">{{ $invoices['collection_rate'] }}%</div>
            <div class="rpt-kpi-sub">of invoiced value collected</div>
        </div>
    </div>

    <div class="rpt-card mb-4">
        <div class="rpt-card-head">
            <div>
                <div class="rpt-card-title"><i class="ti ti-chart-bar text-primary"></i> 6-Month Resource Invoice Trend</div>
                <div class="rpt-card-desc">Paid vs. unpaid resource invoices by issue month (LKR).</div>
            </div>
        </div>
        <div class="rpt-card-body rpt-chart-box rpt-chart-med">
            <canvas id="revenueChart"></canvas>
        </div>
    </div>

    <div class="rpt-card mb-4">
        <div class="rpt-card-head">
            <div>
                <div class="rpt-card-title"><i class="ti ti-file-invoice text-primary"></i> Resource Invoices Register</div>
                <div class="rpt-card-desc">Invoices issued during the selected date range.</div>
            </div>
            <a href="{{ $export['invoices'] ?? route('reports.export', ['export_type' => 'invoices']) }}" class="btn btn-sm btn-outline-primary rpt-export-link" data-export="invoices">
                <i class="ti ti-download me-1"></i> Export CSV
            </a>
        </div>
        <div class="table-responsive">
            <table class="rpt-tbl">
                <thead>
                    <tr>
                        <th>Invoice #</th>
                        <th>Reservation</th>
                        <th>Location</th>
                        <th>Requester</th>
                        <th>Issued</th>
                        <th class="text-end">Amount (LKR)</th>
                        <th>Method</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($invoices['rows'] as $inv)
                        <tr>
                            <td data-label="Invoice #"><strong>{{ $inv['invoice_number'] }}</strong></td>
                            <td data-label="Reservation">
                                @if($inv['reservation_url'])
                                    <a href="{{ $inv['reservation_url'] }}" class="text-decoration-none">{{ $inv['reference'] }}</a>
                                @else
                                    {{ $inv['reference'] }}
                                @endif
                            </td>
                            <td data-label="Location">{{ $inv['location'] }}</td>
                            <td data-label="Requester">{{ $inv['requester'] }}</td>
                            <td data-label="Issued">{{ $inv['issued_date'] }}</td>
                            <td data-label="Amount (LKR)" class="text-end fw-semibold">{{ number_format($inv['total_lkr'], 2) }}</td>
                            <td data-label="Method">{{ $inv['payment_method'] }}</td>
                            <td data-label="Status">
                                @if($inv['is_paid'])
                                    <span class="badge bg-success-subtle text-success">Paid</span>
                                @else
                                    <span class="badge bg-danger-subtle text-danger">Unpaid</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center text-muted py-4"><i class="ti ti-folder-x me-1"></i> No resource invoices issued in this period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="rpt-card-body pt-0">
            @include('reports.partials.pager', ['pager' => $invoices['pager'] ?? []])
        </div>
    </div>

    <div class="rpt-section-heading mb-3 mt-4">
        <i class="ti ti-school text-primary"></i> Lecturer Fees (Outgoing Payables)
    </div>

    <div class="rpt-kpi-grid rpt-kpi-grid-tight mb-3">
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Total Payable</div>
            <div class="rpt-kpi-value rpt-kpi-money">LKR {{ number_format($lecturers['total_payable_lkr'], 2) }}</div>
            <div class="rpt-kpi-sub">{{ $lecturers['payable_count'] }} payable records</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Settled (Paid)</div>
            <div class="rpt-kpi-value rpt-kpi-money" style="color:#16a77a">LKR {{ number_format($lecturers['total_paid_lkr'], 2) }}</div>
            <div class="rpt-kpi-sub">disbursed this period</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Unpaid / Pending</div>
            <div class="rpt-kpi-value rpt-kpi-money" style="color:#dc3545">LKR {{ number_format($lecturers['total_unpaid_lkr'], 2) }}</div>
            <div class="rpt-kpi-sub">{{ $lecturers['unpaid_count'] }} pending settlement</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Lecture Sessions</div>
            <div class="rpt-kpi-value" style="color:#7c3aed">{{ $lecturers['total_sessions'] }}</div>
            <div class="rpt-kpi-sub">{{ $lecturers['total_hours'] }} hrs delivered</div>
        </div>
    </div>

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div class="rpt-card-title"><i class="ti ti-users text-primary"></i> Lecturer Fee Breakdown</div>
            <a href="{{ $export['lecturers'] ?? route('reports.export', ['export_type' => 'lecturers']) }}" class="btn btn-sm btn-outline-primary rpt-export-link" data-export="lecturers">
                <i class="ti ti-download me-1"></i> Export CSV
            </a>
        </div>
        <div class="table-responsive">
            <table class="rpt-tbl">
                <thead>
                    <tr>
                        <th>Lecturer</th>
                        <th class="text-end">Sessions</th>
                        <th class="text-end">Hours</th>
                        <th class="text-end">Total (LKR)</th>
                        <th class="text-end">Paid (LKR)</th>
                        <th class="text-end">Unpaid (LKR)</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($data['financial']['by_lecturer'] as $lec)
                        <tr>
                            <td data-label="Lecturer"><strong>{{ $lec['name'] }}</strong></td>
                            <td data-label="Sessions" class="text-end">{{ $lec['sessions'] }}</td>
                            <td data-label="Hours" class="text-end">{{ $lec['total_hours'] }}</td>
                            <td data-label="Total (LKR)" class="text-end">{{ number_format($lec['total_lkr'], 2) }}</td>
                            <td data-label="Paid (LKR)" class="text-end text-success fw-semibold">{{ number_format($lec['paid_lkr'], 2) }}</td>
                            <td data-label="Unpaid (LKR)" class="text-end {{ $lec['unpaid_lkr'] > 0 ? 'text-danger fw-semibold' : 'text-muted' }}">{{ number_format($lec['unpaid_lkr'], 2) }}</td>
                            <td data-label="Status">
                                @if($lec['status'] === 'all_paid')
                                    <span class="badge bg-success-subtle text-success">All Settled</span>
                                @else
                                    <span class="badge bg-danger-subtle text-danger">Has Unpaid</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="text-center text-muted py-4"><i class="ti ti-folder-x me-1"></i> No lecturer payable records for this period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="rpt-card-body pt-0">
            @include('reports.partials.pager', ['pager' => $data['financial']['lecturer_pager'] ?? []])
        </div>
    </div>
</div>

{{-- ===================================================================== --}}
{{-- TAB 5: HOSTEL                                                         --}}
{{-- ===================================================================== --}}
<div class="rpt-tab-pane" id="pane-hostel">
    <div class="rpt-kpi-grid rpt-kpi-grid-tight mb-4">
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Bed Occupancy Today</div>
            <div class="rpt-kpi-value" style="color:#1769c2">{{ $data['hostel']['occupancy_pct'] }}%</div>
            <div class="rpt-kpi-sub">{{ $data['hostel']['occupied_beds'] }} of {{ $data['hostel']['total_beds'] }} beds occupied</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Active Check-Ins</div>
            <div class="rpt-kpi-value" style="color:#16a77a">{{ $data['hostel']['checked_in'] }}</div>
            <div class="rpt-kpi-sub">confirmed stays in residence</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Upcoming Arrivals</div>
            <div class="rpt-kpi-value" style="color:#f59e0b">{{ $data['hostel']['upcoming'] }}</div>
            <div class="rpt-kpi-sub">scheduled in selected range</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Completed Stays</div>
            <div class="rpt-kpi-value">{{ $data['hostel']['checked_out'] }}</div>
            <div class="rpt-kpi-sub">checked out</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Total Guests</div>
            <div class="rpt-kpi-value">{{ $data['hostel']['total_guests'] }}</div>
            <div class="rpt-kpi-sub">across {{ $data['hostel']['total_stays'] }} valid stays</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Avg Stay Length</div>
            <div class="rpt-kpi-value" style="color:#7c3aed">{{ $data['hostel']['avg_stay_days'] }}</div>
            <div class="rpt-kpi-sub">days per stay</div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-lg-7">
            <div class="rpt-card h-100 mb-0">
                <div class="rpt-card-head">
                    <div>
                        <div class="rpt-card-title"><i class="ti ti-bed text-primary"></i> Current Bed Capacity &amp; Occupancy</div>
                        <div class="rpt-card-desc">Live snapshot of bed availability across hostel locations.</div>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="rpt-tbl">
                        <thead>
                            <tr>
                                <th>Location</th>
                                <th>Bed Group</th>
                                <th class="text-end">Total Beds</th>
                                <th class="text-end">Occupied</th>
                                <th class="text-end">Pending</th>
                                <th class="text-end">Available</th>
                                <th>Occupancy</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($data['hostel']['bed_summary'] as $row)
                                <tr>
                                    <td data-label="Location"><strong>{{ $row['location'] }}</strong></td>
                                    <td data-label="Bed Group">{{ $row['group'] }}</td>
                                    <td data-label="Total Beds" class="text-end">{{ $row['capacity'] }}</td>
                                    <td data-label="Occupied" class="text-end fw-semibold text-primary">{{ $row['occupied'] }}</td>
                                    <td data-label="Pending" class="text-end text-warning fw-semibold">{{ $row['pending'] }}</td>
                                    <td data-label="Available" class="text-end text-success fw-semibold">{{ $row['available'] }}</td>
                                    <td data-label="Occupancy">
                                        <div class="d-flex align-items-center gap-2">
                                            <div class="rpt-bar-wrap">
                                                @if($row['occupancy_pct'] > 0)
                                                    <div class="rpt-bar-fill {{ $row['occupancy_pct'] >= 80 ? 'high' : ($row['occupancy_pct'] >= 45 ? 'med' : 'low') }}"
                                                         style="width:{{ max(3, min(100, $row['occupancy_pct'])) }}%"></div>
                                                @endif
                                            </div>
                                            <strong class="small">{{ $row['occupancy_pct'] }}%</strong>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="text-center text-muted py-4">No hostel bed inventory configured for this location.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="rpt-card h-100 mb-0">
                <div class="rpt-card-head">
                    <div>
                        <div class="rpt-card-title"><i class="ti ti-category text-primary"></i> Period Stays by Bed Group</div>
                        <div class="rpt-card-desc">Excludes cancelled, rejected, and expired requests.</div>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="rpt-tbl">
                        <thead>
                            <tr><th>Bed Group</th><th class="text-end">Stays</th><th class="text-end">Guests</th></tr>
                        </thead>
                        <tbody>
                            @forelse($data['hostel']['by_category'] as $row)
                                <tr>
                                    <td data-label="Bed Group"><strong>{{ $row['category'] }}</strong></td>
                                    <td data-label="Stays" class="text-end">{{ $row['total_stays'] }}</td>
                                    <td data-label="Guests" class="text-end fw-semibold">{{ $row['guests'] }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-center text-muted py-4">No hostel stays in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div>
                <div class="rpt-card-title"><i class="ti ti-list-details text-primary"></i> Hostel Stays Log</div>
                <div class="rpt-card-desc">Active and scheduled stays overlapping the selected period.</div>
            </div>
            <a href="{{ $export['hostel'] ?? route('reports.export', ['export_type' => 'hostel']) }}" class="btn btn-sm btn-outline-primary rpt-export-link" data-export="hostel">
                <i class="ti ti-download me-1"></i> Export CSV
            </a>
        </div>
        <div class="table-responsive">
            <table class="rpt-tbl">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Guest</th>
                        <th>Location</th>
                        <th>Bed Group</th>
                        <th class="text-end">Guests</th>
                        <th>Check-in</th>
                        <th>Check-out</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($data['hostel']['stays'] as $stay)
                        <tr>
                            <td data-label="Reference">
                                @if($stay['url'])
                                    <a href="{{ $stay['url'] }}" class="fw-bold text-decoration-none">{{ $stay['reference'] }}</a>
                                @else
                                    <strong>{{ $stay['reference'] }}</strong>
                                @endif
                            </td>
                            <td data-label="Guest">{{ $stay['guest'] }}</td>
                            <td data-label="Location">{{ $stay['location'] }}</td>
                            <td data-label="Bed Group">{{ $stay['bed_group'] }}</td>
                            <td data-label="Guests" class="text-end">{{ $stay['guests'] }}</td>
                            <td data-label="Check-in">{{ $stay['check_in'] }}</td>
                            <td data-label="Check-out">{{ $stay['check_out'] }}</td>
                            <td data-label="Status"><span class="badge {{ $stay['status_badge'] }}">{{ $stay['status'] }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center text-muted py-4"><i class="ti ti-folder-x me-1"></i> No hostel stays in this period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="rpt-card-body pt-0">
            @include('reports.partials.pager', ['pager' => $data['hostel']['pager'] ?? []])
        </div>
    </div>
</div>

{{-- ===================================================================== --}}
{{-- TAB 6: CANTEEN                                                        --}}
{{-- ===================================================================== --}}
<div class="rpt-tab-pane" id="pane-canteen">
    <div class="rpt-kpi-grid rpt-kpi-grid-tight mb-4">
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Total Orders</div>
            <div class="rpt-kpi-value" style="color:#d97706">{{ $data['canteen']['total_orders'] }}</div>
            <div class="rpt-kpi-sub">in selected period</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Total Meals</div>
            <div class="rpt-kpi-value">{{ number_format($data['canteen']['total_meals']) }}</div>
            <div class="rpt-kpi-sub">excluding cancelled/rejected</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Approved / Completed</div>
            <div class="rpt-kpi-value" style="color:#16a77a">{{ $data['canteen']['confirmed'] }}</div>
            <div class="rpt-kpi-sub">kitchen confirmed</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Pending Review</div>
            <div class="rpt-kpi-value" style="color:#f59e0b">{{ $data['canteen']['pending'] }}</div>
            <div class="rpt-kpi-sub">awaiting confirmation</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Cancelled / Rejected</div>
            <div class="rpt-kpi-value" style="color:#dc3545">{{ $data['canteen']['cancelled'] }}</div>
            <div class="rpt-kpi-sub">not fulfilled</div>
        </div>
        <div class="rpt-kpi">
            <div class="rpt-kpi-label">Daily Avg Meals</div>
            <div class="rpt-kpi-value" style="color:#7c3aed">{{ $data['canteen']['daily_avg'] }}</div>
            <div class="rpt-kpi-sub">{{ $data['canteen']['large_groups'] }} large orders (&ge;{{ $data['canteen']['large_group_threshold'] }} pax)</div>
        </div>
    </div>

    <div class="rpt-card mb-4">
        <div class="rpt-card-head">
            <div>
                <div class="rpt-card-title"><i class="ti ti-chart-bar text-warning"></i> Meal Demand Trend</div>
                <div class="rpt-card-desc">Total valid meals requested per day/week in the selected period.</div>
            </div>
        </div>
        <div class="rpt-card-body rpt-chart-box rpt-chart-med">
            <canvas id="canteenTrendChart"></canvas>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-md-6">
            <div class="rpt-card h-100 mb-0">
                <div class="rpt-card-head"><div class="rpt-card-title"><i class="ti ti-soup text-warning"></i> Orders by Meal Type</div></div>
                <div class="table-responsive">
                    <table class="rpt-tbl">
                        <thead><tr><th>Meal Type</th><th class="text-end">Orders</th><th class="text-end">Total Meals</th></tr></thead>
                        <tbody>
                            @forelse($data['canteen']['by_meal_type'] as $row)
                                <tr>
                                    <td data-label="Meal Type"><strong>{{ $row['type'] }}</strong></td>
                                    <td data-label="Orders" class="text-end">{{ $row['orders'] }}</td>
                                    <td data-label="Total Meals" class="text-end fw-semibold">{{ number_format($row['meals']) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-center text-muted py-4">No canteen orders for this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <div class="rpt-card h-100 mb-0">
                <div class="rpt-card-head"><div class="rpt-card-title"><i class="ti ti-map-pin text-primary"></i> Orders by Location</div></div>
                <div class="table-responsive">
                    <table class="rpt-tbl">
                        <thead><tr><th>Location</th><th class="text-end">Orders</th><th class="text-end">Total Meals</th></tr></thead>
                        <tbody>
                            @forelse($data['canteen']['by_location'] as $row)
                                <tr>
                                    <td data-label="Location"><strong>{{ $row['location'] }}</strong></td>
                                    <td data-label="Orders" class="text-end">{{ $row['orders'] }}</td>
                                    <td data-label="Total Meals" class="text-end fw-semibold">{{ number_format($row['meals']) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="text-center text-muted py-4">No canteen orders for this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="rpt-card">
        <div class="rpt-card-head">
            <div>
                <div class="rpt-card-title"><i class="ti ti-clipboard-list text-warning"></i> Canteen Orders Log</div>
                <div class="rpt-card-desc">All canteen requests for the selected date range and location.</div>
            </div>
            <a href="{{ $export['canteen'] ?? route('reports.export', ['export_type' => 'canteen']) }}" class="btn btn-sm btn-outline-primary rpt-export-link" data-export="canteen">
                <i class="ti ti-download me-1"></i> Export CSV
            </a>
        </div>
        <div class="table-responsive">
            <table class="rpt-tbl">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Order / Event</th>
                        <th>Requester</th>
                        <th>Location</th>
                        <th>Meal Type</th>
                        <th>Date &amp; Time</th>
                        <th class="text-end">Meals</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($data['canteen']['orders'] as $order)
                        <tr>
                            <td data-label="Reference">
                                @if(!empty($order['url']))
                                    <a href="{{ $order['url'] }}" class="fw-bold text-decoration-none">{{ $order['reference'] }}</a>
                                @else
                                    <strong>{{ $order['reference'] }}</strong>
                                @endif
                            </td>
                            <td data-label="Order / Event">{{ $order['name'] }}</td>
                            <td data-label="Requester">{{ $order['requester'] }}</td>
                            <td data-label="Location">{{ $order['location'] }}</td>
                            <td data-label="Meal Type">{{ $order['meal_type'] }}</td>
                            <td data-label="Date & Time">{{ $order['date'] }} <span class="text-muted small">{{ $order['time'] }}</span></td>
                            <td data-label="Meals" class="text-end fw-semibold">{{ number_format($order['meals']) }}</td>
                            <td data-label="Status"><span class="badge {{ $order['status_badge'] }}">{{ $order['status'] }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center text-muted py-4"><i class="ti ti-folder-x me-1"></i> No canteen orders for this period.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="rpt-card-body pt-0">
            @include('reports.partials.pager', ['pager' => $data['canteen']['pager'] ?? []])
        </div>
    </div>
</div>
