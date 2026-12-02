<?php

namespace App\Services;

use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\ReservationType;
use App\Exceptions\ReservationConflictException;
use App\Models\BookingLockDay;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\ReservationStatusHistory;
use App\Models\Resource;
use App\Models\User;
use App\Notifications\NewReservationPending;
use App\Notifications\ReservationCancelled;
use App\Notifications\ReservationCreated;
use App\Services\NotificationRecipients;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class ReservationBookingService
{
    public function timezone(): string
    {
        return config('reservations.display_timezone', 'Asia/Colombo');
    }

    /**
     * @param  array{reservation_date:string,start_time:string,end_time:string,resource_ids:array<int,int|string>,purpose:string,title?:string,attendee_count?:int|null,requester_id?:int,location_id?:int|null}  $payload
     */
    public function create(array $payload, User $actor): Reservation
    {
        if (! empty($payload['end_date'])) {
            [$startsAt, $endsAt] = $this->utcDateTimeRange(
                $payload['reservation_date'],
                $payload['start_time'],
                $payload['end_date'],
                $payload['end_time'],
            );
        } else {
            [$startsAt, $endsAt] = $this->utcRange(
                $payload['reservation_date'],
                $payload['start_time'],
                $payload['end_time'],
            );
        }

        $resourceIds = collect($payload['resource_ids'])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($resourceIds->isEmpty()) {
            throw ValidationException::withMessages([
                'resource_id' => 'Select a resource.',
            ]);
        }

        return DB::transaction(function () use ($payload, $actor, $startsAt, $endsAt, $resourceIds) {
            $resources = Resource::query()
                ->with('location')
                ->whereIn('id', $resourceIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($resources->count() !== $resourceIds->count()) {
                throw ValidationException::withMessages([
                    'resource_id' => 'One or more selected resources could not be found.',
                ]);
            }

            foreach ($resources as $resource) {
                if ($resource->status !== 'active') {
                    throw ValidationException::withMessages([
                        'resource_id' => $resource->name_model.' is not available for booking.',
                    ]);
                }
            }

            // Shared-capacity bookings (hostel beds) arrive with per-room quantities already checked by the caller.
            $quantities = $payload['quantities'] ?? [];
            if ($quantities === []) {
                $this->lockDaysAndAssertNoOverlap(
                    $resourceIds,
                    $startsAt,
                    $endsAt,
                    null,
                    ReservationStatus::occupyingItemStatuses(),
                );
            }

            $primary = $resources[$resourceIds->first()];
            $locationId = $payload['location_id'] ?? $primary->location_id;
            $purpose = $payload['purpose'];
            $title = $payload['title'] ?? $purpose;

            $reservation = Reservation::query()->create([
                'requester_id' => $payload['requester_id'] ?? $actor->id,
                'created_by_user_id' => $actor->id,
                'location_id' => $locationId,
                'type' => $payload['type'] ?? ReservationType::STANDARD->value,
                'title' => $title,
                'description' => $payload['description'] ?? null,
                'purpose' => $purpose,
                'lecturer_name' => $payload['lecturer_name'] ?? null,
                'special_approval' => (bool) ($payload['special_approval'] ?? false),
                'attendee_count' => $payload['attendee_count'] ?? null,
                'reservation_date' => $payload['reservation_date'],
                'start_time' => Carbon::parse($payload['start_time'])->format('H:i:s'),
                'end_time' => Carbon::parse($payload['end_time'])->format('H:i:s'),
                'booking_type' => $payload['booking_type'] ?? null,
                'status' => ReservationStatus::PENDING_APPROVAL->value,
                'submitted_at' => now(),
            ]);

            foreach ($resourceIds as $resourceId) {
                $resource = $resources[$resourceId];
                ReservationItem::query()->create([
                    'reservation_id' => $reservation->id,
                    'resource_id' => $resource->id,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'status' => ReservationItemStatus::HELD->value,
                    'quantity' => $quantities[$resourceId] ?? 1,
                    'resource_name_snapshot' => $resource->name_model,
                ]);
            }

            $this->recordHistory($reservation, null, ReservationStatus::DRAFT->value, $actor, 'created');
            $this->recordHistory($reservation, ReservationStatus::DRAFT->value, ReservationStatus::PENDING_APPROVAL->value, $actor, 'submitted');

            $reservation->load(['requester', 'items', 'location']);
            NotificationRecipients::notifyOther(
                $reservation->requester,
                new ReservationCreated($reservation),
                $actor
            );

            $except = [$actor->id, $reservation->requester_id];
            if ($reservation->special_approval) {
                $approvers = NotificationRecipients::withPermission('approvals.special', $except)
                    ->filter(fn (User $user) => $user->canSpecialApprove($reservation));
                if ($approvers->isNotEmpty()) {
                    Notification::send($approvers, new NewReservationPending($reservation));
                }
            } else {
                NotificationRecipients::notify(
                    $reservation->type === ReservationType::HOSTEL->value ? 'hostel.manage' : 'approvals.index',
                    new NewReservationPending($reservation),
                    except: $except
                );
            }

            return $reservation;
        });

        app(ReservationStatusMailer::class)->reservation($reservation);

        return $reservation;
    }

    public function updatePending(Reservation $reservation, array $payload, User $actor): Reservation
    {
        if (! $reservation->canBeEdited()) {
            throw ValidationException::withMessages([
                'purpose' => 'This reservation can no longer be edited.',
            ]);
        }

        if (! empty($payload['end_date'])) {
            [$startsAt, $endsAt] = $this->utcDateTimeRange(
                $payload['reservation_date'],
                $payload['start_time'],
                $payload['end_date'],
                $payload['end_time'],
            );
        } else {
            [$startsAt, $endsAt] = $this->utcRange(
                $payload['reservation_date'],
                $payload['start_time'],
                $payload['end_time'],
            );
        }

        $resourceIds = collect($payload['resource_ids'])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($resourceIds->isEmpty()) {
            throw ValidationException::withMessages([
                'resource_id' => 'Select a resource.',
            ]);
        }

        $resubmitted = false;

        $reservation = DB::transaction(function () use ($payload, $actor, $startsAt, $endsAt, $resourceIds, $reservation, &$resubmitted) {
            $reservation = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            if (! $reservation->canBeEdited()) {
                throw ValidationException::withMessages([
                    'purpose' => 'This reservation can no longer be edited.',
                ]);
            }
            $fromStatus = $reservation->status;

            $resources = Resource::query()
                ->with('location')
                ->whereIn('id', $resourceIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($resources->count() !== $resourceIds->count()) {
                throw ValidationException::withMessages([
                    'resource_id' => 'One or more selected resources could not be found.',
                ]);
            }

            foreach ($resources as $resource) {
                if ($resource->status !== 'active') {
                    throw ValidationException::withMessages([
                        'resource_id' => $resource->name_model.' is not available for booking.',
                    ]);
                }
            }

            $quantities = $payload['quantities'] ?? [];
            if ($quantities === []) {
                $this->lockDaysAndAssertNoOverlap(
                    $resourceIds,
                    $startsAt,
                    $endsAt,
                    $reservation->id,
                    ReservationStatus::occupyingItemStatuses(),
                );
            }

            $primary = $resources[$resourceIds->first()];
            $locationId = $payload['location_id'] ?? $primary->location_id;
            $purpose = $payload['purpose'];
            $title = $payload['title'] ?? $purpose;

            $reservation->update([
                'location_id' => $locationId,
                'title' => $title,
                'description' => $payload['description'] ?? $reservation->description,
                'purpose' => $purpose,
                'lecturer_name' => array_key_exists('lecturer_name', $payload) ? $payload['lecturer_name'] : $reservation->lecturer_name,
                'special_approval' => array_key_exists('special_approval', $payload) ? (bool) $payload['special_approval'] : $reservation->special_approval,
                'attendee_count' => $payload['attendee_count'] ?? null,
                'reservation_date' => $payload['reservation_date'],
                'start_time' => Carbon::parse($payload['start_time'])->format('H:i:s'),
                'end_time' => Carbon::parse($payload['end_time'])->format('H:i:s'),
                'booking_type' => $payload['booking_type'] ?? $reservation->booking_type,
            ]);

            $reservation->items()->delete();

            foreach ($resourceIds as $resourceId) {
                $resource = $resources[$resourceId];
                ReservationItem::query()->create([
                    'reservation_id' => $reservation->id,
                    'resource_id' => $resource->id,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'status' => ReservationItemStatus::HELD->value,
                    'quantity' => $quantities[$resourceId] ?? 1,
                    'resource_name_snapshot' => $resource->name_model,
                ]);
            }

            if ($fromStatus === ReservationStatus::CHANGES_REQUESTED->value) {
                $reservation->update([
                    'status' => ReservationStatus::PENDING_APPROVAL->value,
                    'submitted_at' => now(),
                ]);
                $this->recordHistory(
                    $reservation,
                    $fromStatus,
                    ReservationStatus::PENDING_APPROVAL->value,
                    $actor,
                    'resubmitted after requested changes'
                );
                $resubmitted = true;
            } else {
                $this->recordHistory($reservation, $reservation->status, $reservation->status, $actor, 'updated');
            }

            return $reservation->load(['requester', 'items', 'location']);
        });

        if ($resubmitted) {
            $this->notifyPendingApprovers($reservation, $actor);
        }

        return $reservation;
    }

    private function notifyPendingApprovers(Reservation $reservation, User $actor): void
    {
        $except = [$actor->id, $reservation->requester_id];
        if ($reservation->special_approval) {
            $approvers = NotificationRecipients::withPermission('approvals.special', $except)
                ->filter(fn (User $user) => $user->canSpecialApprove($reservation));
            if ($approvers->isNotEmpty()) {
                Notification::send($approvers, new NewReservationPending($reservation));
            }

            return;
        }

        NotificationRecipients::notify(
            'approvals.index',
            new NewReservationPending($reservation),
            except: $except
        );
    }

    public function cancel(Reservation $reservation, User $actor, string $reason): Reservation
    {
        if (! $reservation->canBeCancelled()) {
            throw ValidationException::withMessages([
                'cancellation_reason' => 'This reservation cannot be cancelled.',
            ]);
        }

        return DB::transaction(function () use ($reservation, $actor, $reason) {
            $from = $reservation->status;

            $reservation->update([
                'status' => ReservationStatus::CANCELLED->value,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);

            $reservation->items()
                ->whereIn('status', [
                    ReservationItemStatus::REQUESTED->value,
                    ReservationItemStatus::HELD->value,
                    ReservationItemStatus::CONFIRMED->value,
                ])
                ->update(['status' => ReservationItemStatus::CANCELLED->value]);

            $this->recordHistory($reservation, $from, ReservationStatus::CANCELLED->value, $actor, $reason);

            $reservation->load(['requester', 'createdBy', 'items', 'location']);
            $this->notifyCancellation($reservation, $actor);

            return $reservation;
        });
    }

    public function update(Reservation $reservation, array $payload, User $actor): Reservation
    {
        [$startsAt, $endsAt] = $this->utcRange(
            $payload['reservation_date'],
            $payload['start_time'],
            $payload['end_time'],
        );

        return DB::transaction(function () use ($reservation, $payload, $actor, $startsAt, $endsAt) {
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [ReservationStatus::PENDING_APPROVAL->value, ReservationStatus::CHANGES_REQUESTED->value], true)) {
                throw ValidationException::withMessages(['reservation' => 'Only reservations awaiting approval can be edited.']);
            }

            $resourceIds = $locked->items()->pluck('resource_id')->map(fn ($id) => (int) $id)->unique()->values();
            $this->lockResourcesAndAssertNoOverlap($resourceIds, $startsAt, $endsAt, $locked->id);

            $from = $locked->status;
            $locked->update([
                'reservation_date' => $payload['reservation_date'],
                'start_time' => Carbon::parse($payload['start_time'])->format('H:i:s'),
                'end_time' => Carbon::parse($payload['end_time'])->format('H:i:s'),
                'title' => $payload['purpose'],
                'purpose' => $payload['purpose'],
                'version' => $locked->version + 1,
            ]);
            $locked->items()->update(['starts_at' => $startsAt, 'ends_at' => $endsAt]);
            $this->recordHistory($locked, $from, $from, $actor, 'Reservation details updated.');

            return $locked->fresh(['requester', 'items', 'location']);
        });
    }

    private function notifyCancellation(Reservation $reservation, User $actor): void
    {
        $notice = new ReservationCancelled($reservation);
        $partyIds = array_map('intval', array_filter([$reservation->requester_id, $reservation->created_by_user_id]));
        $actorIsParty = in_array((int) $actor->id, $partyIds, true);

        if ($actorIsParty) {
            NotificationRecipients::notify(
                $reservation->type === ReservationType::HOSTEL->value ? 'hostel.manage' : 'approvals.index',
                $notice,
                except: [$actor->id]
            );

            return;
        }

        NotificationRecipients::notifyPeople(
            [$reservation->requester, $reservation->createdBy],
            $notice,
            $actor
        );
    }

    public function confirm(Reservation $reservation): void
    {
        $reservation->items()
            ->whereIn('status', [ReservationItemStatus::HELD->value, ReservationItemStatus::REQUESTED->value])
            ->update(['status' => ReservationItemStatus::CONFIRMED->value]);
    }

    public function release(Reservation $reservation): void
    {
        $reservation->items()
            ->whereIn('status', [ReservationItemStatus::HELD->value, ReservationItemStatus::REQUESTED->value])
            ->update(['status' => ReservationItemStatus::CANCELLED->value]);
    }

    public function hasConflict(
        Collection|array $resourceIds,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        ?int $ignoreReservationId = null,
        ?array $blockingStatuses = null,
    ): bool {
        return $this->conflictingItems(
            $resourceIds,
            $startsAt,
            $endsAt,
            $ignoreReservationId,
            $blockingStatuses ?? ReservationStatus::occupyingItemStatuses(),
        )->isNotEmpty();
    }

    public function assertApprovedSlotFree(Reservation $reservation): void
    {
        $items = $reservation->items;
        if ($items->isEmpty()) {
            return;
        }

        $this->lockDaysAndAssertNoOverlap(
            $items->pluck('resource_id'),
            $items->min('starts_at'),
            $items->max('ends_at'),
            $reservation->id,
            ReservationStatus::occupyingItemStatuses(),
        );
    }

    public function lockResourcesAndAssertNoOverlap(
        Collection|array $resourceIds,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        ?int $ignoreReservationId = null,
        ?array $blockingStatuses = null,
    ): void {
        $ids = collect($resourceIds)->map(fn ($id) => (int) $id)->unique()->sort()->values();
        if ($ids->isEmpty()) {
            throw new ReservationConflictException('No room is assigned to this reservation.');
        }

        Resource::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        $this->lockDaysAndAssertNoOverlap($ids, $startsAt, $endsAt, $ignoreReservationId, $blockingStatuses);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public function utcRange(string $date, string $startTime, string $endTime): array
    {
        return $this->utcDateTimeRange($date, $startTime, $date, $endTime);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    public function utcDateTimeRange(string $startDate, string $startTime, string $endDate, string $endTime): array
    {
        $timezone = $this->timezone();
        $startsAt = Carbon::parse($startDate.' '.$startTime, $timezone)->utc();
        $endsAt = Carbon::parse($endDate.' '.$endTime, $timezone)->utc();

        if (! $startsAt->lt($endsAt)) {
            throw ValidationException::withMessages([
                'end_time' => 'End time must be after start time.',
            ]);
        }

        return [$startsAt, $endsAt];
    }

    private function lockDaysAndAssertNoOverlap(
        Collection $resourceIds,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        ?int $ignoreReservationId = null,
        ?array $blockingStatuses = null,
    ): void
    {
        $pairs = $this->lockPairs($resourceIds, $startsAt, $endsAt);
        if ($pairs === []) {
            throw ValidationException::withMessages([
                'end_time' => 'End time must be after start time.',
            ]);
        }

        $now = now();
        $rows = array_map(function (array $pair) use ($now) {
            return [
                'resource_id' => $pair['resource_id'],
                'lock_date' => $pair['lock_date'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }, $pairs);

        BookingLockDay::query()->upsert(
            $rows,
            ['resource_id', 'lock_date'],
            ['updated_at']
        );

        $lockQuery = BookingLockDay::query();
        $lockQuery->where(function ($query) use ($pairs) {
            foreach ($pairs as $pair) {
                $query->orWhere(function ($inner) use ($pair) {
                    $inner->where('resource_id', $pair['resource_id'])
                        ->whereDate('lock_date', $pair['lock_date']);
                });
            }
        });

        $lockQuery->orderBy('resource_id')->orderBy('lock_date')->lockForUpdate()->get();

        $conflicts = $this->conflictingItems($resourceIds, $startsAt, $endsAt, $ignoreReservationId, $blockingStatuses);
        if ($conflicts->isNotEmpty()) {
            throw new ReservationConflictException('This slot is not available.');
        }
    }

    /**
     * @return list<array{resource_id:int, lock_date:string}>
     */
    private function lockPairs(Collection $resourceIds, CarbonInterface $startsAt, CarbonInterface $endsAt): array
    {
        $timezone = $this->timezone();
        $pairs = [];

        $localStart = Carbon::instance($startsAt)->timezone($timezone);
        $localEnd = Carbon::instance($endsAt)->timezone($timezone);
        $firstDay = $localStart->copy()->startOfDay();
        $lastDay = $localEnd->copy()->startOfDay();

        if ($localEnd->equalTo($lastDay)) {
            $lastDay->subDay();
        }

        foreach ($resourceIds->sort()->values() as $resourceId) {
            $cursor = $firstDay->copy();
            while ($cursor->lte($lastDay)) {
                $pairs[] = [
                    'resource_id' => (int) $resourceId,
                    'lock_date' => $cursor->toDateString(),
                ];
                $cursor->addDay();
            }
        }

        usort($pairs, function (array $a, array $b) {
            return [$a['resource_id'], $a['lock_date']] <=> [$b['resource_id'], $b['lock_date']];
        });

        return $pairs;
    }

    private function conflictingItems(
        Collection|array $resourceIds,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        ?int $ignoreReservationId = null,
        ?array $blockingStatuses = null,
    ): Collection
    {
        $ids = collect($resourceIds)->map(fn ($id) => (int) $id)->unique()->values();

        return ReservationItem::query()
            ->whereIn('resource_id', $ids)
            ->whereIn('status', $blockingStatuses ?? ReservationStatus::blockingItemStatuses())
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt)
            ->when($ignoreReservationId, fn ($query) => $query->where('reservation_id', '!=', $ignoreReservationId))
            ->get();
    }

    public function expirePastPendingReservations(): int
    {
        $expiredCount = 0;
        $today = now($this->timezone())->toDateString();

        Reservation::query()
            ->where('type', '!=', ReservationType::HOSTEL->value)
            ->where('status', ReservationStatus::PENDING_APPROVAL->value)
            ->whereDate('reservation_date', '<', $today)
            ->select('id')
            ->chunkById(100, function ($reservations) use (&$expiredCount): void {
                foreach ($reservations as $reservation) {
                    if ($this->expirePendingReservation($reservation->id)) {
                        $expiredCount++;
                    }
                }
            });

        return $expiredCount;
    }

    public function expirePendingReservation(int $reservationId): bool
    {
        return DB::transaction(function () use ($reservationId): bool {
            $reservation = Reservation::query()
                ->whereKey($reservationId)
                ->lockForUpdate()
                ->first();

            if (! $reservation
                || $reservation->type === ReservationType::HOSTEL->value
                || $reservation->status !== ReservationStatus::PENDING_APPROVAL->value
                || ! $this->reservationDateHasPassed($reservation)) {
                return false;
            }

            $reservation->update(['status' => ReservationStatus::EXPIRED->value]);
            $reservation->items()
                ->whereIn('status', [
                    ReservationItemStatus::HELD->value,
                    ReservationItemStatus::REQUESTED->value,
                ])
                ->update(['status' => ReservationItemStatus::CANCELLED->value]);

            ReservationStatusHistory::query()->create([
                'reservation_id' => $reservation->id,
                'from_status' => ReservationStatus::PENDING_APPROVAL->value,
                'to_status' => ReservationStatus::EXPIRED->value,
                'actor_id' => null,
                'reason' => 'Automatically expired because the reservation date passed while approval was still pending.',
                'created_at' => now(),
            ]);

            return true;
        });
    }

    private function reservationDateHasPassed(Reservation $reservation): bool
    {
        $date = $reservation->reservation_date?->toDateString();

        return $date !== null && $date < now($this->timezone())->toDateString();
    }

    private function recordHistory(Reservation $reservation, ?string $from, string $to, User $actor, ?string $reason): void
    {
        ReservationStatusHistory::query()->create([
            'reservation_id' => $reservation->id,
            'from_status' => $from,
            'to_status' => $to,
            'actor_id' => $actor->id,
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }
}
