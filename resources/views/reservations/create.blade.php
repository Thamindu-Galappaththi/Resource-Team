@extends('layouts.app')

@php
    $sltCreate = auth()->user()?->usesSltEmployeeWorkspace();
    $createTitle = isset($reservation)
        ? ($sltCreate ? 'Edit Normal Reservation' : 'Edit Reservation')
        : ($sltCreate ? 'Create Normal Reservation' : 'Create Reservation');
@endphp
@section('title', $createTitle)

@push('styles')
<link rel="stylesheet" href="{{ asset('css/create-user.css') }}?v=15">
<link rel="stylesheet" href="{{ asset('css/reservation-create.css') }}?v=10">
<link rel="stylesheet" href="{{ asset('css/special-approval.css') }}?v=2">
@endpush

@section('content')
@php
    $timeStartForType = old('start_time', $prefillStart ?? request('start_time', ''));
    $timeEndForType = old('end_time', $prefillEnd ?? request('end_time', ''));
    $derivedBookingType = match ([$timeStartForType, $timeEndForType]) {
        ['09:00', '17:00'] => 'full_day',
        ['09:00', '13:00'] => 'half_day_morning',
        ['13:00', '17:00'] => 'half_day_afternoon',
        default => '',
    };
    $prefillBookingType = old('booking_type', $reservation->booking_type ?? $derivedBookingType);
    $bookingTypeOptions = [
        ['value' => '', 'label' => 'Select a time range'],
        ['value' => 'full_day', 'label' => 'Full day · 09:00–17:00'],
        ['value' => 'half_day_morning', 'label' => 'Half day morning · 09:00–13:00'],
        ['value' => 'half_day_afternoon', 'label' => 'Half day afternoon · 13:00–17:00'],
    ];
    $bookingTypeLabel = collect($bookingTypeOptions)->firstWhere('value', $prefillBookingType)['label'] ?? 'Select a time range';
