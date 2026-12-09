@extends('layouts.app')

@section('title', 'Resource Rates')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/create-user.css') }}?v=15">
<link rel="stylesheet" href="{{ asset('css/reservation-index.css') }}?v=18">
<link rel="stylesheet" href="{{ asset('css/resource-calendar.css') }}?v=38">
<link rel="stylesheet" href="{{ asset('css/resource-payments.css') }}?v=49">
<link rel="stylesheet" href="{{ asset('css/billing-ui.css') }}?v=5">
<link rel="stylesheet" href="{{ asset('css/dashboard-role.css') }}?v={{ @filemtime(public_path('css/dashboard-role.css')) ?: time() }}">
@endpush

@section('content')
@php
    $locationOptions = collect([['value' => '', 'label' => 'All locations']])->concat($locations->map(fn ($location) => [
        'value' => (string) $location->id,
        'label' => $location->name,
    ]))->values();
    $categoryOptions = $categories->map(fn ($category) => [
        'value' => (string) $category->id,
        'label' => $category->name,
    ])->values();
    $typeOptions = $types->map(fn ($type) => [
        'value' => (string) $type->id,
        'label' => $type->name,
        'category' => (string) $type->resource_category_id,
    ])->values();
    $oldLocation = (string) old('location_id', '');
    $oldCategory = (string) old('resource_category_id', '');
    $oldType = (string) old('resource_type_id', '');
    $oldLocationLabel = $locationOptions->firstWhere('value', $oldLocation)['label'] ?? 'All locations';
    $oldCategoryLabel = $categoryOptions->firstWhere('value', $oldCategory)['label'] ?? 'Select category';
    $oldTypeLabel = $typeOptions->firstWhere('value', $oldType)['label'] ?? 'Select type';
    $catalogCategoryOptions = collect([['value' => '', 'label' => 'All categories']])->concat($categoryOptions)->all();
    $catalogTypeOptions = collect([['value' => '', 'label' => 'All types']])->concat($typeOptions->map(fn ($type) => ['value' => $type['value'], 'label' => $type['label']]))->all();
    $activeTab = session('rr_tab') === 'history' ? 'history' : 'rates';
