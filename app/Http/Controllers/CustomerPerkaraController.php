<?php

namespace App\Http\Controllers;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Concerns\FetchesPublicApiData;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class CustomerPerkaraController extends Controller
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

        $page = max(1, (int) $request->query('page', 1));
        $limit = 20;

        $bookingsRes = [];
        try {
            $bookingsRes = $this->api->get('/bookings/my', ['page' => $page, 'limit' => $limit]);
        } catch (LbhApiException) {
            $bookingsRes = ['data' => [], 'meta' => []];
        }

        $casesRes = [];
        try {
            $casesRes = $this->api->get('/cases/my-customer', ['page' => 1, 'limit' => 50]);
        } catch (LbhApiException) {
            $casesRes = ['data' => []];
        }

        $rawBookings = is_array($bookingsRes['data'] ?? null) ? $bookingsRes['data'] : [];
        $rawCases = is_array($casesRes['data'] ?? null) ? $casesRes['data'] : [];

        // Index cases by booking_id for enrichment
        $casesByBookingId = [];
        foreach ($rawCases as $c) {
            if (is_array($c) && !empty($c['booking_id'])) {
                $casesByBookingId[(string) $c['booking_id']] = $c;
            }
        }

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
        $seenCaseIds = [];

        foreach ($rawBookings as $b) {
            if (!is_array($b)) {
                continue;
            }

            $bookingId = (string) ($b['id'] ?? '');
            $linkedCase = $casesByBookingId[$bookingId] ?? ($b['legal_case'] ?? null);
            $caseId = is_array($linkedCase) ? ($linkedCase['id'] ?? null) : null;
            if ($caseId) {
                $seenCaseIds[(string) $caseId] = true;
            }

            $rawBookingStatus = strtoupper((string) ($b['status'] ?? 'PENDING'));
            $rawCaseStatus = is_array($linkedCase) ? strtoupper((string) ($linkedCase['status'] ?? '')) : '';

            $effectiveStatus = $rawCaseStatus !== '' ? $rawCaseStatus : $rawBookingStatus;
            $displayStatus = $statusLabels[$effectiveStatus] ?? $effectiveStatus;

            $createdAt = $b['created_at'] ?? null;
            $formattedDate = $createdAt
                ? Carbon::parse((string) $createdAt)->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d F Y')
                : '-';

            $docs = [];
            foreach (($b['booking_documents'] ?? []) as $doc) {
                if (!is_array($doc)) {
                    continue;
                }
                $docId = (string) ($doc['id'] ?? '');
                $downloadUrl = ($bookingId && $docId)
                    ? route('customer.perkaralama.downloadDocument', ['bookingId' => $bookingId, 'docId' => $docId])
                    : ($this->api->assetUrl($doc['file_url'] ?? null, '#') ?? '#');

                $docs[] = [
                    'document_id'           => $docId,
                    'booking_id'            => $bookingId,
                    'document_name'         => (string) ($doc['document_name'] ?? 'Dokumen'),
                    'document_file'         => (string) ($doc['file_url'] ?? ''),
                    'document_type'         => strtoupper((string) ($doc['document_type'] ?? 'PDF')),
                    'file_size'             => $this->formatBytes((int) ($doc['file_size'] ?? 0)),
                    'uploaded_at_formatted' => !empty($doc['uploaded_at'])
                        ? Carbon::parse((string) $doc['uploaded_at'])->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d M Y')
                        : $formattedDate,
                    'file_url'              => $downloadUrl,
                ];
            }

            // Include documents from linked LegalCase if present
            if (is_array($linkedCase) && is_array($linkedCase['documents'] ?? null)) {
                foreach ($linkedCase['documents'] as $cdoc) {
                    if (!is_array($cdoc)) {
                        continue;
                    }
                    $cdocId = (string) ($cdoc['id'] ?? '');
                    $downloadUrl = ($caseId && $cdocId)
                        ? route('customer.perkaralama.downloadCaseDocument', ['caseId' => $caseId, 'docId' => $cdocId])
                        : ($this->api->assetUrl($cdoc['file_url'] ?? null, '#') ?? '#');

                    $docs[] = [
                        'document_id'           => $cdocId,
                        'booking_id'            => $bookingId,
                        'case_id'               => $caseId,
                        'document_name'         => (string) ($cdoc['document_name'] ?? $cdoc['title'] ?? 'Dokumen Perkara'),
                        'document_file'         => (string) ($cdoc['file_url'] ?? ''),
                        'document_type'         => strtoupper((string) ($cdoc['document_type'] ?? 'PDF')),
                        'file_size'             => $this->formatBytes((int) ($cdoc['file_size'] ?? 0)),
                        'uploaded_at_formatted' => !empty($cdoc['created_at'])
                            ? Carbon::parse((string) $cdoc['created_at'])->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d M Y')
                            : $formattedDate,
                        'file_url'              => $downloadUrl,
                    ];
                }
            }

            $categoryLabel = $this->formatSpecializationLabel((string) ($b['case_classification'] ?? 'PERDATA'));
            $legalFieldName = (string) ($b['legal_field']['name'] ?? $b['service']['name'] ?? $categoryLabel);

            $bookings[] = [
                'booking_id'          => $bookingId,
                'case_id'             => $caseId,
                'case_number'         => (string) (($linkedCase['case_number'] ?? null) ?: ($b['registration_number'] ?? $b['booking_number'] ?? '-')),
                'registration_number' => (string) ($b['registration_number'] ?? $b['booking_number'] ?? '-'),
                'category_name'       => $categoryLabel,
                'legal_field_name'    => $legalFieldName,
                'applicant_name'      => (string) ($b['customer_name'] ?? $customer['full_name'] ?? '-'),
                'nik'                 => (string) ($b['customer_nik'] ?? $customer['nik_masked'] ?? '-'),
                'occupation'          => (string) ($b['occupation'] ?? '-'),
                'address'             => (string) ($b['applicant_address'] ?? $customer['address'] ?? '-'),
                'birth_place_date'    => (string) ($b['birth_place_date'] ?? '-'),
                'phone'               => (string) ($b['applicant_phone'] ?? $customer['phone_number'] ?? '-'),
                'email'               => (string) ($b['applicant_email'] ?? $customer['email'] ?? '-'),
                'defendant_name'      => (string) ($b['defendant_name'] ?? '-'),
                'consultation_title'  => (string) ($b['consultation_title'] ?? $b['topic'] ?? '-'),
                'case_summary'        => (string) ($b['case_summary'] ?? $b['customer_note'] ?? '-'),
                'booking_status'      => $rawBookingStatus,
                'revision_note'       => (string) ($b['revision_note'] ?? ''),
                'display_status'      => $displayStatus,
                'created_at'          => $createdAt,
                'formatted_date'      => $formattedDate,
                'documents'           => $docs,
                'resubmit_url'        => route('customer.perkaralama.resubmit', ['bookingId' => $bookingId]),
                'draft_url'           => route('customer.buatkonsultasi.index', ['draft_id' => $bookingId]),
                'upload_url'          => route('customer.perkaralama.uploadDocument', ['bookingId' => $bookingId]),
            ];
        }

        // Also include standalone cases created directly by Admin without a booking
        foreach ($rawCases as $c) {
            if (!is_array($c)) {
                continue;
            }
            $cId = (string) ($c['id'] ?? '');
            if ($cId === '' || isset($seenCaseIds[$cId])) {
                continue;
            }
            $rawCaseStatus = strtoupper((string) ($c['status'] ?? 'ACTIVE'));
            $createdAt = $c['created_at'] ?? null;
            $formattedDate = $createdAt
                ? Carbon::parse((string) $createdAt)->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d F Y')
                : '-';

            $bookings[] = [
                'booking_id'          => $cId,
                'case_id'             => $cId,
                'case_number'         => (string) ($c['case_number'] ?? '-'),
                'registration_number' => (string) ($c['office_case_number'] ?? $c['case_number'] ?? '-'),
                'category_name'       => $this->formatSpecializationLabel((string) ($c['case_category'] ?? 'PERDATA')),
                'legal_field_name'    => (string) ($c['service']['name'] ?? $this->formatSpecializationLabel((string) ($c['case_category'] ?? 'PERDATA'))),
                'applicant_name'      => (string) ($customer['full_name'] ?? '-'),
                'nik'                 => (string) ($customer['nik_masked'] ?? '-'),
                'occupation'          => '-',
                'address'             => (string) ($customer['address'] ?? '-'),
                'birth_place_date'    => '-',
                'phone'               => (string) ($customer['phone_number'] ?? '-'),
                'email'               => (string) ($customer['email'] ?? '-'),
                'defendant_name'      => '-',
                'consultation_title'  => (string) ($c['title'] ?? '-'),
                'case_summary'        => (string) ($c['description'] ?? '-'),
                'booking_status'      => $rawCaseStatus,
                'revision_note'       => '',
                'display_status'      => $statusLabels[$rawCaseStatus] ?? $rawCaseStatus,
                'created_at'          => $createdAt,
                'formatted_date'      => $formattedDate,
                'documents'           => [],
                'resubmit_url'        => '',
                'draft_url'           => '',
                'upload_url'          => route('customer.perkaralama.uploadDocument', ['bookingId' => $cId]),
                'is_standalone_case'  => true,
            ];
        }

        $meta = is_array($bookingsRes['meta'] ?? null) ? $bookingsRes['meta'] : [];
        $totalBookings = (int) ($meta['total'] ?? count($bookings));
        $totalPages = max(1, (int) ($meta['totalPages'] ?? 1));
        $currentPage = $page;

        return view('customer.perkaralama.index', compact(
            'customer',
            'bookings',
            'totalBookings',
            'totalPages',
            'currentPage'
        ));
    }

    public function uploadDocument(Request $request, string $bookingId): RedirectResponse
    {
        $validated = $request->validate([
            'document_name' => ['required', 'string', 'min:3', 'max:200'],
            'document_file' => ['required', 'file', 'mimes:pdf,doc,docx,png,jpg,jpeg', 'max:5120'],
            'document_type' => ['nullable', 'string', 'max:50'],
            'case_id'       => ['nullable', 'uuid'],
            'target_type'   => ['nullable', 'in:booking,case'],
        ], [
            'document_name.required' => 'Nama dokumen wajib diisi.',
            'document_name.min'      => 'Nama dokumen minimal 3 karakter.',
            'document_file.required' => 'Berkas dokumen wajib diunggah.',
            'document_file.mimes'    => 'Format dokumen harus PDF, DOC, DOCX, PNG, JPG, atau JPEG.',
            'document_file.max'      => 'Ukuran dokumen maksimal 5 MB.',
        ]);

        $file = $request->file('document_file');
        $targetType = (string) $request->input('target_type', 'booking');
        $caseId = trim((string) $request->input('case_id', ''));

        try {
            if ($targetType === 'case' && $caseId !== '') {
                $docType = strtoupper((string) ($validated['document_type'] ?? 'BUKTI_KASUS'));
                $allowedCaseTypes = ['SURAT_KUASA', 'SKTM', 'BUKTI_KASUS', 'VISUM', 'RESUME', 'LAINNYA'];
                if (!in_array($docType, $allowedCaseTypes, true)) {
                    $docType = 'BUKTI_KASUS';
                }

                $this->api->upload(
                    'POST',
                    "/cases/{$caseId}/documents",
                    [
                        'document_name' => $validated['document_name'],
                        'title'         => $validated['document_name'],
                        'document_type' => $docType,
                    ],
                    ['document' => $file]
                );
            } else {
                $this->api->upload(
                    'POST',
                    "/bookings/{$bookingId}/documents",
                    [
                        'document_name' => $validated['document_name'],
                        'document_type' => $validated['document_type'] ?? 'ADDITIONAL_DOC',
                    ],
                    ['file' => $file]
                );
            }

            return back()->with('success', "Dokumen \"{$validated['document_name']}\" berhasil diunggah.");
        } catch (LbhApiException $e) {
            return back()
                ->withErrors($e->toValidationErrors())
                ->with('error', $e->friendlyMessage());
        }
    }

    public function resubmit(Request $request, string $bookingId): RedirectResponse
    {
        try {
            $response = $this->api->patch("/bookings/{$bookingId}/resubmit", []);
            return back()->with('success', $response['message'] ?? 'Perkara berhasil diajukan ulang untuk ditinjau Admin.');
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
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

    public function downloadCaseDocument(string $caseId, string $docId): SymfonyResponse|RedirectResponse
    {
        try {
            return $this->api->proxyDownload("/cases/{$caseId}/documents/{$docId}/download");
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
