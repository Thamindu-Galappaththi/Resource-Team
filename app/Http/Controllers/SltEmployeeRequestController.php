<?php

namespace App\Http\Controllers;

use App\Enums\CanteenReservationStatus;
use App\Enums\ReservationStatus;
use App\Enums\ReservationType;
use App\Models\CanteenReservation;
use App\Models\Reservation;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SltEmployeeRequestController extends Controller
{
    public function resources(Request $request): Response
    {
        $user = $request->user();

        $reservations = Reservation::query()
            ->with(['location', 'statusHistory'])
            ->where(function ($query) use ($user) {
                $query->where('requester_id', $user->id)
                    ->orWhere('created_by_user_id', $user->id);
            })
            ->whereNotIn('type', [ReservationType::HOSTEL->value, ReservationType::CANTEEN->value])
            ->latest('reservation_date')
            ->latest('id')
            ->paginate(10)
            ->appends($request->except('partial'));

        return $this->renderRequests($request, [
            'kind' => 'resource',
            'title' => 'My Normal Requests',
            'subtitle' => 'Reservations you submitted for halls, labs, and equipment.',
            'columns' => ['Reference', 'Request', 'Date', 'Details', 'Status'],
            'requests' => $this->mapPaginator($reservations, function (Reservation $reservation) {
                $status = ReservationStatus::tryFrom((string) $reservation->status);

                return [
                    'title' => $reservation->title ?: 'Resource reservation',
                    'reference' => $reservation->reference,
                    'when' => $this->resourceWhen($reservation),
                    'meta' => $reservation->location?->name,
                    'status' => $status?->label() ?? (string) $reservation->status,
                    'tone' => $this->reservationTone((string) $reservation->status),
                    'note' => $reservation->needsRequesterChanges() ? $reservation->latestChangeRequestComment() : null,
                    'href' => route('reservations.show', $reservation),
                    'edit_href' => $reservation->canBeEdited() ? route('reservations.edit', $reservation) : null,
                    'edit_label' => $reservation->needsRequesterChanges() ? 'Update and resubmit' : 'Edit',
                    'delete_action' => $reservation->canBeCancelled() ? route('reservations.cancel', $reservation) : null,
                    'delete_method' => 'POST',
                    'delete_needs_reason' => true,
                    'delete_title' => 'Cancel this request?',
                ];
            }),
        ]);
    }

    public function hostel(Request $request): Response
    {
        $user = $request->user();

        $reservations = Reservation::query()
            ->with(['location', 'hostelStay'])
            ->where(function ($query) use ($user) {
                $query->where('requester_id', $user->id)
                    ->orWhere('created_by_user_id', $user->id);
            })
            ->where('type', ReservationType::HOSTEL->value)
            ->latest('reservation_date')
            ->latest('id')
            ->paginate(10)
            ->appends($request->except('partial'));

        return $this->renderRequests($request, [
            'kind' => 'hostel',
            'title' => 'My Hostel Requests',
            'subtitle' => 'Hostel stays you requested for visitors and staff.',
            'columns' => ['Reference', 'Guest', 'Stay dates', 'Details', 'Status'],
            'requests' => $this->mapPaginator($reservations, function (Reservation $reservation) {
                $status = ReservationStatus::tryFrom((string) $reservation->status);
                $stay = $reservation->hostelStay;

                return [
                    'title' => $stay?->displayGuestName() ?: ($reservation->title ?: 'Hostel stay'),
                    'reference' => $reservation->reference,
                    'when' => $this->hostelWhen($reservation),
                    'meta' => $stay?->bedGroupLabel() ?? $reservation->location?->name,
                    'status' => $status?->label() ?? (string) $reservation->status,
                    'tone' => $this->reservationTone((string) $reservation->status),
                    'href' => route('hostel.show', $reservation),
                    'edit_href' => $reservation->canBeEdited() ? route('hostel.edit', $reservation) : null,
                    'delete_action' => $reservation->canBeCancelled() ? route('hostel.cancel', $reservation) : null,
                    'delete_method' => 'POST',
                    'delete_needs_reason' => true,
                    'delete_title' => 'Cancel this request?',
                ];
            }),
        ]);
    }

    public function canteen(Request $request): Response
    {
        $user = $request->user();

        CanteenReservation::expirePastPending();

        $reservations = CanteenReservation::query()
            ->with(['location'])
            ->where('requested_by_user_id', $user->id)
            ->latest('created_at')
            ->latest('id')
            ->paginate(10)
            ->appends($request->except('partial'));

        return $this->renderRequests($request, [
            'kind' => 'canteen',
            'title' => 'My Canteen Requests',
            'subtitle' => 'Meal and catering orders you submitted to the canteen.',
            'columns' => ['Reference', 'Request', 'Date', 'Details', 'Status'],
            'requests' => $this->mapPaginator($reservations, function (CanteenReservation $reservation) {
                $status = CanteenReservationStatus::tryFrom((string) $reservation->status);
                $orders = (int) $reservation->number_of_orders;

                return [
                    'title' => $reservation->reservation_name ?: 'Canteen reservation',
                    'reference' => $reservation->reservation_ref,
                    'when' => $this->canteenWhen($reservation),
                    'meta' => number_format($orders).' '.($orders === 1 ? 'order' : 'orders'),
                    'status' => $status?->label() ?? (string) $reservation->status,
                    'tone' => $status?->tone() ?? 'pending',
                    'href' => route('canteen.show', $reservation),
                    'edit_href' => $reservation->canBeEdited() ? route('canteen.edit', $reservation) : null,
                    'delete_action' => $reservation->canBeCancelled() ? route('canteen.destroy', $reservation) : null,
                    'delete_method' => 'DELETE',
                    'delete_needs_reason' => true,
                    'delete_title' => 'Cancel this request?',
                ];
            }),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function renderRequests(Request $request, array $data): Response
    {
        $view = $request->ajax() || $request->boolean('partial')
            ? 'dashboards.partials.slt-requests-table'
            : 'dashboards.slt-requests';

        return $this->htmlPage($view, $data);
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     * @param  LengthAwarePaginator<int, TModel>  $paginator
     * @param  callable(TModel): array<string, mixed>  $mapper
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function mapPaginator(LengthAwarePaginator $paginator, callable $mapper): LengthAwarePaginator
    {
        $paginator->setCollection($paginator->getCollection()->map($mapper)->values());

        return $paginator;
    }

    private function resourceWhen(Reservation $reservation): string
    {
        $date = $reservation->reservation_date?->format('D, d M Y') ?? '';
        $start = substr((string) $reservation->start_time, 0, 5);
        $end = substr((string) $reservation->end_time, 0, 5);

        if ($start !== '' && $end !== '') {
            return trim($date.' · '.$start.'–'.$end);
        }

        return $date;
    }

    private function hostelWhen(Reservation $reservation): string
    {
        $stay = $reservation->hostelStay;
        if ($stay?->check_in_at && $stay->check_out_at) {
            return $stay->check_in_at->timezone(config('reservations.display_timezone', 'Asia/Colombo'))->format('d M Y')
                .' – '
                .$stay->check_out_at->timezone(config('reservations.display_timezone', 'Asia/Colombo'))->format('d M Y');
        }

        return $reservation->reservation_date?->format('D, d M Y') ?? '';
    }

    private function canteenWhen(CanteenReservation $reservation): string
    {
        $date = $reservation->reservation_date?->format('D, d M Y') ?? '';
        $time = substr((string) $reservation->reservation_time, 0, 5);

        return $time !== '' ? trim($date.' · '.$time) : $date;
    }

    private function reservationTone(string $status): string
    {
        return match ($status) {
            ReservationStatus::APPROVED->value, ReservationStatus::CONFIRMED->value => 'approved',
            ReservationStatus::PENDING_APPROVAL->value, ReservationStatus::DRAFT->value => 'pending',
            ReservationStatus::CHANGES_REQUESTED->value => 'changes',
            ReservationStatus::REJECTED->value, ReservationStatus::EXPIRED->value => 'rejected',
            ReservationStatus::CANCELLED->value => 'cancelled',
            ReservationStatus::COMPLETED->value => 'completed',
            default => 'pending',
        };
    }
}
