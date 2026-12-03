<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Concerns\FetchesPublicApiData;
use App\Http\Controllers\Controller;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class KonsultasiPerkaraController extends Controller
{
    use FetchesPublicApiData;

    public function __construct(protected LbhApiService $api)
    {
    }

    protected function getAdminInfo(): array
    {
        $sessionAdmin = session('admin_user', session('user', []));
        $fullName = (string) ($sessionAdmin['full_name'] ?? 'Admin');

        return [
            'admin_id'  => $sessionAdmin['admin_id'] ?? ($sessionAdmin['id'] ?? null),
            'full_name' => $fullName,
            'initial'   => strtoupper(substr(trim($fullName) ?: 'A', 0, 1)),
        ];
    }

    protected function mapBooking(array $b): array
    {
        $id = (string) ($b['id'] ?? '');
        $statusUpper = strtoupper((string) ($b['status'] ?? 'PENDING'));
        $statusLabels = [
            'DRAFT'          => 'Draft',
            'PENDING'        => 'Menunggu Verifikasi',
            'NEEDS_REVISION' => 'Perlu Perbaikan',
            'APPROVED'       => 'Dalam Proses',
            'REJECTED'       => 'Ditolak',
            'CANCELLED'      => 'Dibatalkan',
            'COMPLETED'      => 'Selesai',
        ];

        $linkedCase = is_array($b['legal_case'] ?? null) ? $b['legal_case'] : null;
        $caseStatusUpper = $linkedCase ? strtoupper((string) ($linkedCase['status'] ?? '')) : '';
        if (in_array($caseStatusUpper, ['CLOSED', 'ARCHIVED'], true)) {
            $displayStatus = 'Selesai';
        } else {
            $displayStatus = $statusLabels[$statusUpper] ?? $statusUpper;
        }

        $createdCarbon = !empty($b['created_at'])
            ? Carbon::parse((string) $b['created_at'])->timezone('Asia/Jakarta')
            : Carbon::now('Asia/Jakarta');

        $lawyerObj = $linkedCase['lawyer'] ?? ($b['schedule']['lawyer'] ?? null);
        $lawyerName = is_array($lawyerObj) && !empty($lawyerObj['full_name'])
            ? (string) $lawyerObj['full_name']
            : 'Belum dipilih';

        $catLabel = $this->formatSpecializationLabel((string) ($b['case_classification'] ?? 'PERDATA'));
        $legalFieldName = (string) ($b['legal_field']['name'] ?? $b['service']['name'] ?? $catLabel);

        $docs = [];
        foreach (($b['booking_documents'] ?? []) as $doc) {
            if (!is_array($doc)) {
                continue;
            }
            $docId = (string) ($doc['id'] ?? '');
            $docs[] = [
                'document_id'   => $docId,
                'document_name' => (string) ($doc['document_name'] ?? 'Dokumen'),
                'file_size'     => $this->formatBytes((int) ($doc['file_size'] ?? 0)),
                'document_type' => strtoupper((string) ($doc['document_type'] ?? 'PDF')),
                'download_url'  => ($id !== '' && $docId !== '')
                    ? route('admin.perkara.document.download', ['bookingId' => $id, 'docId' => $docId])
                    : '#',
            ];
        }

        return [
            'booking_id'          => $id,
            'case_code'           => (string) ($b['registration_number'] ?? $b['booking_number'] ?? $id),
            'case_classification' => (string) ($b['case_classification'] ?? 'PERDATA'),
            'service_id'          => $b['service_id'] ?? null,
            'legal_field_id'      => $b['legal_field_id'] ?? null,
            'consultation_title'  => (string) ($b['consultation_title'] ?? $b['topic'] ?? '-'),
            'applicant_name'      => (string) ($b['customer_name'] ?? ($b['customer']['full_name'] ?? '-')),
            'lawyer_id'           => is_array($lawyerObj) ? ($lawyerObj['id'] ?? null) : null,
            'lawyer_name'         => $lawyerName,
            'category_name'       => $catLabel,
            'legal_field_name'    => $legalFieldName,
            'created_at'          => $createdCarbon->locale('id')->translatedFormat('j M Y'),
            'submitted_datetime'  => $createdCarbon->locale('id')->translatedFormat('j F Y, H:i') . ' WIB',
            'booking_status'      => $displayStatus,
            'raw_status'          => $statusUpper,
            'stage'               => (int) ($b['stage'] ?? 1),
            'doc_title'           => (string) ($b['doc_title'] ?: ($b['consultation_title'] ?? $b['topic'] ?? 'Pengajuan Dokumen Awal')),
            'case_summary'        => (string) ($b['case_summary'] ?: ($b['customer_note'] ?: ($b['topic'] ?? '-'))),
            'revision_note'       => (string) ($b['revision_note'] ?? ''),
            'documents'           => $docs,
        ];
    }

    protected function resolveBookingByIdentifier(string $identifier): ?array
    {
        // Direct UUID lookup via GET /bookings/:id
        if (preg_match('/^[0-9a-fA-F-]{36}$/', $identifier)) {
            try {
                $res = $this->api->get("/bookings/{$identifier}");
                if (is_array($res['data'] ?? null)) {
                    return $res['data'];
                }
            } catch (LbhApiException) {
            }
        }

        // Fallback: lookup by registration_number or booking_number
        $list = $this->api->getData('/bookings', ['limit' => 100], true, []);
        if (is_array($list)) {
            foreach ($list as $b) {
                if (!is_array($b)) {
                    continue;
                }
                if (
                    ($b['id'] ?? null) === $identifier
                    || ($b['registration_number'] ?? null) === $identifier
                    || ($b['booking_number'] ?? null) === $identifier
                ) {
                    return $b;
                }
            }
        }

        return null;
    }

    public function index(): View
    {
        $admin = $this->getAdminInfo();
        $rawBookings = $this->api->getData('/bookings', ['limit' => 100], true, []);
        $cases = [];

        if (is_array($rawBookings)) {
            foreach ($rawBookings as $b) {
                if (is_array($b)) {
                    $cases[] = $this->mapBooking($b);
                }
            }
        }

        $stats = [
            'total'      => count($cases),
            'in_process' => count(array_filter($cases, fn ($c) => in_array($c['booking_status'], ['Dalam Proses', 'Menunggu Verifikasi', 'Perlu Perbaikan'], true))),
            'categories' => count(array_unique(array_column($cases, 'category_name'))),
            'completed'  => count(array_filter($cases, fn ($c) => $c['booking_status'] === 'Selesai')),
        ];

        return view('admin.perkara.index', compact('admin', 'cases', 'stats'));
    }

    public function show(string $caseCode): View|RedirectResponse
    {
        $admin = $this->getAdminInfo();
        $raw = $this->resolveBookingByIdentifier($caseCode);

        if (!$raw) {
            return redirect()
                ->route('admin.perkara.index')
                ->with('error', 'Data permohonan perkara tidak ditemukan.');
        }

        $case = $this->mapBooking($raw);

        return view('admin.perkara.show', compact('admin', 'case'));
    }

    public function requestRevision(Request $request, string $caseCode): RedirectResponse
    {
        $validated = $request->validate([
            'revision_note' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'revision_note.required' => 'Catatan perbaikan wajib diisi.',
            'revision_note.min'      => 'Catatan perbaikan minimal 5 karakter.',
        ]);

        $raw = $this->resolveBookingByIdentifier($caseCode);
        if (!$raw || empty($raw['id'])) {
            return redirect()->route('admin.perkara.index')->with('error', 'Booking tidak ditemukan.');
        }

        try {
            $response = $this->api->patch("/bookings/{$raw['id']}/request-revision", [
                'revision_note' => $validated['revision_note'],
            ]);

            return redirect()
                ->route('admin.perkara.index')
                ->with('success', $response['message'] ?? 'Permintaan perbaikan telah dikirim kepada klien.');
        } catch (LbhApiException $e) {
            return back()
                ->withErrors($e->toValidationErrors())
                ->with('error', $e->friendlyMessage());
        }
    }

    public function seleksi(string $caseCode): View|RedirectResponse
    {
        $admin = $this->getAdminInfo();
        $raw = $this->resolveBookingByIdentifier($caseCode);

        if (!$raw) {
            return redirect()
                ->route('admin.perkara.index')
                ->with('error', 'Data permohonan perkara tidak ditemukan.');
        }

        $case = $this->mapBooking($raw);

        // Fetch lawyer candidates with workload via GET /lawyers/selection
        $rawSelection = $this->api->getData('/lawyers/selection', [], true, []);
        $lawyers = [];

        if (is_array($rawSelection)) {
            foreach ($rawSelection as $l) {
                if (!is_array($l)) {
                    continue;
                }
                $specs = is_array($l['specializations'] ?? null) ? $l['specializations'] : [];
                $specLabels = array_map(fn ($s) => $this->formatSpecializationLabel((string) $s), $specs);
                $matchesSpec = in_array($case['case_classification'], $specs, true);
                $activeCases = (int) ($l['active_cases_count'] ?? 0);
                $completedCases = (int) ($l['completed_cases_count'] ?? 0);

                $score = ($matchesSpec ? 95 : 82) - min(15, $activeCases * 2);

                $lawyers[] = [
                    'lawyer_id'      => (string) ($l['id'] ?? ''),
                    'full_name'      => (string) ($l['full_name'] ?? 'Advokat'),
                    'specialization' => !empty($specLabels) ? implode(', ', $specLabels) : 'Umum',
                    'active_cases'   => $activeCases,
                    'completed_cases'=> $completedCases,
                    'matches_spec'   => $matchesSpec,
                    'match_score'    => "{$score}% Cocok",
                    'experience'     => "{$completedCases} perkara selesai",
                    'availability'   => $activeCases < 5 ? 'Tersedia' : 'Sibuk',
                ];
            }
        }

        // Sort so matching specialization + lowest workload comes first
        usort($lawyers, static function (array $a, array $b): int {
            if ($a['matches_spec'] !== $b['matches_spec']) {
                return $b['matches_spec'] <=> $a['matches_spec'];
            }
            return $a['active_cases'] <=> $b['active_cases'];
        });

        $recommendedLawyer = $lawyers[0] ?? [
            'lawyer_id'      => '',
            'full_name'      => 'Belum ada advokat aktif',
            'specialization' => '-',
            'active_cases'   => 0,
            'match_score'    => '0% Cocok',
            'experience'     => '-',
            'availability'   => 'Tidak tersedia',
        ];

        return view('admin.perkara.seleksi', compact('admin', 'case', 'lawyers', 'recommendedLawyer'));
    }

    public function assignLawyer(Request $request, string $caseCode): RedirectResponse
    {
        $validated = $request->validate([
            'selected_lawyer_id' => ['required', 'uuid'],
            'decision_note'      => ['nullable', 'string', 'max:1000'],
            'case_type'          => ['nullable', 'in:PRO_BONO,PAID'],
        ], [
            'selected_lawyer_id.required' => 'Silakan jalankan seleksi atau pilih advokat pengganti terlebih dahulu.',
            'selected_lawyer_id.uuid'     => 'ID advokat terpilih tidak valid.',
        ]);

        $raw = $this->resolveBookingByIdentifier($caseCode);
        if (!$raw || empty($raw['id'])) {
            return redirect()->route('admin.perkara.index')->with('error', 'Booking tidak ditemukan.');
        }

        $payload = array_filter([
            'lawyer_id'      => $validated['selected_lawyer_id'],
            'case_category'  => $raw['case_classification'] ?? null,
            'case_type'      => $validated['case_type'] ?? 'PAID',
            'service_id'     => $raw['service_id'] ?? null,
            'legal_field_id' => $raw['legal_field_id'] ?? null,
            'decision_note'  => $validated['decision_note'] ?? 'Penugasan advokat disetujui oleh Admin.',
        ], static fn ($v) => $v !== null && $v !== '');

        try {
            $response = $this->api->post("/bookings/{$raw['id']}/assign-lawyer", $payload);
            return redirect()
                ->route('admin.perkara.index')
                ->with('success', $response['message'] ?? 'Penugasan advokat berhasil disetujui dan perkara telah aktif.');
        } catch (LbhApiException $e) {
            return back()
                ->withErrors($e->toValidationErrors())
                ->with('error', $e->friendlyMessage());
        }
    }

    public function downloadDocument(string $bookingId, string $docId): SymfonyResponse|RedirectResponse
    {
        try {
            return $this->api->proxyDownload("/bookings/{$bookingId}/documents/{$docId}/download");
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
        }
    }

    protected function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '-';
        }
        $units = ['B', 'KB', 'MB', 'GB'];
        $pow = min((int) floor(log($bytes, 1024)), count($units) - 1);
        return round($bytes / (1024 ** $pow), 1) . ' ' . $units[$pow];
    }
}
