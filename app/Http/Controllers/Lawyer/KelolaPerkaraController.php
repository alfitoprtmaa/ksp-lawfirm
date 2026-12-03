<?php

namespace App\Http\Controllers\Lawyer;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Concerns\FetchesPublicApiData;
use App\Http\Controllers\Controller;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class KelolaPerkaraController extends Controller
{
    use FetchesPublicApiData;

    public function __construct(protected LbhApiService $api)
    {
    }

    private function getLawyerProfile(): array
    {
        $sessionLawyer = session('lawyer_user', session('user', []));
        $lawyer = array_merge([
            'lawyer_id'  => null,
            'role_name'  => 'Advokat',
            'full_name'  => 'Advokat KSP',
            'photo_url'  => asset('images/lawyers/ketut.jpeg'),
            'photo_path' => 'images/lawyers/ketut.jpeg',
        ], is_array($sessionLawyer) ? $sessionLawyer : []);

        if (empty($lawyer['photo_url'])) {
            $lawyer['photo_url'] = asset('images/lawyers/ketut.jpeg');
        }

        return $lawyer;
    }

    public function index(): RedirectResponse
    {
        return redirect()->route('lawyer.kelolaperkara.dikerjakan');
    }

    public function dikerjakan(Request $request): View
    {
        $lawyer = $this->getLawyerProfile();
        $activeTab = 'dikerjakan';
        $search = (string) $request->query('search', '');
        $field = (string) $request->query('field', '');

        $rawCases = $this->api->getData('/cases/my-lawyer', ['limit' => 50], true, []);
        $mapped = $this->mapCasesList(is_array($rawCases) ? $rawCases : [], false);

        $cases = collect($mapped)
            ->when($search !== '', function ($col) use ($search) {
                return $col->filter(fn ($item) =>
                    stripos($item['case_code'], $search) !== false ||
                    stripos($item['consultation_title'], $search) !== false ||
                    stripos($item['applicant_name'], $search) !== false
                );
            })
            ->when($field !== '', function ($col) use ($field) {
                return $col->filter(fn ($item) => stripos($item['field_name'], $field) !== false);
            })
            ->values();

        return view('lawyer.kelolaperkara.index', compact('lawyer', 'cases', 'activeTab', 'search', 'field'));
    }

    public function selesai(Request $request): View
    {
        $lawyer = $this->getLawyerProfile();
        $activeTab = 'selesai';
        $search = (string) $request->query('search', '');
        $field = (string) $request->query('field', '');

        $rawCases = $this->api->getData('/cases/my-lawyer', ['limit' => 50], true, []);
        $mapped = $this->mapCasesList(is_array($rawCases) ? $rawCases : [], true);

        $cases = collect($mapped)
            ->when($search !== '', function ($col) use ($search) {
                return $col->filter(fn ($item) =>
                    stripos($item['case_code'], $search) !== false ||
                    stripos($item['consultation_title'], $search) !== false ||
                    stripos($item['applicant_name'], $search) !== false
                );
            })
            ->when($field !== '', function ($col) use ($field) {
                return $col->filter(fn ($item) => stripos($item['field_name'], $field) !== false);
            })
            ->values();

        return view('lawyer.kelolaperkara.index', compact('lawyer', 'cases', 'activeTab', 'search', 'field'));
    }

    public function show(string $id): View|RedirectResponse
    {
        $lawyer = $this->getLawyerProfile();

        try {
            $response = $this->api->get("/cases/{$id}");
            $raw = $response['data'] ?? null;
        } catch (LbhApiException $e) {
            return redirect()
                ->route('lawyer.kelolaperkara.dikerjakan')
                ->with('error', $e->friendlyMessage());
        }

        if (!is_array($raw)) {
            abort(404, 'Perkara tidak ditemukan.');
        }

        $statusUpper = strtoupper((string) ($raw['status'] ?? 'ACTIVE'));
        $isDone = in_array($statusUpper, ['CLOSED', 'ARCHIVED'], true);

        $executions = [];
        foreach (($raw['updates'] ?? []) as $upd) {
            if (!is_array($upd)) {
                continue;
            }
            $actionDate = !empty($upd['action_date'])
                ? Carbon::parse((string) $upd['action_date'])->timezone('Asia/Jakarta')
                : Carbon::now('Asia/Jakarta');

            $attUrl = !empty($upd['attachment_url'])
                ? $this->api->assetUrl((string) $upd['attachment_url'])
                : null;

            $executions[] = [
                'execution_id'     => (string) ($upd['id'] ?? ''),
                'title'            => (string) ($upd['action_title'] ?? 'Perkembangan Perkara'),
                'execution_date'   => $actionDate->locale('id')->translatedFormat('d M Y'),
                'execution_time'   => (string) ($upd['execution_time'] ?? $actionDate->format('H:i')),
                'lawyer_name'      => (string) ($upd['lawyer']['full_name'] ?? $lawyer['full_name']),
                'desc_box'         => (string) ($upd['description'] ?? ''),
                'attachment_file'  => $attUrl ? basename((string) $upd['attachment_url']) : null,
                'attachment_url'   => $attUrl,
                'execution_status' => (string) ($upd['execution_status'] ?? 'COMPLETED'),
            ];
        }

        $documents = [];
        foreach (($raw['documents'] ?? []) as $doc) {
            if (!is_array($doc)) {
                continue;
            }
            $docId = (string) ($doc['id'] ?? '');
            $documents[] = [
                'id'            => $docId,
                'title'         => (string) ($doc['title'] ?? $doc['document_name'] ?? 'Dokumen'),
                'document_type' => (string) ($doc['document_type'] ?? 'LAINNYA'),
                'download_url'  => $docId !== ''
                    ? route('lawyer.kelolaperkara.document.download', ['caseId' => $id, 'docId' => $docId])
                    : '#',
            ];
        }

        $fieldName = (string) (
            $raw['legal_field']['name']
            ?? $raw['service']['name']
            ?? $this->formatSpecializationLabel((string) ($raw['case_category'] ?? 'PERDATA'))
        );

        $case = [
            'booking_id'         => (string) ($raw['id'] ?? $id),
            'case_id'            => (string) ($raw['id'] ?? $id),
            'case_code'          => (string) ($raw['case_number'] ?? '-'),
            'kp_code'            => (string) ($raw['office_case_number'] ?? ($raw['booking']['booking_number'] ?? $raw['case_number'] ?? '-')),
            'consultation_title' => (string) ($raw['title'] ?? '-'),
            'description'        => (string) ($raw['description'] ?? ''),
            'applicant_name'     => (string) ($raw['customer']['full_name'] ?? '-'),
            'field_name'         => $fieldName,
            'raw_status'         => $statusUpper,
            'booking_status'     => $isDone ? 'Selesai' : 'Dalam Proses',
            'opened_date'        => !empty($raw['created_at'])
                ? Carbon::parse((string) $raw['created_at'])->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d M Y')
                : '-',
            'current_step'       => $isDone ? 4 : 3,
            'executions'         => $executions,
            'documents'          => $documents,
        ];

        $activeTab = $isDone ? 'selesai' : 'dikerjakan';

        return view('lawyer.kelolaperkara.detail', compact('lawyer', 'case', 'activeTab'));
    }

    public function storeExecution(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'title'            => ['required', 'string', 'min:3', 'max:200'],
            'execution_date'   => ['required', 'date'],
            'execution_time'   => ['required', 'string', 'max:20'],
            'execution_status' => ['nullable', 'in:PLANNED,IN_PROGRESS,COMPLETED,POSTPONED,CANCELLED'],
            'desc_box'         => ['required', 'string', 'min:10', 'max:500'],
            'attachment_file'  => ['nullable', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:10240'],
        ], [
            'title.required'          => 'Judul perkembangan wajib diisi.',
            'title.min'               => 'Judul perkembangan minimal 3 karakter.',
            'execution_date.required' => 'Tanggal pelaksanaan wajib diisi.',
            'execution_time.required' => 'Waktu pelaksanaan wajib diisi.',
            'desc_box.required'       => 'Uraian & catatan progres wajib diisi.',
            'desc_box.min'            => 'Uraian minimal 10 karakter.',
            'desc_box.max'            => 'Uraian maksimal 500 karakter.',
            'attachment_file.max'     => 'Ukuran file lampiran maksimal 10 MB.',
        ]);

        $timePart = preg_match('/^\d{2}:\d{2}/', $validated['execution_time'])
            ? substr($validated['execution_time'], 0, 5)
            : '09:00';

        $actionDateIso = Carbon::parse($validated['execution_date'] . ' ' . $timePart . ':00', 'Asia/Jakarta')
            ->utc()
            ->format('Y-m-d\TH:i:s.000\Z');

        $payload = [
            'action_title'     => $validated['title'],
            'description'      => $validated['desc_box'],
            'action_date'      => $actionDateIso,
            'execution_time'   => $timePart,
            'execution_status' => $validated['execution_status'] ?? 'COMPLETED',
        ];

        $files = [];
        if ($request->hasFile('attachment_file')) {
            $files['attachment_file'] = $request->file('attachment_file');
        }

        try {
            $response = $this->api->upload('POST', "/cases/{$id}/updates", $payload, $files);
            return redirect()
                ->route('lawyer.kelolaperkara.show', $id)
                ->with('success', $response['message'] ?? 'Perkembangan perkara berhasil ditambahkan.');
        } catch (LbhApiException $e) {
            return back()
                ->withInput()
                ->withErrors($e->toValidationErrors([
                    'action_title' => 'title',
                    'description'  => 'desc_box',
                    'action_date'  => 'execution_date',
                ]))
                ->with('error', $e->friendlyMessage());
        }
    }

    public function complete(Request $request, string $id): RedirectResponse
    {
        $payload = array_filter([
            'resume_notes' => $request->input('resume_notes'),
        ], static fn ($v) => $v !== null && $v !== '');

        try {
            $response = $this->api->patch("/cases/{$id}/complete", $payload);
            return redirect()
                ->route('lawyer.kelolaperkara.selesai')
                ->with('success', $response['message'] ?? 'Perkara telah diselesaikan dan dipindahkan ke daftar Perkara Selesai.');
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
        }
    }

    public function archive(string $id): RedirectResponse
    {
        try {
            $response = $this->api->patch("/cases/{$id}/archive", []);
            return redirect()
                ->route('lawyer.kelolaperkara.selesai')
                ->with('success', $response['message'] ?? 'Perkara berhasil diarsipkan.');
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
        }
    }

    public function uploadResume(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'file'        => ['required', 'file', 'mimes:pdf,doc,docx', 'max:10240'],
            'title'       => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:500'],
        ], [
            'file.required' => 'Berkas resume perkara wajib diunggah.',
            'file.mimes'    => 'Format resume harus PDF, DOC, atau DOCX.',
            'file.max'      => 'Ukuran resume maksimal 10 MB.',
        ]);

        $payload = array_filter([
            'title'       => $validated['title'] ?? null,
            'description' => $validated['description'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '');

        try {
            $response = $this->api->upload(
                'POST',
                "/cases/{$id}/resume",
                $payload,
                ['file' => $request->file('file')]
            );

            return redirect()
                ->route('lawyer.kelolaperkara.show', $id)
                ->with('success', $response['message'] ?? 'Resume perkara berhasil diunggah.');
        } catch (LbhApiException $e) {
            return back()
                ->withErrors($e->toValidationErrors())
                ->with('error', $e->friendlyMessage());
        }
    }

    public function downloadDocument(string $caseId, string $docId): SymfonyResponse|RedirectResponse
    {
        try {
            return $this->api->proxyDownload("/cases/{$caseId}/documents/{$docId}/download");
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
        }
    }

    protected function mapCasesList(array $rawCases, bool $onlyCompleted): array
    {
        $result = [];
        foreach ($rawCases as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $statusUpper = strtoupper((string) ($raw['status'] ?? 'ACTIVE'));
            $isDone = in_array($statusUpper, ['CLOSED', 'ARCHIVED'], true);

            if ($onlyCompleted && !$isDone) {
                continue;
            }
            if (!$onlyCompleted && $isDone) {
                continue;
            }

            $fieldName = (string) (
                $raw['legal_field']['name']
                ?? $raw['service']['name']
                ?? $this->formatSpecializationLabel((string) ($raw['case_category'] ?? 'PERDATA'))
            );

            $result[] = [
                'booking_id'         => (string) ($raw['id'] ?? ''),
                'case_id'            => (string) ($raw['id'] ?? ''),
                'case_code'          => (string) ($raw['case_number'] ?? '-'),
                'kp_code'            => (string) ($raw['office_case_number'] ?? $raw['case_number'] ?? '-'),
                'consultation_title' => (string) ($raw['title'] ?? '-'),
                'applicant_name'     => (string) ($raw['customer']['full_name'] ?? '-'),
                'field_name'         => $fieldName,
                'booking_status'     => $isDone ? 'Selesai' : 'Dalam Proses',
                'raw_status'         => $statusUpper,
                'opened_date'        => !empty($raw['created_at'])
                    ? Carbon::parse((string) $raw['created_at'])->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d M Y')
                    : '-',
                'current_step'       => $isDone ? 4 : 3,
            ];
        }

        return $result;
    }
}
