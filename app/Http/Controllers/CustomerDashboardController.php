<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FetchesPublicApiData;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerDashboardController extends Controller
{
    use FetchesPublicApiData;

    public function __construct(protected LbhApiService $api)
    {
    }

    public function index(Request $request): View
    {
        $customer = session('customer_user', session('user', [
            'full_name' => 'Klien',
            'email'     => '',
        ]));

        $dashboard = $this->api->getData('/customers/me/dashboard', [], true, []);
        if (!is_array($dashboard)) {
            $dashboard = [];
        }

        $metrics = $dashboard['metrics'] ?? [
            'total_bookings'       => 0,
            'active_cases'         => 0,
            'needs_revision_count' => 0,
            'completed_cases'      => 0,
        ];

        $recentBookingsRaw = is_array($dashboard['recent_bookings'] ?? null) ? $dashboard['recent_bookings'] : [];
        $activeCasesRaw = is_array($dashboard['active_cases'] ?? null) ? $dashboard['active_cases'] : [];
        $upcomingSchedules = is_array($dashboard['upcoming_schedules'] ?? null) ? $dashboard['upcoming_schedules'] : [];

        $statusLabels = [
            'DRAFT'          => 'Draft',
            'PENDING'        => 'Menunggu Verifikasi',
            'NEEDS_REVISION' => 'Perlu Revisi',
            'APPROVED'       => 'Dalam Proses',
            'REJECTED'       => 'Ditolak',
            'CANCELLED'      => 'Dibatalkan',
            'COMPLETED'      => 'Selesai',
            'ACTIVE'         => 'Dalam Proses',
            'IN_PROGRESS'    => 'Dalam Proses',
            'ON_HOLD'        => 'Ditunda',
            'CLOSED'         => 'Selesai',
            'ARCHIVED'       => 'Selesai',
        ];

        $bookings = [];
        foreach ($recentBookingsRaw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $rawStatus = strtoupper((string) ($item['status'] ?? 'PENDING'));
            $createdAt = $item['created_at'] ?? null;
            $formattedDate = $createdAt
                ? Carbon::parse((string) $createdAt)->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d F Y')
                : '-';

            $bookings[] = [
                'booking_id'         => $item['id'] ?? '',
                'case_number'        => (string) ($item['registration_number'] ?? $item['booking_number'] ?? '-'),
                'legal_field_name'   => (string) ($item['service']['name'] ?? $this->formatSpecializationLabel((string) ($item['case_classification'] ?? 'PERDATA'))),
                'consultation_title' => (string) ($item['consultation_title'] ?? $item['topic'] ?? '-'),
                'booking_status'     => strtolower($rawStatus),
                'display_status'     => $statusLabels[$rawStatus] ?? $rawStatus,
                'created_at'         => $createdAt,
                'formatted_date'     => $formattedDate,
            ];
        }

        $company = $this->fetchCompanyProfile($this->api);
        $whatsapp = $company['whatsapp'];

        return view('customer.index', compact(
            'customer',
            'bookings',
            'metrics',
            'activeCasesRaw',
            'upcomingSchedules',
            'whatsapp'
        ));
    }
}
