<?php

namespace App\Http\Controllers;

use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use App\Enums\ReservationType;
use App\Exceptions\ReservationConflictException;
use App\Models\Location;
use App\Models\Reservation;
use App\Models\ReservationStatusHistory;
use App\Models\ResourceCategory;
use App\Models\User;
use App\Notifications\ReservationDecision;
use App\Services\HostelReservationService;
use App\Services\NotificationRecipients;
use App\Services\ReservationBookingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ApprovalController extends Controller
{
    public function __construct(
        private readonly ReservationBookingService $bookings,
        private readonly HostelReservationService $hostel,
    ) {}

    public function index(Request $request): Response
    {
        return $this->htmlPage('approvals.index', $this->indexViewData($request));
    }

    public function feed(Request $request): JsonResponse
    {
        return $this->uncachedJson($this->indexPayload($request));
    }

    private function indexViewData(Request $request): array
    {
        $payload = $this->indexPayload($request);

        return [
            'payload' => $payload,
            'categories' => $this->approvalCategories($request->user()),
            'locations' => Location::query()->ordered()->get(),
            'filters' => $payload['filters'],
            'hasFilters' => $payload['meta']['has_filters'],
            'canDecide' => $payload['can_decide'],
        ];
    }

    public function special(Request $request): Response
    {
        return $this->htmlPage('approvals.special', $this->specialViewData($request));
    }

    public function specialFeed(Request $request): JsonResponse
    {
        return $this->uncachedJson($this->specialPayload($request));
    }

    public function specialDecision(Request $request, Reservation $reservation): RedirectResponse
    {
        abort_unless($reservation->special_approval, 403);
        abort_unless($request->user()->canSpecialApprove($reservation), 403);
        if ($request->input('decision') === 'request_changes' && ! $this->allowsSpecialChangeRequests($request->user())) {
            return redirect()->route('approvals.special')->withErrors([
                'decision' => 'Hostel reservations can only be approved or rejected.',
            ]);
        }

        return $this->applyDecision($request, $reservation, true);
    }

    public function decide(Request $request, Reservation $reservation): RedirectResponse
    {
        $this->authorizeApprover($request->user());
        return $this->applyDecision($request, $reservation, false);
    }

    public function archive(Request $request, Reservation $reservation): RedirectResponse|JsonResponse
    {
        $this->authorizeApprover($request->user());
        abort_unless($this->visibleQuery($request->user())->whereKey($reservation->id)->exists(), 403);

        $request->validate(['archive_reason' => ['required', 'string', 'max:1000']]);
        DB::transaction(function () use ($request, $reservation) {
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            abort_unless(is_null($locked->approval_archived_at), 409, 'This record has already been removed from Approvals.');
            $fromStatus = $locked->status;
            if ($fromStatus === ReservationStatus::PENDING_APPROVAL->value) {
                $locked->update([
                    'status' => ReservationStatus::CANCELLED->value,
                    'cancelled_at' => now(),
                    'cancellation_reason' => $request->input('archive_reason'),
                    'approval_archived_at' => now(),
                ]);
                $this->bookings->release($locked);
            } else {
                $locked->update(['approval_archived_at' => now()]);
            }
            ReservationStatusHistory::query()->create([
                'reservation_id' => $locked->id,
                'from_status' => $fromStatus,
                'to_status' => $fromStatus === ReservationStatus::PENDING_APPROVAL->value ? ReservationStatus::CANCELLED->value : $fromStatus,
                'actor_id' => $request->user()->id,
                'reason' => $request->input('archive_reason'),
                'context' => ['action' => 'approval_archive'],
                'created_at' => now(),
            ]);
            if ($fromStatus === ReservationStatus::PENDING_APPROVAL->value) {
                $locked->load(['requester', 'createdBy']);
                NotificationRecipients::notifyPeople(
                    [$locked->requester, $locked->createdBy],
                    new ReservationDecision($locked, $request->user(), $request->input('archive_reason')),
                    $request->user()
                );
            }
        });

        $message = 'Reservation removed from Approvals. Its reservation and history remain available in Existing Reservations.';

        if ($request->expectsJson()) {
            return response()->json(['status' => $message]);
        }

        return back()->with('success', $message);
    }

    private function applyDecision(Request $request, Reservation $reservation, bool $specialOverride): RedirectResponse
    {
        abort_unless(is_null($reservation->approval_archived_at), 404);
        abort_unless($reservation->status === ReservationStatus::PENDING_APPROVAL->value, 409, 'This reservation has already been reviewed.');
        if ($this->bookings->expirePendingReservation($reservation->id)) {
            $route = $specialOverride ? 'approvals.special' : 'approvals.index';

            return redirect()->route($route)->withErrors([
                'decision' => 'This reservation expired because its date has passed.',
            ]);
        }
        if (! $specialOverride) {
            abort_unless($this->visibleQuery($request->user())->whereKey($reservation->id)->exists(), 403);
        }

        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject', 'request_changes'])],
            'comment' => ['required', 'string', 'max:2000'],
        ]);

        $status = match ($data['decision']) {
            'approve' => ReservationStatus::APPROVED,
            'reject' => ReservationStatus::REJECTED,
            default => ReservationStatus::CHANGES_REQUESTED,
        };

        if ($reservation->type === ReservationType::HOSTEL->value) {
            return $this->applyHostelDecision($request, $reservation, $status, $data['comment'], $specialOverride);
        }

        try {
            DB::transaction(function () use ($reservation, $request, $data, $status, $specialOverride) {
                $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->firstOrFail();
                abort_unless($locked->status === ReservationStatus::PENDING_APPROVAL->value, 409, 'This reservation has already been reviewed.');
                if ($status === ReservationStatus::APPROVED) {
                    $locked->load('items');
                    $this->bookings->assertApprovedSlotFree($locked);
                }
                \App\Services\ReservationStatusMailer::rememberNote($locked, $data['comment']);
                $locked->update(['status' => $status->value, 'approved_at' => $status === ReservationStatus::APPROVED ? now() : null]);
                if ($status === ReservationStatus::APPROVED) {
                    $this->bookings->confirm($locked);
                } else {
                    $this->bookings->release($locked);
                }
                ReservationStatusHistory::query()->create([
                    'reservation_id' => $locked->id,
                    'from_status' => ReservationStatus::PENDING_APPROVAL->value,
                    'to_status' => $status->value,
                    'actor_id' => $request->user()->id,
                    'reason' => $data['comment'],
                    'context' => $specialOverride ? ['action' => 'special_override'] : null,
                    'created_at' => now(),
                ]);
                $locked->load(['requester', 'createdBy']);
                NotificationRecipients::notifyPeople(
                    [$locked->requester, $locked->createdBy],
                    new ReservationDecision($locked, $request->user(), $data['comment']),
                    $request->user()
                );
            });
        } catch (ReservationConflictException) {
            $route = $specialOverride ? 'approvals.special' : 'approvals.index';

            return redirect()->route($route)->withErrors([
                'decision' => 'This slot is not available. Another approved booking already uses this resource at that time.',
            ]);
        }

        return redirect()->route($specialOverride ? 'approvals.special' : 'approvals.index')->with('success', 'Reservation '.$reservation->reference.' '.$status->label().'.');
    }

    /** Hostel stays share beds, so approvals run through the hostel service's bed checks. */
    private function applyHostelDecision(Request $request, Reservation $reservation, ReservationStatus $status, string $comment, bool $specialOverride): RedirectResponse
    {
        $route = $specialOverride ? 'approvals.special' : 'approvals.index';
        if ($status === ReservationStatus::CHANGES_REQUESTED) {
            return redirect()->route($route)->withErrors(['decision' => 'Hostel reservations can only be approved or rejected.']);
        }

        try {
            $updated = $this->hostel->updateApproval(
                $reservation,
                $request->user(),
                $status->value,
                $comment,
                $specialOverride ? ['action' => 'special_override'] : null,
            );
        } catch (ReservationConflictException $exception) {
            return redirect()->route($route)->withErrors(['decision' => 'Not enough beds are left for these dates.']);
        } catch (ValidationException $exception) {
            return redirect()->route($route)->withErrors($exception->errors());
        }

        if ($updated->status === ReservationStatus::EXPIRED->value) {
            return redirect()->route($route)->withErrors(['decision' => 'This stay expired at check-in, so the held beds were released.']);
        }

        return redirect()->route($route)->with('success', 'Reservation '.$updated->reference.' '.$status->label().'.');
    }

    private function specialViewData(Request $request): array
    {
        $payload = $this->specialPayload($request);
        $hostelCategory = (string) config('hostel.category_name');
        $scope = $request->user()->specialApprovalScope();

        return [
            'payload' => $payload,
            'specialScope' => $scope,
            'categories' => ResourceCategory::query()
                ->when($scope === 'hostel', fn ($query) => $query->where('name', $hostelCategory))
                ->when($scope === 'standard', fn ($query) => $query->where('name', '!=', $hostelCategory))
                ->orderBy('name')
                ->get(),
            'locations' => Location::query()->forResources()->ordered()->get(),
            'filters' => $payload['filters'],
            'hasFilters' => $payload['meta']['has_filters'],
            'canDecide' => $request->user()->hasPermission('approvals.special'),
            'canRequestChanges' => $this->allowsSpecialChangeRequests($request->user()),
        ];
    }

    private function specialPayload(Request $request): array
    {
        $this->bookings->expirePastPendingReservations();

        $filters = $this->listFilters($request);
        $relations = ['requester', 'location', 'items.resource.type.category', 'statusHistory.actor', 'documents'];

        $user = $request->user();
        $allowsChangeRequests = $this->allowsSpecialChangeRequests($user);
        $statusFilter = $filters['status'] ?? null;
        $pendingQuery = $this->applyListFilters(
            Reservation::query()
                ->forSpecialApprover($user)
                ->where('special_approval', true)
                ->whereNull('approval_archived_at')
                ->where('status', ReservationStatus::PENDING_APPROVAL->value),
            $filters,
            withStatus: false,
        );
        $specialRequests = (clone $pendingQuery)->count();

        $pending = $pendingQuery
            ->with($relations)
            ->orderBy('reservation_date')
            ->orderBy('start_time')
            ->paginate(10, ['*'], 'pending_page')
            ->withQueryString()
            ->setPath(route('approvals.special'));

        $waiting = $this->applyListFilters(
            Reservation::query()
                ->forSpecialApprover($user)
                ->where('special_approval', true)
                ->whereNull('approval_archived_at')
                ->where('status', ReservationStatus::CHANGES_REQUESTED->value),
            $filters,
            withStatus: false,
        )
            ->when(
                ! $allowsChangeRequests || (filled($statusFilter) && $statusFilter !== ReservationStatus::CHANGES_REQUESTED->value),
                fn ($query) => $query->whereRaw('1 = 0')
            )
            ->with($relations)
            ->latest('updated_at')
            ->paginate(10, ['*'], 'waiting_page')
            ->withQueryString()
            ->setPath(route('approvals.special'));

        $history = ReservationStatusHistory::query()
            ->whereJsonContains('context->action', 'special_override')
            ->whereIn('to_status', [
                ReservationStatus::APPROVED->value,
                ReservationStatus::REJECTED->value,
            ])
            ->when(
                $statusFilter === ReservationStatus::CHANGES_REQUESTED->value,
                fn ($query) => $query->whereRaw('1 = 0')
            )
            ->whereHas('reservation', function ($query) use ($filters, $user) {
                $this->applyListFilters(
                    $query->forSpecialApprover($user)->where('special_approval', true),
                    $filters,
                    withStatus: true,
                );
            })
            ->with(['reservation.requester', 'reservation.location', 'reservation.items.resource.type.category', 'reservation.documents', 'actor'])
            ->latest('created_at')
            ->paginate(10, ['*'], 'history_page')
            ->withQueryString()
            ->setPath(route('approvals.special'));

        return [
            'pending' => $pending->getCollection()->map(function (Reservation $reservation) {
                $row = $this->present($reservation);
                $row['decision_url'] = route('approvals.special-decision', $reservation);

                return $row;
            })->values(),
            'waiting' => $waiting->getCollection()->map(function (Reservation $reservation) {
                $row = $this->present($reservation);
                $row['decision_url'] = route('approvals.special-decision', $reservation);

                return $row;
            })->values(),
            'history' => $history->getCollection()->map(function (ReservationStatusHistory $entry) {
                $row = $this->present($entry->reservation);
                $status = ReservationStatus::tryFrom((string) $entry->to_status);
                $row['status'] = $entry->to_status;
                $row['status_label'] = $status?->label() ?? $entry->to_status;
                $row['status_badge'] = $status?->badgeClass() ?? 'bg-secondary';
                $row['comment'] = $entry->reason;
                $row['actor'] = $entry->actor?->name ?? 'System';
                $row['pending'] = false;
                $row['decision_url'] = route('approvals.special-decision', $entry->reservation);

                return $row;
            })->values(),
            'summary' => [
                'pending' => $pending->total(),
                'waiting' => $waiting->total(),
                'special' => $specialRequests,
                'history' => $history->total(),
            ],
            'pending_pager' => $this->pagerPayload($pending),
            'waiting_pager' => $this->pagerPayload($waiting),
            'history_pager' => $this->pagerPayload($history),
            'filters' => $filters,
            'meta' => [
                'has_filters' => collect($filters)->contains(fn ($value) => filled($value)),
            ],
            'can_decide' => $request->user()->hasPermission('approvals.special'),
            'can_request_changes' => $allowsChangeRequests,
        ];
    }

    private function allowsSpecialChangeRequests(User $user): bool
    {
        return $user->specialApprovalScope() !== 'hostel';
    }

    private function listFilters(Request $request): array
    {
        return $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in([
                ReservationStatus::APPROVED->value,
                ReservationStatus::REJECTED->value,
                ReservationStatus::CHANGES_REQUESTED->value,
            ])],
            'category_id' => ['nullable', 'integer', 'exists:resource_categories,id'],
            'location_id' => ['nullable', 'integer', 'exists:locations,id'],
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);
    }

    private function indexPayload(Request $request): array
    {
        $this->bookings->expirePastPendingReservations();

        $user = $request->user();
        $filters = $this->listFilters($request);
        $base = $this->visibleQuery($user);
        $relations = ['requester', 'location', 'items.resource.type.category', 'statusHistory.actor', 'documents'];

        $statusFilter = $filters['status'] ?? null;

        $pending = $this->applyListFilters(
            (clone $base)->where('status', ReservationStatus::PENDING_APPROVAL->value),
            $filters,
            withStatus: false,
        )
            ->with($relations)
            ->orderBy('reservation_date')
            ->orderBy('start_time')
            ->paginate(10, ['*'], 'pending_page')
            ->withQueryString()
            ->setPath(route('approvals.index'));

        $waiting = $this->applyListFilters(
            (clone $base)->where('status', ReservationStatus::CHANGES_REQUESTED->value),
            $filters,
            withStatus: false,
        )
            ->when(
                filled($statusFilter) && $statusFilter !== ReservationStatus::CHANGES_REQUESTED->value,
                fn ($query) => $query->whereRaw('1 = 0')
            )
            ->with($relations)
            ->latest('updated_at')
            ->paginate(10, ['*'], 'waiting_page')
            ->withQueryString()
            ->setPath(route('approvals.index'));

        $history = $this->applyListFilters(
            (clone $base)->whereIn('status', [
                ReservationStatus::APPROVED->value,
                ReservationStatus::REJECTED->value,
            ]),
            $filters,
            withStatus: true,
        )
            ->when(
                $statusFilter === ReservationStatus::CHANGES_REQUESTED->value,
                fn ($query) => $query->whereRaw('1 = 0')
            )
            ->with($relations)
            ->latest('updated_at')
            ->paginate(10, ['*'], 'history_page')
            ->withQueryString()
            ->setPath(route('approvals.index'));

        return [
            'pending' => $pending->getCollection()->map(fn (Reservation $reservation) => $this->present($reservation))->values(),
            'waiting' => $waiting->getCollection()->map(fn (Reservation $reservation) => $this->present($reservation))->values(),
            'history' => $history->getCollection()->map(fn (Reservation $reservation) => $this->present($reservation))->values(),
            'summary' => [
                'pending' => $pending->total(),
                'waiting' => $waiting->total(),
                'history' => $history->total(),
            ],
            'pending_pager' => $this->pagerPayload($pending),
            'waiting_pager' => $this->pagerPayload($waiting),
            'history_pager' => $this->pagerPayload($history),
            'filters' => $filters,
            'meta' => [
                'has_filters' => collect($filters)->contains(fn ($value) => filled($value)),
            ],
            'can_decide' => $user->hasPermission('approvals.index'),
        ];
    }

    private function present(Reservation $reservation): array
    {
        $status = $reservation->statusEnum();
        $latest = $reservation->statusHistory->sortByDesc('created_at')->first();

        return [
            'id' => $reservation->id,
            'reference' => $reservation->reference,
            'title' => $reservation->title ?: $reservation->purpose,
            'purpose' => $reservation->purpose,
            'description' => $reservation->description,
            'requester' => $reservation->requester?->name ?? 'Unknown',
            'requester_email' => $reservation->requester?->email,
            'resources' => $reservation->resourceNames() ?: 'Resource not listed',
            'resource_badges' => $reservation->items->map(fn ($item) => ($item->resource_name_snapshot ?: $item->resource?->name_model).' · '.($item->resource?->type?->category?->name ?? 'Uncategorized'))->values(),
            'date' => $reservation->reservation_date?->format('D, d M Y'),
            'short_date' => $reservation->reservation_date?->format('d M Y'),
            'time' => substr((string) $reservation->start_time, 0, 5).'–'.substr((string) $reservation->end_time, 0, 5),
            'location' => $reservation->location?->name ?? '—',
            'attendees' => $reservation->attendee_count,
            'status' => $status->value,
            'status_label' => $status->label(),
            'status_badge' => $status->badgeClass(),
            'submitted' => $reservation->submitted_at?->timezone(config('reservations.display_timezone', 'Asia/Colombo'))->format('d M Y, H:i') ?? '—',
            'comment' => $latest?->reason,
            'change_comment' => $reservation->latestChangeRequestComment(),
            'lecturer' => $reservation->lecturer_name,
            'special' => (bool) $reservation->special_approval,
            'documents' => $reservation->documents->map(fn ($document) => [
                'name' => $document->original_name,
                'size' => $document->sizeLabel(),
                'url' => $document->downloadUrl(),
            ])->values(),
            'url' => $reservation->type === ReservationType::HOSTEL->value
                ? route('hostel.show', $reservation)
                : route('reservations.show', $reservation),
            'decision_url' => route('approvals.decision', $reservation),
            'archive_url' => route('approvals.archive', $reservation),
            'pending' => $reservation->status === ReservationStatus::PENDING_APPROVAL->value,
        ];
    }

    private function pagerPayload($paginator): array
    {
        $current = $paginator->currentPage();
        $last = $paginator->lastPage();
        $pages = collect([1, $last, $current - 1, $current, $current + 1])
            ->filter(fn ($page) => $page >= 1 && $page <= $last)
            ->unique()
            ->sort()
            ->values()
            ->map(fn ($page) => [
                'page' => $page,
                'url' => $paginator->url($page),
                'active' => $page === $current,
            ]);

        return [
            'total' => $paginator->total(),
            'from' => $paginator->firstItem(),
            'to' => $paginator->lastItem(),
            'last' => $last,
            'prev' => $paginator->previousPageUrl(),
            'next' => $paginator->nextPageUrl(),
            'pages' => $pages->all(),
        ];
    }

    private function applyListFilters($query, array $filters, bool $withStatus)
    {
        return $query
            ->when(filled($filters['search'] ?? null), fn ($q) => $q->search($filters['search']))
            ->when($withStatus && filled($filters['status'] ?? null), fn ($q) => $q->where('status', $filters['status']))
            ->filter([
                'location_id' => $filters['location_id'] ?? null,
                'resource_category_id' => $filters['category_id'] ?? null,
                'from_date' => $filters['from_date'] ?? null,
                'to_date' => $filters['to_date'] ?? null,
            ]);
    }

    private function visibleQuery(User $user)
    {
        abort_unless($user->hasPermission('approvals.index'), 403);

        $query = Reservation::query()
            ->whereNull('approval_archived_at')
            ->where('special_approval', false);

        if ($user->hidesHostelReservations()) {
            $query->where('type', '!=', ReservationType::HOSTEL->value);
        }

        return $query;
    }

    private function approvalCategories(User $user)
    {
        $hostelCategory = (string) config('hostel.category_name');

        return ResourceCategory::query()
            ->when($user->hidesHostelReservations(), fn ($query) => $query->where('name', '!=', $hostelCategory))
            ->orderBy('name')
            ->get();
    }

    private function authorizeApprover(User $user): void
    {
        abort_unless($user->hasPermission('approvals.index'), 403);
    }
}
