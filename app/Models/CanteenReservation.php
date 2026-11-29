<?php

namespace App\Models;

use App\Enums\CanteenReservationStatus;
use App\Enums\MealType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CanteenReservation extends Model
{
    use HasFactory;

    protected $table = 'canteen_reservations';

    protected $fillable = [
        'reservation_ref',
        'reservation_name',
        'requested_by_user_id',
        'location_id',
        'meal_type',
        'meal_menu_id',
        'reservation_date',
        'reservation_time',
        'number_of_orders',
        'order_details',
        'special_remarks',
        'status',
        'reminder_for_date',
        'approved_by_user_id',
        'approval_comments',
    ];

    protected $casts = [
        'reservation_date' => 'date',
        'reminder_for_date' => 'date',
        'reservation_time' => 'string',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $reservation) {
            if (empty($reservation->reservation_ref)) {
                $reservation->reservation_ref = self::generateReservationRef();
            }

            if (empty($reservation->status)) {
                $reservation->status = CanteenReservationStatus::PENDING->value;
            }
        });
    }

    public static function generateReservationRef(): string
    {
        $prefix = 'CN-'.now()->format('Y');
        $latest = self::query()
            ->where('reservation_ref', 'like', $prefix.'-%')
            ->latest('id')
            ->value('reservation_ref');

        $sequence = 1;

        if ($latest) {
            $parts = explode('-', $latest);
            $sequence = (int) ($parts[2] ?? 1);
            $sequence++;
        }

        return sprintf('%s-%04d', $prefix, $sequence);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function mealMenu(): BelongsTo
    {
        return $this->belongsTo(MealMenu::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function statusEnum(): CanteenReservationStatus
    {
        return CanteenReservationStatus::from($this->status);
    }

    public function mealTypeLabel(): string
    {
        return MealType::tryFrom((string) $this->meal_type)?->label()
            ?? ucfirst(str_replace('_', ' ', (string) $this->meal_type));
    }

    public function mealPlanLabel(): string
    {
        $this->loadMissing('mealMenu');

        return trim((string) ($this->mealMenu?->name ?? ''));
    }

    public function serviceTimeInput(): string
    {
        return substr((string) $this->reservation_time, 0, 5);
    }

    public function serviceTimeLabel(): string
    {
        $time = $this->serviceTimeInput();

        if ($time === '') {
            return '—';
        }

        return \Illuminate\Support\Facades\Date::createFromFormat('H:i', $time)?->format('g:i A') ?? $time;
    }

    public function isLargeGroupOrder(): bool
    {
        return (int) $this->number_of_orders >= (int) config('canteen.large_group_threshold', 50);
    }

    public function canBeEdited(): bool
    {
        return $this->status === CanteenReservationStatus::PENDING->value;
    }

    public function canBeCancelled(): bool
    {
        if (in_array($this->status, [
            CanteenReservationStatus::REJECTED->value,
            CanteenReservationStatus::CANCELLED->value,
            CanteenReservationStatus::COMPLETED->value,
            CanteenReservationStatus::EXPIRED->value,
        ], true)) {
            return false;
        }

        if (in_array($this->status, CanteenReservationStatus::accepted(), true) && $this->reservation_date && $this->reservation_date->isPast()) {
            return false;
        }

        return in_array($this->status, [CanteenReservationStatus::PENDING->value, ...CanteenReservationStatus::accepted()], true);
    }

    public static function expirePastPending(): int
    {
        $expired = 0;

        static::query()
            ->where('status', CanteenReservationStatus::PENDING->value)
            ->whereDate('reservation_date', '<', now()->toDateString())
            ->orderBy('id')
            ->chunkById(100, function ($reservations) use (&$expired) {
                foreach ($reservations as $reservation) {
                    $reservation->update(['status' => CanteenReservationStatus::EXPIRED->value]);
                    $expired++;
                }
            });

        return $expired;
    }

    public function isPastReservation(): bool
    {
        if (! $this->reservation_date) {
            return false;
        }

        $reservationDateTime = $this->reservation_date->copy()->setTimeFromTimeString($this->reservation_time ?? '00:00:00');

        return $reservationDateTime->isPast();
    }

    public function scopeSearch($query, ?string $search)
    {
        if (! filled($search)) {
            return $query;
        }

        return $query->where(function ($q) use ($search) {
            $q->where('reservation_name', 'like', '%'.$search.'%')
                ->orWhere('reservation_ref', 'like', '%'.$search.'%')
                ->orWhere('order_details', 'like', '%'.$search.'%')
                ->orWhereHas('requestedBy', fn ($userQuery) => $userQuery->where('name', 'like', '%'.$search.'%'));
        });
    }

    public function scopeFilter($query, array $filters):
        \Illuminate\Database\Eloquent\Builder
    {
        if (($filters['meal_type'] ?? null) !== null && $filters['meal_type'] !== '') {
            $query->where('meal_type', $filters['meal_type']);
        }

        if (($filters['status'] ?? null) !== null && $filters['status'] !== '') {
            if ($filters['status'] === CanteenReservationStatus::APPROVED->value) {
                $query->whereIn('status', CanteenReservationStatus::accepted());
            } else {
                $query->where('status', $filters['status']);
            }
        }

        if (($filters['from_date'] ?? null) !== null && $filters['from_date'] !== '') {
            $query->whereDate('reservation_date', '>=', $filters['from_date']);
        }

        if (($filters['to_date'] ?? null) !== null && $filters['to_date'] !== '') {
            $query->whereDate('reservation_date', '<=', $filters['to_date']);
        }

        return $query;
    }
}
