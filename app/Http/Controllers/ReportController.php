<?php

namespace App\Http\Controllers;

use App\Enums\ReservationStatus;
use App\Enums\ReservationType;
use App\Models\Location;
use App\Models\ResourceCategory;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    private const PER_PAGE = 10;

    private const EXPORT_TYPES = [
        'utilization',
        'reservations',
        'invoices',
        'lecturers',
        'hostel',
        'canteen',
    ];

    public function __construct(private readonly ReportService $reports) {}

    public function index(Request $request): Response
    {
        return $this->htmlPage('reports.index', $this->viewData($request));
    }

    public function feed(Request $request): JsonResponse
    {
        return $this->uncachedJson($this->feedPayload($request));
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        $filters = $this->filterInput($request);
        $data = $this->reports->getReportData($filters);
        $type = (string) $request->query('export_type', 'reservations');
        if (! in_array($type, self::EXPORT_TYPES, true)) {
            $type = 'reservations';
        }

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="RRS_%s_report_%s.csv"', $type, now()->format('Ymd_His')),
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        return response()->stream(function () use ($data, $type) {
            $handle = fopen('php://output', 'w');
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));

            if ($type === 'utilization') {
                fputcsv($handle, [
                    'Resource ID',
                    'Resource Name',
                    'Serial No',
                    'Category',
                    'Type',
                    'Location',
                    'Asset Status',
                    'Confirmed Bookings',
                    'Booked Hours',
                    'Active Days',
                    'Avg Duration (h)',
                    'Working-Day Capacity (h)',
                    'Working-Day Load %',
                    'Usage Level',
                ]);
                foreach ($data['resource_utilization'] as $res) {
                    fputcsv($handle, [
                        $res['id'],
                        $res['name'],
                        $res['serial_number'] ?? 'N/A',
                        $res['category'],
                        $res['type'],
                        $res['location'],
                        $res['status_label'],
                        $res['total_bookings'],
                        $res['booked_hours'],
                        $res['active_days'],
                        $res['avg_duration_hrs'],
                        $res['capacity_hours'],
                        $res['utilization_pct'].'%',
                        $res['usage_label'],
                    ]);
                }
            } elseif ($type === 'invoices') {
                fputcsv($handle, [
                    'Invoice Number',
                    'Reservation Reference',
                    'Location',
                    'Requester',
                    'Issued Date',
                    'Total (LKR)',
                    'Payment Status',
                    'Payment Method',
                ]);
                foreach ($data['financial']['invoices']['rows'] as $inv) {
                    fputcsv($handle, [
                        $inv['invoice_number'],
                        $inv['reference'],
                        $inv['location'],
                        $inv['requester'],
                        $inv['issued_date'],
                        number_format($inv['total_lkr'], 2, '.', ''),
                        $inv['status'],
                        $inv['payment_method'],
                    ]);
                }
            } elseif ($type === 'lecturers') {
                fputcsv($handle, ['Lecturer', 'Sessions', 'Hours', 'Total (LKR)', 'Paid (LKR)', 'Unpaid (LKR)', 'Status']);
                foreach ($data['financial']['by_lecturer'] as $lec) {
                    fputcsv($handle, [
                        $lec['name'],
                        $lec['sessions'],
                        $lec['total_hours'],
                        number_format($lec['total_lkr'], 2, '.', ''),
                        number_format($lec['paid_lkr'], 2, '.', ''),
                        number_format($lec['unpaid_lkr'], 2, '.', ''),
                        $lec['status'] === 'all_paid' ? 'All Settled' : 'Has Unpaid',
                    ]);
                }
            } elseif ($type === 'hostel') {
                fputcsv($handle, ['Reference', 'Guest', 'Location', 'Bed Group', 'Guests', 'Check-in', 'Check-out', 'Status']);
                foreach ($data['hostel']['stays'] as $stay) {
                    fputcsv($handle, [
                        $stay['reference'],
                        $stay['guest'],
                        $stay['location'],
                        $stay['bed_group'],
                        $stay['guests'],
                        $stay['check_in'],
                        $stay['check_out'],
                        $stay['status'],
                    ]);
                }
            } elseif ($type === 'canteen') {
                fputcsv($handle, ['Reference', 'Event / Order', 'Requester', 'Location', 'Meal Type', 'Date', 'Time', 'Meals', 'Status']);
                foreach ($data['canteen']['orders'] as $order) {
                    fputcsv($handle, [
                        $order['reference'],
                        $order['name'],
                        $order['requester'],
                        $order['location'],
                        $order['meal_type'],
                        $order['date'],
                        $order['time'],
                        $order['meals'],
                        $order['status'],
                    ]);
                }
            } else {
                fputcsv($handle, ['Reference', 'Title', 'Purpose', 'Type', 'Special Approval', 'Requester', 'Location', 'Date', 'Start Time', 'End Time', 'Attendees', 'Status']);
                foreach ($data['reservations'] as $res) {
                    $csvSchedule = $this->reservationCsvSchedule($res);
                    fputcsv($handle, [
                        $res->reference ?? '—',
                        $res->title,
                        $res->purpose ?? '—',
                        ucfirst(str_replace('_', ' ', (string) ($res->type ?: 'standard'))),
                        $res->special_approval ? 'Yes' : 'No',
                        $res->requester?->name ?? '—',
                        $res->location?->name ?? '—',
                        $csvSchedule[0],
                        $csvSchedule[1],
                        $csvSchedule[2],
                        $res->attendee_count ?? '0',
                        $res->statusEnum()->label(),
                    ]);
                }
            }

            fclose($handle);
        }, 200, $headers);
    }

    private function viewData(Request $request): array
    {
        $payload = $this->feedPayload($request);
        $filters = $payload['filters'];

        return [
            'payload' => $payload,
            'data' => $payload['data'],
            'locations' => Location::query()->ordered()->get(),
            'categories' => ResourceCategory::query()->orderBy('name')->get(),
            'statuses' => ReservationStatus::listFilters(),
            'currentFilters' => $filters,
        ];
    }

    private function feedPayload(Request $request): array
    {
        $filters = $this->filterInput($request);
        $data = $this->reports->getReportData($filters);
        $query = array_filter($data['filters'], fn ($value) => $value !== null && $value !== '' && $value !== 'all');

        $utilization = $this->paginateList($data['resource_utilization'], $request, 'util_page', $query);
        $reservations = $this->paginateList($data['reservations'], $request, 'res_page', $query);
        $invoices = $this->paginateList($data['financial']['invoices']['rows'], $request, 'invoice_page', $query);
        $lecturers = $this->paginateList($data['financial']['by_lecturer'], $request, 'lecturer_page', $query);
        $hostelStays = $this->paginateList($data['hostel']['stays'], $request, 'hostel_page', $query);
        $canteenOrders = $this->paginateList($data['canteen']['orders'], $request, 'canteen_page', $query);

        $data['resource_utilization'] = $utilization['items'];
        $data['utilization_pager'] = $utilization['pager'];

        $data['reservation_rows'] = $reservations['items']->map(function ($res) {
            [$date, $time] = $this->reservationSchedule($res);

            return [
                'reference' => $res->reference ?? '—',
                'url' => $res->destinationUrl(),
                'title' => $res->title,
                'purpose' => $res->purpose ?: $res->title ?: '—',
                'type' => ucfirst(str_replace('_', ' ', (string) ($res->type ?: 'standard'))),
                'special_approval' => (bool) $res->special_approval,
                'requester' => $res->requester?->name ?? '—',
                'location' => $res->location?->name ?? '—',
                'date' => $date,
                'time' => $time,
                'attendees' => $res->attendee_count ?? '—',
                'status' => $res->statusEnum()->label(),
                'status_badge' => $res->statusEnum()->badgeClass(),
            ];
        })->values();
        $data['reservation_pager'] = $reservations['pager'];

        $data['financial']['invoices']['rows'] = $invoices['items'];
        $data['financial']['invoices']['pager'] = $invoices['pager'];
        $data['financial']['by_lecturer'] = $lecturers['items'];
        $data['financial']['lecturer_pager'] = $lecturers['pager'];

        $data['hostel']['stays'] = $hostelStays['items'];
        $data['hostel']['pager'] = $hostelStays['pager'];

        $data['canteen']['orders'] = $canteenOrders['items'];
        $data['canteen']['pager'] = $canteenOrders['pager'];

        unset($data['reservations']);

        $export = [];
        foreach (self::EXPORT_TYPES as $exportType) {
            $export[$exportType] = route('reports.export', array_merge($query, ['export_type' => $exportType]));
        }

        return [
            'filters' => $data['filters'],
            'data' => $data,
            'html' => view('reports.partials.results', ['data' => $data, 'export' => $export])->render(),
            'charts' => [
                'trend' => $data['booking_trend'],
                'category' => $data['category_breakdown'],
                'locations' => $data['location_chart'],
                'top_resources' => $data['top_resources_chart'],
                'revenue' => $data['financial']['invoices']['monthly_chart'],
                'canteen_trend' => $data['canteen']['trend_chart'],
            ],
            'export' => $export,
            'has_filters' => $this->hasUserFilters($filters),
        ];
    }

    private function filterInput(Request $request): array
    {
        return $request->only([
            'from_date',
            'to_date',
            'location_id',
            'resource_category_id',
            'status',
            'search',
            'usage_filter',
        ]);
    }

    private function hasUserFilters(array $filters): bool
    {
        return filled($filters['location_id'] ?? null)
            || filled($filters['resource_category_id'] ?? null)
            || filled($filters['status'] ?? null)
            || filled($filters['search'] ?? null)
            || filled($filters['from_date'] ?? null)
            || filled($filters['to_date'] ?? null)
            || (filled($filters['usage_filter'] ?? null) && $filters['usage_filter'] !== 'all');
    }

    /**
     * @return array{0:string,1:string}
     */
    private function reservationSchedule(\App\Models\Reservation $res): array
    {
        $timezone = (string) config('reservations.display_timezone', 'Asia/Colombo');
        if ($res->type === ReservationType::HOSTEL->value && $res->hostelStay?->check_in_at) {
            $stay = $res->hostelStay;
            $checkIn = $stay->check_in_at->timezone($timezone)->format('d M Y H:i');
            $checkOut = $stay->check_out_at?->timezone($timezone)->format('d M Y H:i') ?? '—';

            return [$checkIn.' – '.$checkOut, ''];
        }

        return [
            $res->reservation_date?->format('d M Y') ?? '—',
            trim(substr((string) $res->start_time, 0, 5).'–'.substr((string) $res->end_time, 0, 5), '–') ?: '—',
        ];
    }

    /**
     * @return array{0:string,1:string,2:string}
     */
    private function reservationCsvSchedule(\App\Models\Reservation $res): array
    {
        $timezone = (string) config('reservations.display_timezone', 'Asia/Colombo');
        if ($res->type === ReservationType::HOSTEL->value && $res->hostelStay?->check_in_at) {
            $stay = $res->hostelStay;

            return [
                $stay->check_in_at->timezone($timezone)->format('Y-m-d'),
                $stay->check_in_at->timezone($timezone)->format('H:i'),
                $stay->check_out_at?->timezone($timezone)->format('Y-m-d H:i') ?? '—',
            ];
        }

        return [
            $res->reservation_date?->format('Y-m-d') ?? '—',
            $res->start_time ?? '—',
            $res->end_time ?? '—',
        ];
    }

    private function paginateList(Collection|array $items, Request $request, string $pageKey, array $query): array
    {
        $collection = collect($items)->values();
        $total = $collection->count();
        $last = max(1, (int) ceil(max(1, $total) / self::PER_PAGE));
        $page = max(1, min((int) $request->input($pageKey, 1), $last));
        $slice = $collection->forPage($page, self::PER_PAGE)->values();

        $start = max(1, $page - 2);
        $end = min($last, $start + 4);
        $start = max(1, $end - 4);

        $url = function (int $pageNumber) use ($pageKey, $query): string {
            return route('reports.index', array_merge($query, [$pageKey => $pageNumber]));
        };

        $pages = [];
        for ($item = $start; $item <= $end; $item++) {
            $pages[] = [
                'page' => $item,
                'url' => $url($item),
                'active' => $item === $page,
            ];
        }

        return [
            'items' => $slice,
            'pager' => [
                'from' => $total ? (($page - 1) * self::PER_PAGE) + 1 : 0,
                'to' => min($total, $page * self::PER_PAGE),
                'total' => $total,
                'last' => $last,
                'prev' => $page > 1 ? $url($page - 1) : null,
                'next' => $page < $last ? $url($page + 1) : null,
                'pages' => $pages,
                'page_key' => $pageKey,
            ],
        ];
    }
}
