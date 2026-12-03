<?php

namespace App\Http\Controllers;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Concerns\FetchesPublicApiData;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerBuatKonsultasiController extends Controller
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

        $masterData = $this->api->getData('/master-data', [], true, []);
        if (!is_array($masterData)) {
            $masterData = [];
        }

        // Case categories (CaseCategory enum values from /master-data)
        $problemCategories = [];
        foreach (($masterData['case_categories'] ?? []) as $cat) {
            if (!is_array($cat)) {
                continue;
            }
            $problemCategories[] = [
                'category_id'   => (string) ($cat['value'] ?? ''),
                'category_name' => (string) ($cat['label'] ?? $cat['value'] ?? ''),
                'description'   => (string) ($cat['description'] ?? ''),
            ];
        }

        // Legal fields (Practicing Areas UUIDs from /master-data)
        $rawLegalFields = $masterData['legal_fields'] ?? $this->api->getData('/legal-fields', [], false, []);
        $legalFields = [];
        if (is_array($rawLegalFields)) {
            foreach ($rawLegalFields as $field) {
                if (!is_array($field) || (array_key_exists('is_active', $field) && !$field['is_active'])) {
                    continue;
                }
                $legalFields[] = [
                    'legal_field_id' => (string) ($field['id'] ?? ''),
                    'field_name'     => (string) ($field['name'] ?? ''),
                    'description'    => (string) ($field['description'] ?? ''),
                ];
            }
        }

        // Legal services (UUIDs from /master-data)
        $rawServices = $masterData['services'] ?? $this->api->getData('/services', [], false, []);
        $services = [];
        if (is_array($rawServices)) {
            foreach ($rawServices as $svc) {
                if (!is_array($svc) || (array_key_exists('is_active', $svc) && !$svc['is_active'])) {
                    continue;
                }
                $services[] = [
                    'id'          => (string) ($svc['id'] ?? ''),
                    'name'        => (string) ($svc['name'] ?? ''),
                    'description' => (string) ($svc['description'] ?? ''),
                ];
            }
        }

        // Available consultation schedules from GET /schedules
        $rawSchedules = $this->api->getData('/schedules', ['limit' => 50], true, []);
        $schedules = [];
        $now = Carbon::now('Asia/Jakarta');
        if (is_array($rawSchedules)) {
            foreach ($rawSchedules as $sch) {
                if (!is_array($sch)) {
                    continue;
                }
                $isAvailable = (bool) ($sch['is_available'] ?? false);
                $status = strtoupper((string) ($sch['status'] ?? 'SCHEDULED'));
                if (!$isAvailable || $status === 'CANCELLED') {
                    continue;
                }
                $start = !empty($sch['start_time']) ? Carbon::parse((string) $sch['start_time'])->timezone('Asia/Jakarta') : null;
                $end = !empty($sch['end_time']) ? Carbon::parse((string) $sch['end_time'])->timezone('Asia/Jakarta') : null;
                if ($start && $start->lt($now->copy()->subHours(2))) {
                    continue;
                }

                $lawyerName = $sch['lawyer']['full_name'] ?? 'Tim Advokat KSP';
                $label = $start
                    ? $start->locale('id')->translatedFormat('d M Y, H:i') . ($end ? ' - ' . $end->format('H:i') : '') . ' WIB — ' . $lawyerName
                    : $lawyerName;

                $schedules[] = [
                    'id'          => (string) ($sch['id'] ?? ''),
                    'label'       => $label,
                    'location'    => (string) ($sch['location'] ?? 'Kantor KSP / Online'),
                    'lawyer_name' => (string) $lawyerName,
                ];
            }
        }

        // Load existing DRAFT booking if requested (?draft_id=...) or latest customer DRAFT
        $draft = [];
        $draftId = $request->query('draft_id');
        $draftBookings = $this->api->getData('/bookings/my', ['status' => 'DRAFT', 'limit' => 10], true, []);
        if (is_array($draftBookings) && !empty($draftBookings)) {
            $selectedDraft = null;
            if (!empty($draftId)) {
                foreach ($draftBookings as $b) {
                    if (is_array($b) && ($b['id'] ?? null) === $draftId) {
                        $selectedDraft = $b;
                        break;
                    }
                }
            } elseif ($request->query('resume_draft') === '1') {
                $selectedDraft = $draftBookings[0];
            }

            if (is_array($selectedDraft)) {
                $draftId = (string) ($selectedDraft['id'] ?? '');
                $draft = [
                    'applicant_name'      => $selectedDraft['customer_name'] ?? '',
                    'nik'                 => $selectedDraft['customer_nik'] ?? '',
                    'phone'               => $selectedDraft['applicant_phone'] ?? '',
                    'email'               => $selectedDraft['applicant_email'] ?? '',
                    'address'             => $selectedDraft['applicant_address'] ?? '',
                    'birth_place_date'    => $selectedDraft['birth_place_date'] ?? '',
                    'occupation'          => $selectedDraft['occupation'] ?? '',
                    'defendant_name'      => $selectedDraft['defendant_name'] ?? '',
                    'category_id'         => $selectedDraft['case_classification'] ?? '',
                    'legal_field_id'      => $selectedDraft['legal_field_id'] ?? '',
                    'service_id'          => $selectedDraft['service_id'] ?? '',
                    'schedule_id'         => $selectedDraft['schedule_id'] ?? '',
                    'consultation_method' => $selectedDraft['consultation_method'] ?? 'ONLINE',
                    'consultation_title'  => $selectedDraft['consultation_title'] ?? $selectedDraft['topic'] ?? '',
                    'case_summary'        => $selectedDraft['case_summary'] ?? $selectedDraft['customer_note'] ?? '',
                    'documents'           => $selectedDraft['booking_documents'] ?? [],
                ];
            }
        }

        // Prefill applicant identity from logged-in customer profile if empty
        $draft = array_merge([
            'applicant_name' => $customer['full_name'] ?? '',
            'phone'          => $customer['phone_number'] ?? $customer['phone'] ?? '',
            'email'          => $customer['email'] ?? '',
            'address'        => $customer['address'] ?? '',
        ], array_filter($draft, static fn ($v) => $v !== null && $v !== ''));

        $company = $this->fetchCompanyProfile($this->api);
        $whatsapp = $company['whatsapp'];

        return view('customer.buatkonsultasi.index', compact(
            'customer',
            'problemCategories',
            'legalFields',
            'services',
            'schedules',
            'draft',
            'draftId',
            'draftBookings',
            'whatsapp'
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $draftId = trim((string) $request->input('draft_id', ''));
        if ($draftId !== '') {
            return $this->updateDraft($request, $draftId);
        }

        $isDraft = filter_var($request->input('is_draft', false), FILTER_VALIDATE_BOOLEAN);

        $validated = $this->validateWizardRequest($request, $isDraft);
        [$payload, $files] = $this->buildBookingPayload($request, $validated, $isDraft);

        try {
            $response = $this->api->upload('POST', '/bookings', $payload, $files);
            $created = $response['data'] ?? [];

            if ($isDraft) {
                $newDraftId = $created['id'] ?? null;
                return redirect()
                    ->route('customer.buatkonsultasi.index', $newDraftId ? ['draft_id' => $newDraftId] : [])
                    ->with('success', 'Draft pengajuan perkara berhasil disimpan ke server.');
            }

            return redirect()
                ->route('customer.perkaralama.index')
                ->with('success', $response['message'] ?? 'Pengajuan perkara baru berhasil dikirim dan menunggu peninjauan admin.');
        } catch (LbhApiException $e) {
            return back()
                ->withInput()
                ->withErrors($this->mapApiErrors($e))
                ->with('error', $e->friendlyMessage());
        }
    }

    public function updateDraft(Request $request, string $bookingId): RedirectResponse
    {
        $isDraft = filter_var($request->input('is_draft', false), FILTER_VALIDATE_BOOLEAN);

        $validated = $this->validateWizardRequest($request, $isDraft);
        [$payload, $files] = $this->buildBookingPayload($request, $validated, $isDraft);

        try {
            $response = $this->api->upload('PATCH', "/bookings/{$bookingId}", $payload, $files);

            if ($isDraft) {
                return redirect()
                    ->route('customer.buatkonsultasi.index', ['draft_id' => $bookingId])
                    ->with('success', 'Draft pengajuan perkara berhasil diperbarui.');
            }

            return redirect()
                ->route('customer.perkaralama.index')
                ->with('success', $response['message'] ?? 'Pengajuan perkara berhasil dikirim dan menunggu verifikasi admin.');
        } catch (LbhApiException $e) {
            return back()
                ->withInput()
                ->withErrors($this->mapApiErrors($e))
                ->with('error', $e->friendlyMessage());
        }
    }

    protected function validateWizardRequest(Request $request, bool $isDraft): array
    {
        if ($isDraft) {
            return $request->validate([
                'applicant_name'      => ['nullable', 'string', 'max:150'],
                'nik'                 => ['nullable', 'digits:16'],
                'phone'               => ['nullable', 'string', 'max:30'],
                'email'               => ['nullable', 'email', 'max:255'],
                'address'             => ['nullable', 'string', 'max:1000'],
                'birth_place_date'    => ['nullable', 'string', 'max:100'],
                'occupation'          => ['nullable', 'string', 'max:100'],
                'defendant_name'      => ['nullable', 'string', 'max:150'],
                'category_id'         => ['nullable', 'string'],
                'legal_field_id'      => ['nullable', 'uuid'],
                'service_id'          => ['nullable', 'uuid'],
                'schedule_id'         => ['nullable', 'uuid'],
                'consultation_method' => ['nullable', 'in:ONLINE,OFFLINE'],
                'consultation_title'  => ['nullable', 'string', 'max:255'],
                'case_summary'        => ['nullable', 'string', 'max:500'],
                'stage'               => ['nullable', 'integer', 'min:1', 'max:4'],
                'documents'           => ['nullable', 'array', 'max:10'],
                'documents.*'         => ['nullable', 'file', 'mimes:pdf,doc,docx,png,jpg,jpeg', 'max:18432'],
            ], [
                'nik.digits'        => 'NIK harus tepat 16 digit angka.',
                'email.email'       => 'Format email tidak valid.',
                'documents.*.mimes' => 'Format dokumen harus PDF, DOC, DOCX, PNG, JPG, atau JPEG.',
                'documents.*.max'   => 'Ukuran dokumen maksimal 18 MB.',
            ]);
        }

        return $request->validate([
            'applicant_name'      => ['required', 'string', 'min:2', 'max:150'],
            'nik'                 => ['nullable', 'digits:16'],
            'phone'               => ['required', 'string', 'max:30'],
            'email'               => ['required', 'email', 'max:255'],
            'address'             => ['required', 'string', 'max:1000'],
            'birth_place_date'    => ['nullable', 'string', 'max:100'],
            'occupation'          => ['nullable', 'string', 'max:100'],
            'defendant_name'      => ['nullable', 'string', 'max:150'],
            'category_id'         => ['required', 'string'],
            'legal_field_id'      => ['nullable', 'uuid'],
            'service_id'          => ['required', 'uuid'],
            'schedule_id'         => ['required', 'uuid'],
            'consultation_method' => ['nullable', 'in:ONLINE,OFFLINE'],
            'consultation_title'  => ['required', 'string', 'min:10', 'max:255'],
            'case_summary'        => ['required', 'string', 'max:500'],
            'stage'               => ['nullable', 'integer', 'min:1', 'max:4'],
            'documents'           => ['nullable', 'array', 'max:10'],
            'documents.*'         => ['nullable', 'file', 'mimes:pdf,doc,docx,png,jpg,jpeg', 'max:18432'],
        ], [
            'applicant_name.required'     => 'Nama lengkap wajib diisi.',
            'nik.digits'                  => 'NIK harus tepat 16 digit angka.',
            'phone.required'              => 'Nomor telepon / WhatsApp wajib diisi.',
            'email.required'              => 'Email wajib diisi.',
            'email.email'                 => 'Format email tidak valid.',
            'address.required'            => 'Alamat lengkap wajib diisi.',
            'category_id.required'        => 'Kategori perkara wajib dipilih.',
            'service_id.required'         => 'Layanan hukum wajib dipilih.',
            'schedule_id.required'        => 'Jadwal konsultasi tersedia wajib dipilih.',
            'consultation_title.required' => 'Judul perkara wajib diisi.',
            'consultation_title.min'      => 'Judul perkara minimal 10 karakter.',
            'case_summary.required'       => 'Ringkasan perkara wajib diisi.',
            'documents.*.mimes'           => 'Format dokumen harus PDF, DOC, DOCX, PNG, JPG, atau JPEG.',
            'documents.*.max'             => 'Ukuran dokumen maksimal 18 MB.',
        ]);
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    protected function buildBookingPayload(Request $request, array $validated, bool $isDraft): array
    {
        $topic = trim((string) ($validated['consultation_title'] ?? ''));
        $summary = trim((string) ($validated['case_summary'] ?? ''));

        $payload = array_filter([
            'is_draft'            => $isDraft,
            'schedule_id'         => $validated['schedule_id'] ?? null,
            'service_id'          => $validated['service_id'] ?? null,
            'legal_field_id'      => $validated['legal_field_id'] ?? null,
            'customer_name'       => $validated['applicant_name'] ?? null,
            'customer_nik'        => $validated['nik'] ?? null,
            'topic'               => $topic !== '' ? $topic : ($isDraft ? 'Draft Permohonan Konsultasi' : ''),
            'case_classification' => $validated['category_id'] ?? null,
            'consultation_method' => $validated['consultation_method'] ?? 'ONLINE',
            'customer_note'       => $summary !== '' ? $summary : null,
            'birth_place_date'    => $validated['birth_place_date'] ?? null,
            'occupation'          => $validated['occupation'] ?? null,
            'defendant_name'      => $validated['defendant_name'] ?? null,
            'applicant_address'   => $validated['address'] ?? null,
            'applicant_phone'     => $validated['phone'] ?? null,
            'applicant_email'     => $validated['email'] ?? null,
            'consultation_title'  => $topic !== '' ? $topic : null,
            'case_summary'        => $summary !== '' ? $summary : null,
            'stage'               => $validated['stage'] ?? ($isDraft ? 1 : 4),
        ], static fn ($v) => $v !== null && $v !== '');

        $uploadedFiles = $request->file('documents', []);
        $files = [];
        if (is_array($uploadedFiles) && !empty($uploadedFiles)) {
            $files['documents'] = $uploadedFiles;
        }

        return [$payload, $files];
    }

    protected function mapApiErrors(LbhApiException $e): array
    {
        return $e->toValidationErrors([
            'customer_name'       => 'applicant_name',
            'customer_nik'        => 'nik',
            'applicant_phone'     => 'phone',
            'applicant_email'     => 'email',
            'applicant_address'   => 'address',
            'case_classification' => 'category_id',
            'topic'               => 'consultation_title',
        ]);
    }
}