@endphp
<div class="container-fluid mt-4 rsv-page rp-page rr-admin" data-rr-tab="{{ $activeTab }}" data-catalog-location="{{ $catalogLocation }}" data-density="comfortable" data-bulk-status-url="{{ route('payments.rates.bulk-status') }}" data-bulk-adjust-url="{{ route('payments.rates.bulk-adjust') }}">
    <header class="rd-hero rr-dashboard-page-heading">
        <div class="rd-hero__copy">
            <nav class="billing-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('payments.resources') }}">Billing</a><span aria-hidden="true">›</span><span>Rates</span></nav>
            <h1>Resource Rates</h1>
            <p class="rd-hero__sub">Set daily and half-day rates by location, resource category, and resource type.</p>
        </div>
        <nav class="rd-hero__actions" aria-label="Rate page actions">
            <a href="#rr-add-rate" class="rd-btn rd-btn--solid rr-hero-add-rate" data-rr-open-rate-form><i class="ti ti-plus" aria-hidden="true"></i> Add rate</a>
            <a href="{{ route('payments.resources') }}" class="rd-btn rd-btn--outline rr-back-link"><i class="ti ti-receipt" aria-hidden="true"></i> Back to invoicing</a>
        </nav>
    </header>

    @if(session('success'))
        <div class="alert alert-success rsv-auto-alert" role="status">{{ session('success') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger rsv-auto-alert" role="alert">
            <ul class="mb-0">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <nav class="rr-tabs" aria-label="Resource rate sections">
        <a href="#rr-rates" @class(['is-active' => $activeTab === 'rates']) @if($activeTab === 'rates') aria-current="page" @endif>Rates</a>
        <a href="#rr-history" @class(['is-active' => $activeTab === 'history']) @if($activeTab === 'history') aria-current="page" @endif>History</a>
    </nav>

    <div class="rr-stats rc-cards">
        <a class="rc-card rr-stat-link" href="{{ route('payments.rates.index', ['catalog_status' => 'all']) }}">
            <span class="rc-card-icon" aria-hidden="true"><i class="ti ti-list-details"></i></span>
            <div class="rc-card-label">Rates</div>
            <div class="rc-card-value">{{ number_format($rateCount) }}</div>
        </a>
        <a class="rc-card rr-stat-link" href="{{ route('payments.rates.index', ['catalog_status' => 'active']) }}">
            <span class="rc-card-icon" aria-hidden="true"><i class="ti ti-circle-check"></i></span>
            <div class="rc-card-label">Active rates</div>
            <div class="rc-card-value" id="rr-active-rates">{{ number_format($activeRateCount) }}</div>
        </a>
        <div class="rc-card" style="--stat-color:#d97706;--stat-icon-bg:#fff4e5">
            <span class="rc-card-icon" aria-hidden="true"><i class="ti ti-chart-bar"></i></span>
            <div class="rc-card-label">Average daily rate</div>
            <div class="rc-card-value rr-stat-money">LKR {{ number_format((float) $averageDailyRate, 2) }}</div>
        </div>
        <div class="rc-card" style="--stat-color:#1769c2;--stat-icon-bg:#e8f0fa">
            <span class="rc-card-icon" aria-hidden="true"><i class="ti ti-clock"></i></span>
            <div class="rc-card-label">Last updated</div>
            <div class="rc-card-value rr-stat-date">{{ $lastRateUpdated ? \Illuminate\Support\Carbon::parse($lastRateUpdated)->format('d M Y') : '—' }}</div>
        </div>
    </div>

    <section class="card border-0 rsv-panel mb-4 rr-management rr-add-rate-card" id="rr-add-rate" aria-labelledby="rr-add-rate-title">
        <div class="rr-catalog-heading">
            <div><span class="rp-title-icon"><i class="ti ti-tag" aria-hidden="true"></i></span><div><h2 class="rr-section-title" id="rr-add-rate-title">Add resource rate</h2><p class="rr-muted">Set location, category, resource type, and pricing.</p></div></div>
        </div>
        <div class="card-body">
            <form method="POST" action="{{ route('payments.rates.store') }}" class="rr-fields rr-add-fields" novalidate>
                @csrf
                <div class="rr-field">
                    <label class="form-label" for="rr-location">Location</label>
                    <x-rm-select id="rr-location" name="location_id" placeholder="All locations" :value="$oldLocation" :selected-label="$oldLocationLabel" :options="$locationOptions->all()" />
                    <p class="rr-field-error"></p>
                </div>
                <div class="rr-field">
                    <label class="form-label" for="rr-resource-category">Resource category <span class="text-danger">*</span></label>
                    <x-rm-select id="rr-resource-category" name="resource_category_id" placeholder="Select category" :value="$oldCategory" :selected-label="$oldCategoryLabel" :options="$categoryOptions->all()" data-rr-required required />
                    <p class="rr-field-error"></p>
                </div>
                <div class="rr-field">
                    <label class="form-label" for="rr-type">Resource type <span class="text-danger">*</span></label>
                    <x-rm-select id="rr-type" name="resource_type_id" placeholder="Select type" :value="$oldType" :selected-label="$oldTypeLabel" :options="$oldCategory ? $typeOptions->where('category', $oldCategory)->values()->all() : []" data-rr-required required />
                    <p class="rr-field-error"></p>
                </div>
                <div class="rr-field">
                    <label class="form-label" for="rr-daily">Daily rate (LKR) <span class="text-danger">*</span> <small class="rr-time-hint">09:00 – 17:00</small></label>
                    <div class="rr-currency-field"><span aria-hidden="true">LKR</span><input id="rr-daily" type="text" inputmode="decimal" name="daily_rate" class="form-control rr-currency-input" min="0.01" step="0.01" value="{{ old('daily_rate') }}" required data-rr-required aria-describedby="rr-daily-error"></div>
                    <p class="rr-field-error{{ $errors->has('daily_rate') ? ' is-visible' : '' }}" id="rr-daily-error">{{ $errors->first('daily_rate') }}</p>
                </div>
                <div class="rr-field">
                    <label class="form-label" for="rr-half-day">Half-day rate (LKR) <span class="text-danger">*</span> <small class="rr-time-hint">09:00–13:00 / 13:00–17:00</small></label>
                    <div class="rr-currency-field"><span aria-hidden="true">LKR</span><input id="rr-half-day" type="text" inputmode="decimal" name="half_day_rate" class="form-control rr-currency-input" min="0.01" step="0.01" value="{{ old('half_day_rate') }}" required data-rr-required aria-describedby="rr-half-day-error"></div>
                    <p class="rr-field-error{{ $errors->has('half_day_rate') ? ' is-visible' : '' }}" id="rr-half-day-error">{{ $errors->first('half_day_rate') }}</p>
                </div>
                <div class="rr-field">
                    <label class="form-label" for="rr-status">Status</label>
                    <x-rm-select id="rr-status" name="status" placeholder="Active" :value="old('status', 'active')" :selected-label="old('status', 'active') === 'inactive' ? 'Inactive' : 'Active'" :options="[['value' => 'active', 'label' => 'Active'], ['value' => 'inactive', 'label' => 'Inactive']]" />
                </div>
                <div class="rr-field rr-field-action">
                    <button type="submit" class="btn btn-primary rr-submit rr-submit-rate">Save rate</button>
                </div>
            </form>
        </div>
    </section>

    <section class="card border-0 rsv-panel mb-4 rr-catalog-panel" id="rr-rates">
        <div class="card-body">
            <div class="rr-catalog-heading">
                <div>
                    <span class="rp-title-icon"><i class="ti ti-list-details"></i></span>
                    <div><h2 class="rr-section-title">Rate catalog</h2>
                    <p class="rr-muted">Search and manage daily and half-day rates by location, category, and type.</p></div>
                </div>
                <div class="rr-import-actions">
                    <a href="{{ route('payments.rates.sample') }}" class="btn rr-export-btn"><i class="ti ti-download"></i> Sample CSV</a>
                    <form method="POST" action="{{ route('payments.rates.import') }}" enctype="multipart/form-data" class="rr-import-form">
                        @csrf
                        <input type="file" name="rate_card" id="rr-import-file" accept=".csv,text/csv" hidden required>
                        <button type="button" class="btn rr-export-btn" id="rr-import-trigger"><i class="ti ti-upload"></i> Import CSV</button>
                    </form>
                </div>
            </div>
            <form method="GET" action="{{ route('payments.rates.index') }}" class="rr-catalog-filters" data-rr-catalog-search>
                <div class="rr-field rr-rate-search"><label class="form-label" for="rr-rate-search">Search</label><div class="input-group rsv-search-group rp-search-group"><span class="input-group-text"><i class="ti ti-search"></i></span><input id="rr-rate-search" type="search" name="catalog_search" class="form-control" placeholder="Search rates" value="{{ $catalogSearch }}" autocomplete="off"></div></div>
                <div class="rr-field"><label class="form-label" for="rr-category-filter">Resource category</label><x-rm-select id="rr-category-filter" name="catalog_category" placeholder="All categories" :value="$catalogCategory ?? ''" :options="$catalogCategoryOptions" /></div>
                <div class="rr-field"><label class="form-label" for="rr-type-filter">Resource type</label><x-rm-select id="rr-type-filter" name="catalog_type" placeholder="All types" :value="$catalogType ?? ''" :options="$catalogTypeOptions" /></div>
                <div class="rr-field"><label class="form-label" for="rr-status-filter">Status</label><x-rm-select id="rr-status-filter" name="catalog_status" placeholder="Active" :value="$catalogStatus ?? 'active'" :options="[['value' => 'active', 'label' => 'Active'], ['value' => 'all', 'label' => 'All statuses'], ['value' => 'inactive', 'label' => 'Inactive']]" /></div>
                <div class="rr-field"><label class="form-label" for="rr-per-page">Rows per page</label><select id="rr-per-page" name="catalog_per_page" class="form-select"><option value="10" @selected($catalogPerPage === 10)>10</option><option value="25" @selected($catalogPerPage === 25)>25</option><option value="50" @selected($catalogPerPage === 50)>50</option></select></div>
                <div class="rr-field rr-catalog-actions">
                    <label class="form-label rr-field-spacer" for="rr-clear-filters">&nbsp;</label>
                    <div class="rr-catalog-actions-row">
                        <button id="rr-clear-filters" type="button" class="rsv-filter-btn rsv-filter-clear" @disabled($catalogSearch === '' && ($catalogCategory ?? '') === '' && ($catalogType ?? '') === '' && ($catalogStatus ?? 'active') === 'active' && $catalogLocation === '')>Clear</button>
                        <button id="rr-density-toggle" type="button" class="btn rr-export-btn rr-density-toggle" aria-pressed="false" title="Toggle table density">Comfortable</button>
                        <button id="rr-export-csv" type="button" class="btn rr-export-btn" aria-label="Export CSV"><i class="ti ti-download"></i> Export CSV</button>
                    </div>
                </div>
            </form>
            <div id="rr-rate-catalog" class="rr-history-body">
                @include('payments.partials.rate-catalog')
            </div>
        </div>
    </section>

    <section class="card border-0 rsv-panel mb-4 rr-management" id="rr-history">
        <div class="card-body">
            <h2 class="rr-section-title">Rate change history</h2>
            <p class="rr-muted mb-3">Rate create, update, activate, and deactivate records.</p>
            <div id="rr-rate-history" class="rr-history-body">
                @include('payments.partials.rate-history')
            </div>
        </div>
    </section>
</div>

<div class="modal fade rsv-modal rr-modal-md rr-import-preview" id="rr-import-preview-modal" tabindex="-1" aria-labelledby="rr-import-preview-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl">
        <div class="modal-content">
            <div class="modal-header"><div><h2 class="modal-title h5" id="rr-import-preview-title">Review rate import</h2><p class="rr-muted mb-0" id="rr-import-summary">Check the rows before importing.</p></div><button type="button" class="rsv-modal-close" data-bs-dismiss="modal" aria-label="Close import preview"><i class="ti ti-x" aria-hidden="true"></i></button></div>
            <div class="modal-body"><div class="table-responsive"><table class="table rsv-table"><thead><tr><th>Row</th><th>Location</th><th>Resource</th><th>Daily</th><th>Half-day</th><th>Validation</th></tr></thead><tbody id="rr-import-preview-rows"></tbody></table></div></div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="rr-import-valid">Import valid rows</button></div>
        </div>
    </div>
</div>

<div class="modal fade rsv-modal rr-modal-md" id="rr-adjust-modal" tabindex="-1" aria-labelledby="rr-adjust-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
        <div class="modal-header"><div><h2 class="modal-title h5" id="rr-adjust-title">Preview rate adjustment</h2><p class="rr-muted mb-0">Review the new daily and half-day rates before saving.</p></div><button type="button" class="rsv-modal-close" data-bs-dismiss="modal" aria-label="Close rate adjustment preview"><i class="ti ti-x" aria-hidden="true"></i></button></div>
        <div class="modal-body"><label class="form-label" for="rr-adjust-percent">Adjustment percentage</label><input type="number" class="form-control" id="rr-adjust-percent" min="-99.99" max="1000" step="0.01" value="0"><p class="rr-field-error" id="rr-adjust-error"></p><div class="table-responsive mt-3"><table class="table rsv-table"><thead><tr><th>Resource</th><th>Old daily</th><th>New daily</th><th>Old half-day</th><th>New half-day</th></tr></thead><tbody id="rr-adjust-preview"></tbody></table></div></div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="rr-adjust-confirm">Apply adjustment</button></div>
    </div></div>
</div>

<div class="modal fade rsv-modal rr-modal-md" id="rr-rate-modal" tabindex="-1" aria-labelledby="rr-edit-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" id="rr-rate-edit-form" class="modal-content" enctype="multipart/form-data" novalidate>
            @csrf
            @method('PUT')
            <div class="modal-header">
                <h2 class="modal-title h5" id="rr-edit-title">Edit rate</h2>
                <button type="button" class="rsv-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="ti ti-x"></i></button>
            </div>
            <div class="modal-body">
                <div class="rr-fields rr-add-fields">
                <div class="rr-field"><label class="form-label" for="rr-edit-location">Location</label><x-rm-select id="rr-edit-location" name="location_id" placeholder="All locations" value="" selected-label="All locations" :options="$locationOptions->all()" /><p class="rr-field-error"></p></div>
                <div class="rr-field"><label class="form-label" for="rr-edit-category">Resource category <span class="text-danger">*</span></label><x-rm-select id="rr-edit-category" name="resource_category_id" placeholder="Select category" value="" selected-label="Select category" :options="$categoryOptions->all()" data-rr-required required /><p class="rr-field-error"></p></div>
                <div class="rr-field"><label class="form-label" for="rr-edit-type">Resource type <span class="text-danger">*</span></label><x-rm-select id="rr-edit-type" name="resource_type_id" placeholder="Select type" value="" selected-label="Select type" :options="[]" data-rr-required required /><p class="rr-field-error"></p></div>
                <div class="rr-field"><label class="form-label" for="rr-edit-daily">Daily rate (LKR) <span class="text-danger">*</span> <small class="rr-time-hint">09:00 – 17:00</small></label><div class="rr-currency-field"><span aria-hidden="true">LKR</span><input id="rr-edit-daily" type="text" inputmode="decimal" name="daily_rate" class="form-control rr-currency-input" required data-rr-required></div><p class="rr-field-error"></p></div>
                <div class="rr-field"><label class="form-label" for="rr-edit-half-day">Half-day rate (LKR) <span class="text-danger">*</span> <small class="rr-time-hint">09:00–13:00 / 13:00–17:00</small></label><div class="rr-currency-field"><span aria-hidden="true">LKR</span><input id="rr-edit-half-day" type="text" inputmode="decimal" name="half_day_rate" class="form-control rr-currency-input" required data-rr-required></div><p class="rr-field-error"></p></div>
                <div class="rr-field"><label class="form-label" for="rr-edit-status">Status</label><x-rm-select id="rr-edit-status" name="status" placeholder="Active" value="active" selected-label="Active" :options="[['value' => 'active', 'label' => 'Active'], ['value' => 'inactive', 'label' => 'Inactive']]" /></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save rate</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade rsv-modal rr-modal-sm" id="rr-info-modal" tabindex="-1" aria-labelledby="rr-info-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <span class="rsv-modal-icon" aria-hidden="true"><i class="ti ti-info-circle"></i></span>
                <div>
                    <h2 class="modal-title h5" id="rr-info-title">Change details</h2>
                    <p class="rsv-modal-sub mb-0" id="rr-info-sub"></p>
                </div>
                <button type="button" class="rsv-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="ti ti-x"></i></button>
            </div>
            <div class="modal-body">
                <div class="rsv-details" id="rr-info-details"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade rsv-modal rr-modal-sm" id="rr-confirm-modal" tabindex="-1" aria-labelledby="rr-confirm-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <span class="rsv-modal-icon" aria-hidden="true"><i class="ti ti-alert-triangle"></i></span>
                <div>
                    <h2 class="modal-title h5" id="rr-confirm-title">Confirm?</h2>
                </div>
                <button type="button" class="rsv-modal-close" data-bs-dismiss="modal" aria-label="Close"><i class="ti ti-x"></i></button>
            </div>
            <div class="modal-body">
                <p class="mb-0" id="rr-confirm-text"></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="rr-confirm-submit">Confirm</button>
            </div>
        </div>
    </div>
</div>

@endsection

@push('scripts')
<script type="application/json" id="rr-catalog">@json(['types' => $typeOptions, 'categories' => $categoryOptions, 'locations' => $locationOptions])</script>
<script src="{{ asset('js/resource-select.js') }}?v=3"></script>
<script src="{{ asset('js/resource-rates.js') }}?v=26"></script>
<script src="{{ asset('js/billing-ui.js') }}?v=2"></script>
@endpush

