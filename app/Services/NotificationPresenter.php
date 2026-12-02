<?php

namespace App\Services;

use App\Enums\ReservationType;
use App\Models\DatabaseNotification;
use Illuminate\Support\Str;

class NotificationPresenter
{
    public const MESSAGE_LIMIT = 90;

    private const ICON_ALIASES = [
        'ti-calendar-check' => 'ti-circle-check',
        'ti-calendar-x' => 'ti-calendar-off',
    ];

    private const ICONS = [
        'NewUserCreated' => 'ti-user-plus',
        'ReservationCreated' => 'ti-calendar-plus',
        'NewReservationPending' => 'ti-calendar-time',
        'ReservationCancelled' => 'ti-calendar-off',
        'ReservationDecision' => 'ti-circle-check',
        'CanteenReservationCreated' => 'ti-tools-kitchen-2',
        'NewCanteenReservationPending' => 'ti-tools-kitchen-2',
        'CanteenReservationStatusUpdated' => 'ti-tools-kitchen-2',
        'NewHostelStudentRequest' => 'ti-school',
    ];

    private const TITLES = [
        'NewUserCreated' => 'New user account',
        'ReservationCreated' => 'Reservation submitted',
        'NewReservationPending' => 'Approval needed',
        'ReservationCancelled' => 'Reservation cancelled',
        'ReservationDecision' => 'Reservation update',
        'CanteenReservationCreated' => 'Canteen reservation',
        'NewCanteenReservationPending' => 'Canteen approval needed',
        'CanteenReservationStatusUpdated' => 'Canteen reservation update',
        'NewHostelStudentRequest' => 'Student hostel request',
    ];

    /**
     * @return array{
     *     id: string,
     *     title: string,
     *     message: string,
     *     full_message: string,
     *     icon: string,
     *     url: string|null,
     *     time: string|null,
     *     created_at: string|null,
     *     unread: bool,
     *     read_url: string,
     *     unread_url: string,
     *     delete_url: string
     * }
     */
    public static function toArray(DatabaseNotification $notification): array
    {
        $type = class_basename($notification->type);
        $data = $notification->data;
        $fullMessage = trim((string) ($data['message'] ?? 'You have a new notification.'));

        return [
            'id' => $notification->id,
            'title' => $data['title'] ?? self::TITLES[$type] ?? 'Notification',
            'message' => Str::limit($fullMessage, self::MESSAGE_LIMIT),
            'full_message' => $fullMessage,
            'icon' => self::iconClass($data['icon'] ?? self::ICONS[$type] ?? 'ti-bell'),
            'url' => self::url($notification),
            'time' => $notification->created_at?->diffForHumans(),
            'created_at' => $notification->created_at?->toIso8601String(),
            'unread' => $notification->read_at === null,
            'read_url' => route('notifications.read', $notification->id),
            'unread_url' => route('notifications.unread', $notification->id),
            'delete_url' => route('notifications.destroy', $notification->id),
        ];
    }

    private static function iconClass(string $icon): string
    {
        $icon = trim($icon);

        return self::ICON_ALIASES[$icon] ?? $icon;
    }

    public static function url(DatabaseNotification $notification): ?string
    {
        $data = $notification->data;
        if (filled($data['url'] ?? null)) {
            return $data['url'];
        }

        $type = class_basename($notification->type);
        $reservationId = $data['reservation_id'] ?? null;
        $reservationType = $data['reservation_type'] ?? null;
        $reference = (string) ($data['reference'] ?? '');

        return match ($type) {
            'NewUserCreated' => route('user.management', array_filter([
                'search' => $data['user_name'] ?? null,
            ])),
            'ReservationCreated', 'ReservationCancelled', 'ReservationDecision' => self::reservationShowUrl($reservationId, $reservationType, $reference),
            'NewReservationPending' => self::pendingUrl(
                $reservationId,
                $reservationType,
                $reference,
                (bool) ($data['special_approval'] ?? false)
            ),
            'CanteenReservationCreated', 'NewCanteenReservationPending', 'CanteenReservationStatusUpdated' => $reservationId
                ? route('canteen.show', $reservationId)
                : route('canteen.index'),
            'NewHostelStudentRequest' => route('hostel.student-requests.index', array_filter(['search' => $reference ?: null])),
            default => null,
        };
    }

    private static function isHostel(?string $type, string $reference): bool
    {
        return $type === ReservationType::HOSTEL->value || str_starts_with($reference, 'HST');
    }

    private static function reservationShowUrl(mixed $id, ?string $type, string $reference): string
    {
        if (! $id) {
            return self::isHostel($type, $reference) ? route('hostel.index') : route('reservations.index');
        }

        return self::isHostel($type, $reference)
            ? route('hostel.show', $id)
            : route('reservations.show', $id);
    }

    private static function pendingUrl(mixed $id, ?string $type, string $reference, bool $special = false): string
    {
        if ($special) {
            return $reference !== ''
                ? route('approvals.special', ['search' => $reference])
                : route('approvals.special');
        }

        if (self::isHostel($type, $reference)) {
            return $id ? route('hostel.show', $id) : route('hostel.index');
        }

        return $reference !== ''
            ? route('approvals.index', ['search' => $reference])
            : route('approvals.index');
    }
}