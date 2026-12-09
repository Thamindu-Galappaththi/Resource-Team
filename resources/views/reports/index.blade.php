@extends('layouts.app')

@section('title', 'Reports & Analysis')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/create-user.css') }}?v=15">
<link rel="stylesheet" href="{{ asset('css/reports.css') }}?v=9">
@endpush

@section('content')
@php
    $filters = $currentFilters;
    $selectedLocation = $locations->firstWhere('id', (int) ($filters['location_id'] ?? 0));
    $selectedCategory = $categories->firstWhere('id', (int) ($filters['resource_category_id'] ?? 0));
    $selectedStatus = collect($statuses)->first(fn ($status) => $status->value === ($filters['status'] ?? null));
@endphp
<div class="container-fluid mt-4 rpt-page">
    <div class="rpt-header mb-4">
        <div>
            <div class="rpt-kicker"><i class="ti ti-chart-dots me-1"></i> Management Reports &amp; Analysis</div>
            <h1 class="rpt-title">Operations, Utilization &amp; Financial Insights</h1>
            <p class="rpt-subtitle mb-0" id="rpt-range-summary">
                Showing <strong id="rpt-range-dates">{{ $filters['from_date'] }} – {{ $filters['to_date'] }}</strong>
                <span class="mx-1 opacity-50">&bull;</span>
                <span id="rpt-range-days">{{ $data['period']['working_days'] }} working days ({{ $data['period']['days_count'] }} calendar days)</span>
            </p>
        </div>
        <div class="rpt-header-actions">
            <button type="button" id="rpt-print" class="rpt-btn rpt-btn-outline"><i class="ti ti-printer"></i> Print</button>
            <div class="dropdown rpt-export">
                <button type="button" class="rpt-btn rpt-btn-white dropdown-toggle" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false">
                    <i class="ti ti-download"></i> Export CSV
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow border-0">
                    <li><a class="dropdown-item py-2 rpt-export-link" data-export="utilization" href="{{ $payload['export']['utilization'] }}">
                        <i class="ti ti-building-community me-2 text-primary"></i> Resource Usage CSV
                    </a></li>
                    <li><a class="dropdown-item py-2 rpt-export-link" data-export="reservations" href="{{ $payload['export']['reservations'] }}">
                        <i class="ti ti-calendar-event me-2 text-success"></i> Reservation Log CSV
                    </a></li>
                    <li><a class="dropdown-item py-2 rpt-export-link" data-export="invoices" href="{{ $payload['export']['invoices'] }}">
                        <i class="ti ti-receipt me-2 text-info"></i> Resource Invoices CSV
                    </a></li>
                    <li><a class="dropdown-item py-2 rpt-export-link" data-export="lecturers" href="{{ $payload['export']['lecturers'] }}">
                        <i class="ti ti-users me-2 text-warning"></i> Lecturer Fees CSV
                    </a></li>
                    <li><hr class="dropdown-divider my-1"></li>
                    <li><a class="dropdown-item py-2 rpt-export-link" data-export="hostel" href="{{ $payload['export']['hostel'] }}">
                        <i class="ti ti-home me-2 text-primary"></i> Hostel Stays CSV
                    </a></li>
                    <li><a class="dropdown-item py-2 rpt-export-link" data-export="canteen" href="{{ $payload['export']['canteen'] }}">
                        <i class="ti ti-chef-hat me-2 text-warning"></i> Canteen Orders CSV
                    </a></li>
                </ul>
            </div>
        </div>
    </div>

    <div class="rpt-filters-card mb-3">
        <div class="rpt-presets-row">
            <span class="rpt-preset-label"><i class="ti ti-calendar-time me-1"></i> Period:</span>
            <button type="button" class="rpt-preset-pill" data-preset="today">Today</button>
            <button type="button" class="rpt-preset-pill" data-preset="week">This Week</button>
            <button type="button" class="rpt-preset-pill" data-preset="month">This Month</button>
            <button type="button" class="rpt-preset-pill" data-preset="last30">Last 30 Days</button>
            <button type="button" class="rpt-preset-pill" data-preset="quarter">This Quarter</button>
        </div>
        <form id="rpt-filter-form">
            <input type="hidden" name="usage_filter" id="usage_filter" value="{{ $filters['usage_filter'] ?? 'all' }}">
            <div class="rpt-filter-grid">
                <div class="rpt-filter-item">
                    <label for="from_date"><i class="ti ti-calendar me-1"></i>From</label>
                    <input type="date" name="from_date" id="from_date" class="form-control" value="{{ $filters['from_date'] }}">
                </div>
                <div class="rpt-filter-item">
                    <label for="to_date"><i class="ti ti-calendar me-1"></i>To</label>
                    <input type="date" name="to_date" id="to_date" class="form-control" value="{{ $filters['to_date'] }}">
                </div>
                <div class="rpt-filter-item">
                    <label for="location_id"><i class="ti ti-map-pin me-1"></i>Location</label>
                    <x-rm-select id="location_id" name="location_id" placeholder="All locations" :value="(string) ($filters['location_id'] ?? '')" :selected-label="$selectedLocation->name ?? 'All locations'"
                        :options="collect([['value' => '', 'label' => 'All locations']])->concat($locations->map(fn ($location) => ['value' => (string) $location->id, 'label' => $location->name]))->all()" />
                </div>
                <div class="rpt-filter-item">
                    <label for="resource_category_id"><i class="ti ti-category me-1"></i>Resource Category</label>
                    <x-rm-select id="resource_category_id" name="resource_category_id" placeholder="All Categories" :value="(string) ($filters['resource_category_id'] ?? '')" :selected-label="$selectedCategory->name ?? 'All Categories'"
                        :options="collect([['value' => '', 'label' => 'All Categories']])->concat($categories->map(fn ($category) => ['value' => (string) $category->id, 'label' => $category->name]))->all()" />
                </div>
                <div class="rpt-filter-item">
                    <label for="status"><i class="ti ti-list-check me-1"></i>Booking Status</label>
                    <x-rm-select id="status" name="status" placeholder="All statuses" :value="(string) ($filters['status'] ?? '')" :selected-label="$selectedStatus?->label() ?? 'All statuses'"
                        :options="collect([['value' => '', 'label' => 'All statuses']])->concat(collect($statuses)->map(fn ($status) => ['value' => $status->value, 'label' => $status->label()]))->all()" />
                </div>
                <div class="rpt-filter-item rpt-filter-search">
                    <label for="search"><i class="ti ti-search me-1"></i>Search Bookings</label>
                    <div class="input-group rpt-search-group">
                        <span class="input-group-text"><i class="ti ti-search"></i></span>
                        <input type="search" name="search" id="search" class="form-control" value="{{ $filters['search'] }}" placeholder="Reference, purpose, or requester" autocomplete="off">
                    </div>
                </div>
                <div class="rpt-filter-actions">
                    <button type="submit" class="btn btn-primary px-3"><i class="ti ti-filter me-1"></i>Apply</button>
                    <button type="button" id="rpt-clear" class="btn btn-light border px-3" @disabled(! $payload['has_filters']) title="Reset filters"><i class="ti ti-rotate-clockwise"></i></button>
                </div>
            </div>
            <div class="small text-muted mt-2">
                Date range and Location apply across all tabs (including Finance, Hostel, and Canteen). Category, Status, and Search narrow Resource and Booking analytics.
            </div>
        </form>
    </div>

    <div class="rpt-calc-wrapper">
        <button class="rpt-note-pill-btn collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#calcMethodologyCollapse" aria-expanded="false" aria-controls="calcMethodologyCollapse">
            <i class="ti ti-info-circle"></i>
            <span>How Metrics Are Calculated</span>
        </button>
        <div class="collapse mt-2" id="calcMethodologyCollapse">
            <div class="rpt-calc-note">
                <div class="d-flex align-items-center justify-content-between mb-3 pb-2 border-bottom">
                    <span class="fw-bold text-dark fs-6"><i class="ti ti-calculator me-1 text-primary"></i> Metric Definitions</span>
                    <button type="button" class="btn-close btn-sm" data-bs-toggle="collapse" data-bs-target="#calcMethodologyCollapse" aria-label="Close"></button>
                </div>
                <div class="rpt-calc-grid">
                    <div class="rpt-calc-box">
                        <div class="rpt-calc-title"><i class="ti ti-clock-hour-4 text-primary"></i> Confirmed Hours &amp; Working-Day Load</div>
                        <code class="rpt-calc-formula">Booked Hours / ((Working Days − Lock Days) × 8h)</code>
                        <p class="rpt-calc-desc">Counts only approved, confirmed, in-progress, and completed bookings (excluding cancelled, rejected, expired, and weekend days unless a weekend-only range is chosen).</p>
                    </div>
                    <div class="rpt-calc-box">
                        <div class="rpt-calc-title"><i class="ti ti-check text-success"></i> Approval Rate &amp; Turnaround</div>
                        <code class="rpt-calc-formula">Confirmed / (Confirmed + Cancelled + Rejected + Expired)</code>
                        <p class="rpt-calc-desc">Approval rate measures decided requests. Turnaround reports average and median hours from submission to approval; overdue flags pending requests waiting over 24h.</p>
                    </div>
                    <div class="rpt-calc-box">
                        <div class="rpt-calc-title"><i class="ti ti-arrows-diff text-info"></i> Period-over-Period Trend</div>
                        <code class="rpt-calc-formula">Current Period vs. Preceding Equal Period</code>
                        <p class="rpt-calc-desc">Overview KPI badges compare the selected window against the immediately preceding window of the same length (e.g. last 30 days vs. prior 30 days).</p>
                    </div>
                    <div class="rpt-calc-box">
                        <div class="rpt-calc-title"><i class="ti ti-receipt text-warning"></i> Finance &amp; Hostel Scope</div>
                        <code class="rpt-calc-formula">Revenue (Invoices) · Outgoing (Lecturer Payables)</code>
                        <p class="rpt-calc-desc">Finance tracks both incoming resource invoices and outgoing lecturer payables. Hostel reports exclude cancelled/rejected stays and compare live occupancy against bed capacity.</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="position-relative">
        <div id="rpt-loading" class="rpt-loading" hidden>Updating analysis…</div>
        <div id="rpt-results">{!! $payload['html'] !!}</div>
    </div>
</div>
@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script src="{{ asset('js/resource-select.js') }}?v=2"></script>
<script src="{{ asset('js/cu-dropdowns.js') }}?v=4"></script>
<script>
window.RPTIndex = {
    url: @json(route('reports.index')),
    feed: @json(route('reports.feed')),
    charts: @json($payload['charts']),
    export: @json($payload['export']),
    filters: @json($payload['filters']),
    period: @json($data['period']),
};
</script>
<script src="{{ asset('js/reports.js') }}?v=6"></script>
@endpush