@endphp
<div class="container-fluid mt-4 rv-page">
    <div class="rv-header">
        <div>
            <h1 class="rv-title">{{ $createTitle }}</h1>
            <p class="rv-subtitle mb-0">{{ isset($reservation) ? ($reservation->needsRequesterChanges() ? 'Update the details the approver asked for, then resubmit for approval.' : 'Update this request and keep it in the approval queue.') : 'Select a resource, date, and time. Overlapping bookings are blocked automatically.' }}</p>
        </div>
        @if(auth()->user()?->usesSltEmployeeWorkspace())
            @if(isset($reservation))
                <a href="{{ route('reservations.mine') }}" class="btn rv-back"><i class="ti ti-arrow-left me-1"></i>Back to My Normal Requests</a>
            @endif
        @else
            <a href="{{ route('reservations.index') }}" class="btn rv-back"><i class="ti ti-arrow-left me-1"></i>Existing Reservations</a>
        @endif
    </div>

    <div class="alert alert-info d-flex align-items-start gap-2" role="note">
        <i class="ti ti-info-circle mt-1" aria-hidden="true"></i>
        <div>
            Hostel bookings use check-in and check-out dates instead of start and end times, so create them separately from Hostel Reservations.
            @can('createHostel', \App\Models\Reservation::class)
                <a href="{{ route('hostel.create') }}" class="alert-link">Create a hostel reservation</a>.
            @endcan
        </div>
    </div>

    @if($errors->any())
        <div class="alert alert-danger rv-auto-alert" role="alert">
            {{ $errors->first() }}
        </div>
    @endif
    @if(isset($reservation) && $reservation->needsRequesterChanges())
        <div class="alert alert-warning" role="status">
            <strong>Approver comment:</strong>
            {{ $reservation->latestChangeRequestComment() ?: 'Please update this request and resubmit it.' }}
        </div>
    @endif
    <div id="rv-flash" class="alert rv-auto-alert d-none" role="status"></div>

    <form method="POST" action="{{ isset($reservation) ? route('reservations.update', $reservation) : route('reservations.store') }}" id="reservationForm" enctype="multipart/form-data">
        @csrf
        @if(isset($reservation))
            @method('PUT')
        @endif

        <section class="rv-card">
            <h2 class="rv-card-title"><i class="ti ti-calendar-plus"></i> Reservation request</h2>

            <div class="rv-block">
                <h3 class="rv-block-title"><i class="ti ti-packages"></i> Resource</h3>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="location_id">Location <span class="text-danger">*</span></label>
                        <x-rm-select id="location_id" name="location_id" class="{{ $errors->has('location_id') ? 'is-invalid' : '' }}"
                            placeholder="Select a location" :required="true" :value="(string) ($prefillLocationId ?? '')"
                            :options="collect([['value' => '', 'label' => 'Select a location']])->concat($lookups['locations']->map(fn ($location) => ['value' => (string) $location->id, 'label' => $location->name]))->all()" />
                        @error('location_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="category_id">Resource category <span class="text-danger">*</span></label>
                        <x-rm-select id="category_id" name="category_id" multiple array-name="category_ids[]" class="{{ $errors->has('category_id') ? 'is-invalid' : '' }}"
                            placeholder="Select categories" :required="true" :value="(string) ($prefillCategoryId ?? '')"
                            :values="$prefillCategoryIds ?? []"
                            :options="[['value' => '', 'label' => 'Select categories']]" />
                        @error('category_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="resource_id">Resource <span class="text-danger">*</span></label>
                        <x-rm-select id="resource_id" name="resource_id" multiple array-name="resource_ids[]" class="{{ $errors->has('resource_id') ? 'is-invalid' : '' }}"
                            placeholder="Select resources" :required="true" :value="(string) ($prefillResourceId ?? '')"
                            :values="$prefillResourceIds ?? []"
                            :options="[['value' => '', 'label' => 'Select resources']]" />
                        @error('resource_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                </div>
            </div>

            <div class="rv-block">
                <h3 class="rv-block-title"><i class="ti ti-calendar-event"></i> Schedule</h3>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="reservation_date">Reservation date <span class="text-danger">*</span></label>
                        <input type="date" class="form-control @error('reservation_date') is-invalid @enderror" id="reservation_date" name="reservation_date" value="{{ $prefillDate }}" min="{{ $today }}" required>
                        @error('reservation_date')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-8">
                        <label class="form-label" for="booking_type">Booking type <span class="text-danger">*</span></label>
                        <x-rm-select id="booking_type" name="booking_type" class="{{ $errors->has('booking_type') ? 'is-invalid' : '' }}"
                            placeholder="Select a time range" :required="true" :value="(string) $prefillBookingType"
                            :selected-label="$bookingTypeLabel" :options="$bookingTypeOptions" />
                        @error('booking_type')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                        <input type="hidden" id="start_time" name="start_time" value="{{ $timeStartForType }}">
                        <input type="hidden" id="end_time" name="end_time" value="{{ $timeEndForType }}">
                    </div>
                    <div class="col-12">
                        <div id="holidayAlert" class="rv-status is-holiday" hidden></div>
                    </div>
                    <div class="col-12">
                        <div id="availabilityAlert" class="rv-status idle" role="status">
                            <i class="ti ti-info-circle"></i>
                            <span>Select a resource and time slot to check availability.</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="rv-block">
                <h3 class="rv-block-title"><i class="ti ti-notes"></i> Details</h3>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="title">Reservation name <span class="text-danger">*</span></label>
                        <input type="text" class="form-control @error('title') is-invalid @enderror" id="title" name="title" value="{{ old('title', $reservation->title ?? '') }}" maxlength="180" placeholder="e.g. Networking training" required>
                        @error('title')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="lecturer_name">Lecturer name <span class="text-muted">(optional)</span></label>
                        <input type="text" class="form-control @error('lecturer_name') is-invalid @enderror" id="lecturer_name" name="lecturer_name" value="{{ old('lecturer_name', $reservation->lecturer_name ?? '') }}" maxlength="150" placeholder="e.g. Mr. Kasun Perera">
                        @error('lecturer_name')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-8">
                        <label class="form-label" for="purpose">Purpose of Reservation <span class="text-danger">*</span></label>
                        <input type="text" class="form-control @error('purpose') is-invalid @enderror" id="purpose" name="purpose" value="{{ old('purpose', $reservation->purpose ?? '') }}" maxlength="500" placeholder="e.g. CCNA Batch 12 practical lab" required>
                        @error('purpose')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="attendee_count">Attendee count</label>
                        <input type="number" min="1" class="form-control" id="attendee_count" name="attendee_count" value="{{ old('attendee_count', $reservation->attendee_count ?? '') }}">
                    </div>
                </div>
            </div>

            <div class="rv-block">
                <h3 class="rv-block-title"><i class="ti ti-shield-lock"></i> Approval</h3>
                @include('reservations.partials.special-approval', ['reservation' => $reservation ?? null])
            </div>

            <div class="rv-actions">
                <button type="submit" class="rv-submit" id="submitReservation">{{ isset($reservation) ? ($reservation->needsRequesterChanges() ? 'Resubmit for approval' : 'Update reservation') : 'Submit for approval' }}</button>
            </div>
        </section>
    </form>
</div>
@endsection

@push('scripts')
<script src="{{ asset('js/resource-select.js') }}?v=4"></script>
<script src="{{ asset('js/cu-dropdowns.js') }}?v=4"></script>
<script>
window.RVCreate = {
    lookups: @json($lookups),
    holidays: @json($holidays),
    availabilityUrl: @json(route('reservations.availability')),
    prefillResourceId: @json($prefillResourceId ? (string) $prefillResourceId : null),
    prefillResourceIds: @json($prefillResourceIds ?? []),
    prefillLocationId: @json($prefillLocationId ? (string) $prefillLocationId : null),
    prefillCategoryId: @json($prefillCategoryId ? (string) $prefillCategoryId : null),
    prefillCategoryIds: @json($prefillCategoryIds ?? []),
    ignoreReservationId: @json(isset($reservation) ? $reservation->id : null),
};
</script>
<script src="{{ asset('js/reservation-create.js') }}?v=9"></script>
<script>
(() => {
    const selector = document.getElementById('booking_type');
    const ranges = { full_day: ['09:00', '17:00'], half_day_morning: ['09:00', '13:00'], half_day_afternoon: ['13:00', '17:00'] };
    const sync = () => {
        if (!selector?.value) return;
        const [start, end] = ranges[selector.value] || [];
        if (!start || !end) return;
        for (const [id, value] of [['start_time', start], ['end_time', end]]) {
            const field = document.getElementById(id);
            field.value = value;
            field.dispatchEvent(new Event('input', { bubbles: true }));
            field.dispatchEvent(new Event('change', { bubbles: true }));
        }
    };
    selector?.addEventListener('change', sync);
    sync();
})();
</script>
<script src="{{ asset('js/special-approval.js') }}?v=2"></script>
@endpush
