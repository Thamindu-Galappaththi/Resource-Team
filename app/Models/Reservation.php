<?php

namespace App\Models;

use App\Enums\ReservationStatus;
use App\Enums\ReservationType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Reservation extends Model
{
    use HasFactory;

    protected $fillable = [
        'public_id',
        'reference',
        'requester_id',
        'created_by_user_id',
        'location_id',
        'type',
        'title',
        'description',
        'purpose',
        'lecturer_name',
        'special_approval',
        'attendee_count',
        'reservation_date',
        'start_time',
        'end_time',
        'booking_type',
        'status',
        'reminder_for_date',
        'submitted_at',
        'approved_at',
        'cancelled_at',
        'cancellation_reason',
        'approval_archived_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'reservation_date' => 'date',
            'reminder_for_date' => 'date',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'approval_archived_at' => 'datetime',
            'special_approval' => 'boolean',
        ];
    }

    public function documents(): HasMany
    {
        return $this->hasMany(ReservationDocument::class)->orderBy('id');
    }

    protected static function booted(): void
    {
        static::creating(function (self $reservation) {
            if (empty($reservation->public_id)) {
                $reservation->public_id = (string) Str::ulid();
            }

            if (empty($reservation->type)) {
                $reservation->type = ReservationType::STANDARD->value;
            }

            if (empty($reservation->reference)) {
                $code = $reservation->type === ReservationType::HOSTEL->value
                    ? config('hostel.reference_prefix', 'HST')
                    : null;
                $reservation->reference = self::generateReference($code);
            }

            if (empty($reservation->status)) {
                $reservation->status = ReservationStatus::DRAFT->value;
            }

            if (empty($reservation->title) && ! empty($reservation->purpose)) {
                $reservation->title = $reservation->purpose;
            }
        });
    }

    public static function generateReference(?string $code = null): string
    {
        $prefix = ($code ?? config('reservations.reference_prefix', 'RRS')).'-'.now()->format('Y');
        $query = self::query()->where('reference', 'like', $prefix.'-%');

        if (self::query()->getConnection()->transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        $latest = $query->orderByDesc('id')->value('reference');
        $sequence = 1;
        if ($latest) {
            $parts = explode('-', $latest);
            $sequence = ((int) ($parts[2] ?? 0)) + 1;
        }

        for ($offset = 0; $offset < 50; $offset++) {
            $reference = sprintf('%s-%06d', $prefix, $sequence + $offset);
            if (! self::query()->where('reference', $reference)->exists()) {
                return $reference;
            }
        }

        return sprintf('%s-%06d', $prefix, $sequence + 50);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReservationItem::class);
    }

    public function resourcePaymentInvoice(): HasOne
    {
        return $this->hasOne(ResourcePaymentInvoice::class);
    }

    public function hostelStay(): HasOne
    {
        return $this->hasOne(HostelStayDetail::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(ReservationStatusHistory::class)->orderBy('created_at');
    }

    public function statusEnum(): ReservationStatus
    {
        return ReservationStatus::from($this->status);
    }

    public function canBeCancelled(): bool
    {
        return in_array($this->status, ReservationStatus::cancellable(), true);
    }

    public function canBeEdited(): bool
    {
        return in_array($this->status, [
            ReservationStatus::PENDING_APPROVAL->value,
            ReservationStatus::CHANGES_REQUESTED->value,
        ], true);
    }

    public function needsRequesterChanges(): bool
    {
        return $this->status === ReservationStatus::CHANGES_REQUESTED->value;
    }

    public function latestChangeRequestComment(): ?string
    {
        $entry = $this->relationLoaded('statusHistory')
            ? $this->statusHistory
                ->sortByDesc('created_at')
                ->firstWhere('to_status', ReservationStatus::CHANGES_REQUESTED->value)
            : $this->statusHistory()
                ->where('to_status', ReservationStatus::CHANGES_REQUESTED->value)
                ->latest('id')
                ->first();

        return filled($entry?->reason) ? $entry->reason : null;
    }

    public function bookedItemStatusLabel($item = null): string
    {
        return $this->statusEnum()->label();
    }

    public function destinationUrl(bool $forApprover = false): string
    {
        if ($forApprover && $this->special_approval) {
            return route('approvals.special', ['search' => $this->reference]);
        }

        if (! $forApprover && $this->needsRequesterChanges()) {
            return $this->type === ReservationType::HOSTEL->value
                ? route('hostel.edit', $this)
                : route('reservations.edit', $this);
        }

        if ($this->type === ReservationType::HOSTEL->value) {
            return route('hostel.show', $this);
        }

        if ($forApprover) {
            return route('approvals.index', ['search' => $this->reference]);
        }

        return route('reservations.show', $this);
    }

    /** Calendar label for a hostel item, e.g. "Welisara Hostel · Ladies · 2 beds". */
    public function hostelItemLabel(ReservationItem $item): string
    {
        $name = $item->resource_name_snapshot ?: $item->resource?->name_model ?: 'Hostel';
        if ($this->type !== \App\Enums\ReservationType::HOSTEL->value) {
            return $name;
        }
        $beds = (int) round((float) $item->quantity);
        $group = config('hostel.bed_groups.'.$this->hostelStay?->bed_group.'.short');

        return implode(' · ', array_filter([$name, $group, $beds.' '.($beds === 1 ? 'bed' : 'beds')]));
    }

    /** Hostel rooms with the beds taken in each, e.g. "Welisara Ladies Room 01 (2 beds)". */
    public function bedAllocationLabel(): string
    {
        return $this->items
            ->filter(fn (ReservationItem $item) => filled($item->resource_name_snapshot))
            ->map(function (ReservationItem $item) {
                $beds = (int) round((float) $item->quantity);

                return $item->resource_name_snapshot.' ('.$beds.' '.($beds === 1 ? 'bed' : 'beds').')';
            })
            ->implode(', ');
    }

    public function resourceNames(): string
    {
        return $this->items
            ->pluck('resource_name_snapshot')
            ->filter()
            ->unique()
            ->implode(', ');
    }

    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->hidesHostelReservations()) {
            $query->where('type', '!=', ReservationType::HOSTEL->value);
        }

        if ($user->hasPermission('approvals.index')
            || $user->hasRole('developer', 'super_admin', 'admin', 'coordinator', 'management')) {
            return $query;
        }

        if ($user->hasRole('hostel_manager') || $user->hasPermission('hostel.manage')) {
            return $query->where(function (Builder $inner) use ($user) {
                $inner->where('type', ReservationType::HOSTEL->value)
                    ->orWhere('requester_id', $user->id)
                    ->orWhere('created_by_user_id', $user->id);
            });
        }

        return $query->where(function (Builder $inner) use ($user) {
            $inner->where('requester_id', $user->id)
                ->orWhere('created_by_user_id', $user->id);
        });
    }

    public function scopeForSpecialApprover(Builder $query, User $user): Builder
    {
        return match ($user->specialApprovalScope()) {
            'all' => $query,
            'hostel' => $query->where('type', ReservationType::HOSTEL->value),
            default => $query->where('type', '!=', ReservationType::HOSTEL->value),
        };
    }

    public function scopeSearch(Builder $query, ?string $search): Builder
    {
        if (! filled($search)) {
            return $query;
        }

        return $query->where(function (Builder $inner) use ($search) {
            $inner->where('reference', 'like', '%'.$search.'%')
                ->orWhere('title', 'like', '%'.$search.'%')
                ->orWhere('purpose', 'like', '%'.$search.'%')
                ->orWhereHas('requester', fn (Builder $user) => $user->where('name', 'like', '%'.$search.'%'))
                ->orWhereHas('hostelStay', fn (Builder $stay) => $stay->where('guest_name', 'like', '%'.$search.'%')
                    ->orWhere('employee_ids', 'like', '%'.$search.'%'))
                ->orWhereHas('items', fn (Builder $item) => $item->where('resource_name_snapshot', 'like', '%'.$search.'%'));
        });
    }

    public function scopeFilter(Builder $query, array $filters): Builder
    {
        if (($filters['status'] ?? null) !== null && $filters['status'] !== '') {
            $query->where('status', $filters['status']);
        }

        if (($filters['location_id'] ?? null) !== null && $filters['location_id'] !== '') {
            $query->where('location_id', $filters['location_id']);
        }

        if (($filters['from_date'] ?? null) !== null && $filters['from_date'] !== '') {
            $query->whereDate('reservation_date', '>=', $filters['from_date']);
        }

        if (($filters['to_date'] ?? null) !== null && $filters['to_date'] !== '') {
            $query->whereDate('reservation_date', '<=', $filters['to_date']);
        }

        if (($filters['resource_id'] ?? null) !== null && $filters['resource_id'] !== '') {
            $query->whereHas('items', fn (Builder $item) => $item->where('resource_id', $filters['resource_id']));
        }

        if (($filters['resource_category_id'] ?? null) !== null && $filters['resource_category_id'] !== '') {
            $query->whereHas('items.resource.type', function (Builder $type) use ($filters) {
                $type->where('resource_category_id', $filters['resource_category_id']);
            });
        }

        if (($filters['check_in_from'] ?? null) !== null && $filters['check_in_from'] !== '') {
            $query->whereHas('hostelStay', fn (Builder $stay) => $stay->whereDate('check_in_at', '>=', $filters['check_in_from']));
        }

        if (($filters['check_in_to'] ?? null) !== null && $filters['check_in_to'] !== '') {
            $query->whereHas('hostelStay', fn (Builder $stay) => $stay->whereDate('check_in_at', '<=', $filters['check_in_to']));
        }

        return $query;
    }
}
