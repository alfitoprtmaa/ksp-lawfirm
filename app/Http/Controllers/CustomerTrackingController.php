<?php

namespace App\Http\Controllers;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Concerns\FetchesPublicApiData;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class CustomerTrackingController extends Controller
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

        $rawBookings = $this->api->getData('/bookings/my', ['limit' => 50], true, []);
        if (!is_array($rawBookings)) {
            $rawBookings = [];
        }

        $allBookings = [];
        foreach ($rawBookings as $b) {
            if (!is_array($b)) {
                continue;
            }
            $allBookings[] = [
                'booking_id'          => (string) ($b['id'] ?? ''),
                'registration_number' => (string) ($b['registration_number'] ?? $b['booking_number'] ?? '-'),
                'category_name'       => $this->formatSpecializationLabel((string) ($b['case_classification'] ?? 'PERDATA')),
                'raw'                 => $b,
            ];
        }

        $selectedId = (string) $request->query('booking_id', '');
        $selectedEntry = null;
        foreach ($allBookings as $entry) {
            if ($selectedId !== '' && $entry['booking_id'] === $selectedId) {
                $selectedEntry = $entry;
                break;
            }
        }
        if ($selectedEntry === null && !empty($allBookings)) {
            $selectedEntry = $allBookings[0];
        }

        $activeCase = null;
        if ($selectedEntry !== null) {
            $rawBooking = $selectedEntry['raw'];
            $bookingId = $selectedEntry['booking_id'];

            $tracking = [];
            try {
                $trackingRes = $this->api->get("/bookings/{$bookingId}/tracking");
                $tracking = is_array($trackingRes['data'] ?? null) ? $trackingRes['data'] : [];
            } catch (LbhApiException) {
                $tracking = [];
            }

            $latestUpdateData = null;
            $caseId = $tracking['case_id'] ?? null;
            if (!empty($caseId)) {
                try {
                    $latestRes = $this->api->get("/cases/{$caseId}/latest-update");
                    $latestUpdateData = is_array($latestRes['data'] ?? null) ? $latestRes['data'] : null;
                } catch (LbhApiException) {
                    $latestUpdateData = null;
                }
            }

            $activeCase = $this->buildActiveCaseViewData($rawBooking, $tracking, $latestUpdateData);
        }

        return view('customer.tracking.index', compact(
            'customer',
            'allBookings',
            'activeCase'
        ));
    }

    protected function buildActiveCaseViewData(array $booking, array $tracking, ?array $latestUpdateData): array
    {
        $statusLabels = [
            'DRAFT'          => 'Draft',
            'PENDING'        => 'Menunggu Verifikasi Admin',
            'NEEDS_REVISION' => 'Perlu Revisi Berkas',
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

        $execStatusLabels = [
            'PLANNED'     => 'Direncanakan',
            'IN_PROGRESS' => 'Dalam Proses',
            'COMPLETED'   => 'Selesai',
            'POSTPONED'   => 'Ditunda',
            'CANCELLED'   => 'Dibatalkan',
        ];

        $rawStatus = strtoupper((string) ($tracking['case_status'] ?? $tracking['status'] ?? $booking['status'] ?? 'PENDING'));
        $bookingStatus = strtoupper((string) ($tracking['status'] ?? $booking['status'] ?? 'PENDING'));
        $displayStatus = $statusLabels[$rawStatus] ?? $rawStatus;

        $createdAt = !empty($booking['created_at'])
            ? Carbon::parse((string) $booking['created_at'])->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d F Y')
            : '-';

        $assignedLawyer = $tracking['assigned_lawyer'] ?? null;
        $lawyerData = null;
        $lawyerNameDefault = 'Tim Advokat KSP';

        if (is_array($assignedLawyer) && !empty($assignedLawyer['full_name'])) {
            $lawyerNameDefault = (string) $assignedLawyer['full_name'];
            $specs = is_array($assignedLawyer['specializations'] ?? null)
                ? array_map(fn ($s) => $this->formatSpecializationLabel((string) $s), $assignedLawyer['specializations'])
                : [];

            $lawyerData = [
                'lawyer_id'        => $assignedLawyer['id'] ?? '',
                'full_name'        => $lawyerNameDefault,
                'specialization'   => !empty($specs) ? implode(', ', $specs) : 'Advokat',
                'self_description' => 'Advokat yang ditugaskan menangani perkara Anda di Ketut Surya Putra & Partners.',
                'photo_url'        => $this->api->assetUrl($assignedLawyer['photo_url'] ?? null, asset('images/lawyers/ketut.jpeg')),
                'photo_path'       => 'images/lawyers/ketut.jpeg',
                'linkedin_url'     => $assignedLawyer['linkedin_url'] ?? '#',
            ];
        }

        // Map updates from tracking (fallback to latestUpdateData if updates array is empty)
        $rawUpdates = is_array($tracking['updates'] ?? null) ? $tracking['updates'] : [];
        if (empty($rawUpdates) && is_array($latestUpdateData['latest_update'] ?? null)) {
            $rawUpdates = [$latestUpdateData['latest_update']];
        }

        $executions = [];
        $finalMilestones = [];
        $initials = collect(explode(' ', preg_replace('/[^A-Za-z\s]/', '', $lawyerNameDefault)))
            ->filter()
            ->take(2)
            ->map(fn ($w) => strtoupper(substr($w, 0, 1)))
            ->implode('') ?: 'AD';

        foreach ($rawUpdates as $upd) {
            if (!is_array($upd)) {
                continue;
            }
            $actionDate = !empty($upd['action_date'])
                ? Carbon::parse((string) $upd['action_date'])->timezone('Asia/Jakarta')
                : Carbon::now('Asia/Jakarta');

            $execTime = (string) ($upd['execution_time'] ?? $actionDate->format('H:i'));
            $execStatus = strtoupper((string) ($upd['execution_status'] ?? 'IN_PROGRESS'));
            $desc = (string) ($upd['description'] ?? '');
            $title = (string) ($upd['action_title'] ?? 'Perkembangan Perkara');

            $attachments = [];
            if (!empty($upd['attachment_url'])) {
                $attUrl = $this->api->assetUrl((string) $upd['attachment_url'], '#');
                $attachments[] = [
                    'name' => basename((string) $upd['attachment_url']),
                    'size' => 'Lampiran',
                    'url'  => $attUrl,
                ];
            }

            $executions[] = [
                'execution_id'         => (string) ($upd['id'] ?? ''),
                'booking_id'           => (string) ($tracking['booking_id'] ?? $booking['id'] ?? ''),
                'title'                => $title,
                'execution_date'       => $actionDate->format('Y-m-d'),
                'execution_date_short' => $actionDate->locale('id')->translatedFormat('d M Y'),
                'execution_date_full'  => $actionDate->locale('id')->translatedFormat('d F Y'),
                'execution_time'       => $execTime,
                'short_note'           => Str::limit($title . ($desc !== '' ? ' — ' . $desc : ''), 160),
                'desc_box'             => $desc !== '' ? $desc : $title,
                'execution_status'     => strtolower($execStatus),
                'status_label'         => $execStatusLabels[$execStatus] ?? $execStatus,
                'lawyer_name'          => $lawyerNameDefault,
                'lawyer_initials'      => $initials,
                'lawyer_role'          => 'Advokat Penanggung Jawab',
                'attachments'          => $attachments,
            ];

            $finalMilestones[] = [
                'title'            => $title,
                'datetime_short'   => $actionDate->locale('id')->translatedFormat('d M Y') . ', ' . $execTime,
                'datetime_full'    => $actionDate->locale('id')->translatedFormat('d F Y') . ', ' . $execTime . ' WIB',
                'summary'          => Str::limit($desc !== '' ? $desc : $title, 180),
                'full_description' => $desc !== '' ? $desc : $title,
                'attachments'      => $attachments,
            ];
        }

        $categoryName = $this->formatSpecializationLabel((string) ($booking['case_classification'] ?? 'PERDATA'));
        $legalFieldName = (string) ($tracking['legal_field']['name'] ?? $booking['legal_field']['name'] ?? $tracking['service']['name'] ?? $categoryName);
        $currentStage = max(1, min(4, (int) ($tracking['stage'] ?? 1)));

        return [
            'booking_id'            => (string) ($tracking['booking_id'] ?? $booking['id'] ?? ''),
            'case_id'               => $tracking['case_id'] ?? null,
            'registration_number'   => (string) ($tracking['registration_number'] ?? $tracking['case_number'] ?? $booking['registration_number'] ?? $booking['booking_number'] ?? '-'),
            'category_name'         => $categoryName,
            'legal_field_name'      => $legalFieldName,
            'short_legal_field'     => $legalFieldName,
            'consultation_title'    => (string) ($booking['consultation_title'] ?? $booking['topic'] ?? ($latestUpdateData['title'] ?? '-')),
            'case_summary'          => (string) ($booking['case_summary'] ?? $booking['customer_note'] ?? '-'),
            'booking_status'        => strtolower($bookingStatus),
            'booking_status_label'  => $statusLabels[$bookingStatus] ?? $bookingStatus,
            'display_status'        => $displayStatus,
            'revision_note'         => (string) ($tracking['revision_note'] ?? $booking['revision_note'] ?? ''),
            'created_date_label'    => $createdAt,
            'submitted_date_label'  => $createdAt,
            'current_stage'         => $currentStage,
            'stages'                => is_array($tracking['stages'] ?? null) ? $tracking['stages'] : [],
            'whatsapp_redirect_url' => $tracking['whatsapp_redirect_url'] ?? null,
            'latest_update'         => $latestUpdateData['latest_update'] ?? null,
            'lawyer'                => $lawyerData,
            'executions'            => $executions,
            'final_milestones'      => $finalMilestones,
        ];
    }
}
