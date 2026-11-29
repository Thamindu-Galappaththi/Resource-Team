@extends('layouts.app')

@section('title', 'Edit Canteen Reservation')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/create-user.css') }}?v=15">
<link rel="stylesheet" href="{{ asset('css/canteen-dashboard.css') }}?v={{ @filemtime(public_path('css/canteen-dashboard.css')) ?: time() }}">
<link rel="stylesheet" href="{{ asset('css/canteen-pages.css') }}?v={{ @filemtime(public_path('css/canteen-pages.css')) ?: time() }}">
@endpush

@section('content')
<div class="container-fluid mt-4 cp-page">
    <div class="cp-simple-header">
        <div>
            <h1 class="cp-simple-title">Edit Canteen Reservation</h1>
            <p class="cp-simple-subtitle mb-0">{{ $reservation->reservation_ref }} · {{ $reservation->reservation_name }}</p>
        </div>
        @if(auth()->user()?->usesSltEmployeeWorkspace())
            <a href="{{ route('canteen.mine') }}" class="btn cp-simple-back"><i class="ti ti-arrow-left me-1"></i>Back to my canteen requests</a>
        @else
            <a href="{{ route('canteen.show', $reservation) }}" class="btn cp-simple-back"><i class="ti ti-arrow-left me-1"></i>Back to details</a>
        @endif
    </div>

    @if($errors->any())
        <div class="alert alert-danger cp-auto-alert" role="alert"><strong>Please check the form.</strong> Some details need your attention.</div>
    @endif

    <section class="cp-surface">
        <div class="cp-panel-heading">
            <h2 class="h5 mb-1">Reservation request</h2>
            <p class="text-muted small mb-0">Update the details before the canteen team reviews this request.</p>
        </div>
        <div class="cp-form-body">
            <form method="POST" action="{{ route('canteen.update', $reservation) }}">
                @include('canteen.reservations._form', ['reservation' => $reservation])
                <div class="d-flex flex-column-reverse flex-sm-row justify-content-end gap-2 pt-4 mt-2 border-top cp-form-actions">
                    <a href="{{ route('canteen.show', $reservation) }}" class="btn btn-outline-secondary">Cancel</a>
                    <button type="submit" class="btn btn-primary">Update reservation</button>
                </div>
            </form>
        </div>
    </section>
</div>
@endsection

@push('scripts')
<script src="{{ asset('js/resource-select.js') }}?v=2"></script>
<script src="{{ asset('js/cu-dropdowns.js') }}?v=4"></script>
<script src="{{ asset('js/canteen-ui.js') }}?v=5"></script>
@endpush
