<div class="rr-bulk-toolbar" aria-label="Rate bulk actions">
    <span class="rr-selected-count" aria-live="polite">0 selected</span>
    <select class="form-select form-select-sm rr-bulk-action" aria-label="Choose a bulk rate action">
        <option value="">Bulk actions</option><option value="activate">Activate</option><option value="deactivate">Deactivate</option><option value="adjust">Adjust rates by %</option>
    </select>
    <button type="button" class="btn btn-sm btn-primary rr-bulk-apply" disabled>Apply</button>
</div>
<div class="table-responsive rr-rate-table-scroll">
    <table class="table rsv-table mb-0" id="rr-rate-table">
        <colgroup>
            <col style="width:44px"><col style="width:160px"><col style="width:160px"><col style="width:200px">
            <col style="width:160px"><col style="width:170px"><col style="width:210px"><col style="width:110px"><col style="width:140px">
        </colgroup>
        <thead>
            <tr>
                <th class="rr-select-column"><input type="checkbox" class="rr-select-all" aria-label="Select all rates on this page"></th>
                <th><button type="button" class="rr-sort" data-sort="1">Location</button></th>
                <th><button type="button" class="rr-sort" data-sort="2">Category</button></th>
                <th><button type="button" class="rr-sort" data-sort="3">Resource type</button></th>
                <th class="text-end"><button type="button" class="rr-sort" data-sort="4">Daily rate<br><small>09:00 – 17:00</small></button></th>
                <th class="text-end"><button type="button" class="rr-sort" data-sort="5">Half-day rate<br><small>09:00–13:00 / 13:00–17:00</small></button></th>
                <th><button type="button" class="rr-sort" data-sort="6">Effective</button></th>
                <th>Status</th><th>Actions</th>
            </tr>
        </thead>
        <tbody>
        @forelse($rates as $rate)
            @php
                $typeName = $rate->resourceType?->name ?: ($rate->resource_name ?: 'Resource type');
                $categoryName = $rate->resourceType?->category?->name ?: '—';
                $locationName = $rate->location?->name ?? 'All locations';
                $daily = (float) ($rate->daily_rate ?? $rate->base_fee);
                $halfDay = (float) ($rate->half_day_rate ?? $rate->base_fee);
            @endphp
            <tr data-rate data-rate-id="{{ $rate->id }}" data-name="{{ $typeName }}" data-daily="{{ $daily }}" data-half-day="{{ $halfDay }}" data-type="{{ $rate->resource_type_id }}" data-category="{{ $rate->resourceType?->resource_category_id }}" data-active="{{ $rate->is_active ? '1' : '0' }}">
                <td class="rr-select-column"><input type="checkbox" class="rr-select-rate" value="{{ $rate->id }}" aria-label="Select {{ $typeName }} rate"></td>
                <td data-label="Location">{{ $locationName }}</td>
                <td data-label="Category">{{ $categoryName }}</td>
                <td data-label="Resource type"><strong>{{ $typeName }}</strong></td>
                <td data-label="Daily rate" class="rr-money text-end">{{ $daily == 0 ? 'Free' : 'LKR '.number_format($daily, 2) }}</td>
                <td data-label="Half-day rate" class="rr-money text-end">{{ $halfDay == 0 ? 'Free' : 'LKR '.number_format($halfDay, 2) }}</td>
                <td data-label="Effective" class="text-nowrap">{{ $rate->effective_from?->format('d M Y') ?? '—' }} → {{ $rate->effective_to?->format('d M Y') ?? 'No end date' }}</td>
                <td data-label="Status">@if($rate->is_active)<span class="badge text-bg-success">Active</span>@else<span class="badge text-bg-secondary">Inactive</span>@endif</td>
                <td data-label="Actions" class="rsv-actions">
                    <div class="rr-actions">
                        <button type="button" class="btn btn-sm btn-outline-secondary rsv-icon-btn rr-edit-rate" title="Edit" aria-label="Edit {{ $typeName }} rate"
                            data-action="{{ route('payments.rates.update', $rate) }}" data-label="{{ $typeName }}"
                            data-location="{{ $rate->location_id ?? '' }}" data-location-label="{{ $locationName }}"
                            data-category="{{ $rate->resourceType?->resource_category_id }}" data-category-label="{{ $categoryName }}"
                            data-type="{{ $rate->resource_type_id }}" data-type-label="{{ $typeName }}"
                            data-active="{{ $rate->is_active ? '1' : '0' }}" data-daily="{{ $daily }}" data-half-day="{{ $halfDay }}"><i class="ti ti-edit" aria-hidden="true"></i></button>
                        @if($rate->is_active)
                            <form method="POST" action="{{ route('payments.rates.deactivate', $rate) }}" data-confirm-title="Deactivate this rate?" data-confirm-text="This rate will no longer be used for new invoices." data-confirm-button="Deactivate" data-confirm-kind="deactivate">@csrf @method('PATCH')<button class="btn btn-sm btn-outline-danger rsv-icon-btn" type="submit" title="Deactivate" aria-label="Deactivate {{ $typeName }} rate"><i class="ti ti-ban" aria-hidden="true"></i></button></form>
                        @else
                            <form method="POST" action="{{ route('payments.rates.activate', $rate) }}" data-confirm-title="Activate this rate?" data-confirm-text="Check that no other active rate exists for this location and type." data-confirm-button="Activate" data-confirm-kind="activate">@csrf @method('PATCH')<button class="btn btn-sm btn-outline-success rsv-icon-btn" type="submit" title="Activate" aria-label="Activate {{ $typeName }} rate"><i class="ti ti-circle-check" aria-hidden="true"></i></button></form>
                        @endif
                    </div>
                </td>
            </tr>
        @empty
            <tr class="rr-empty-row"><td colspan="9"><div class="billing-empty"><strong>{{ $rateCount ? 'No rates match those filters.' : 'No rates have been created.' }}</strong>@if(! $rateCount)<span>Start by adding pricing for a resource type.</span><div class="mt-3"><a class="btn btn-primary rr-new-rate" href="#rr-add-rate"><i class="ti ti-plus" aria-hidden="true"></i> Add rate</a></div>@endif</div></td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@include('payments.partials.history-pager', ['paginator' => $rates, 'section' => 'rate_catalog'])
