<?php

namespace App\Http\Controllers\Lawyer;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Controller;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class PusatReferensiController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    public function index(Request $request): View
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

        $activeCategory = (string) $request->query('category', 'semua');
        $search = (string) $request->query('search', '');
        $statusFilter = (string) $request->query('status', '');

        $rawDocs = $this->api->getData('/legal-references', ['limit' => 100], true, []);
        if (!is_array($rawDocs)) {
            $rawDocs = [];
        }

        $allDocuments = collect($rawDocs)->filter('is_array')->map(function (array $doc) {
            $createdAt = !empty($doc['created_at'])
                ? Carbon::parse((string) $doc['created_at'])->timezone('Asia/Jakarta')
                : Carbon::now('Asia/Jakarta');

            $rawStatus = strtoupper((string) ($doc['status'] ?? 'PUBLISHED'));
            $statusLabel = match ($rawStatus) {
                'PUBLISHED' => 'Selesai',
                'DRAFT'     => 'Dalam Proses',
                'ARCHIVED'  => 'Diarsipkan',
                default     => $rawStatus,
            };

            $fileType = strtoupper((string) ($doc['file_type'] ?? 'PDF'));
            $id = (string) ($doc['id'] ?? '');

            return [
                'reference_id' => $id,
                'booking_id'   => $doc['booking_id'] ?? null,
                'case_id'      => $doc['case_id'] ?? null,
                'case_code'    => (string) ($doc['legal_case']['case_number'] ?? $doc['booking']['registration_number'] ?? $doc['booking']['booking_number'] ?? ($doc['category'] ?? '-')),
                'title'        => (string) ($doc['title'] ?? 'Dokumen Referensi'),
                'file_type'    => $fileType,
                'file_size'    => $this->formatBytes((int) ($doc['file_size'] ?? 0)),
                'category'     => (string) ($doc['category'] ?? 'Lainnya'),
                'upload_date'  => $createdAt->locale('id')->translatedFormat('d F Y'),
                'upload_time'  => $createdAt->format('H:i'),
                'uploaded_by'  => (string) ($doc['lawyer_name'] ?: ($doc['uploaded_by']['email'] ?? 'Tim KSP')),
                'status'       => $statusLabel,
                'download_url' => $id !== '' ? route('lawyer.pusatreferensi.download', $id) : '#',
            ];
        });

        $categoryTemplates = [
            ['slug' => 'Sengketa Tanah',     'name' => 'Sengketa Tanah',     'icon' => 'bx-home-alt', 'color' => 'blue'],
            ['slug' => 'Perjanjian Kontrak', 'name' => 'Perjanjian Kontrak', 'icon' => 'bx-file-blank', 'color' => 'purple'],
            ['slug' => 'Gugatan Perkara',    'name' => 'Gugatan Perkara',    'icon' => 'bx-gavel', 'color' => 'light-blue'],
            ['slug' => 'Undang-Undang',      'name' => 'Undang-Undang',      'icon' => 'bx-book-open', 'color' => 'green'],
            ['slug' => 'Lainnya',            'name' => 'Lainnya',            'icon' => 'bx-dots-horizontal-rounded', 'color' => 'gray'],
        ];

        $categories = [
            [
                'slug'  => 'semua',
                'name'  => 'Semua Perkara',
                'count' => $allDocuments->count(),
                'icon'  => 'bx-folder',
                'color' => 'default',
            ],
        ];

        foreach ($categoryTemplates as $tpl) {
            $count = $allDocuments->filter(fn ($d) => strcasecmp($d['category'], $tpl['slug']) === 0)->count();
            $categories[] = array_merge($tpl, ['count' => $count]);
        }

        $documents = $allDocuments
            ->when($activeCategory !== 'semua', fn ($col) => $col->filter(fn ($d) => strcasecmp($d['category'], $activeCategory) === 0))
            ->when($search !== '', fn ($col) => $col->filter(fn ($d) =>
                stripos($d['title'], $search) !== false ||
                stripos($d['case_code'], $search) !== false ||
                stripos($d['uploaded_by'], $search) !== false
            ))
            ->when($statusFilter !== '', fn ($col) => $col->where('status', $statusFilter))
            ->values();

        // Real lawyer cases for modal dropdown
        $rawCases = $this->api->getData('/cases/my-lawyer', ['limit' => 50], true, []);
        $availableCases = [];
        if (is_array($rawCases)) {
            foreach ($rawCases as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $availableCases[] = [
                    'booking_id' => (string) ($c['id'] ?? ''),
                    'case_code'  => (string) ($c['case_number'] ?? '-'),
                    'title'      => (string) ($c['title'] ?? '-'),
                ];
            }
        }

        return view('lawyer.pusatreferensi.index', compact(
            'lawyer',
            'categories',
            'documents',
            'activeCategory',
            'search',
            'statusFilter',
            'availableCases'
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'booking_id'   => ['nullable', 'uuid'],
            'category'     => ['required', 'string', 'min:2', 'max:100'],
            'title'        => ['required', 'string', 'min:3', 'max:255'],
            'description'  => ['nullable', 'string', 'max:1000'],
            'pdf_document' => ['required', 'file', 'mimes:pdf,doc,docx', 'max:10240'],
        ], [
            'category.required'     => 'Kategori dokumen wajib dipilih.',
            'title.required'        => 'Nama dokumen wajib diisi.',
            'title.min'             => 'Nama dokumen minimal 3 karakter.',
            'pdf_document.required' => 'File dokumen wajib diunggah.',
            'pdf_document.mimes'    => 'Format file harus PDF, DOC, atau DOCX.',
            'pdf_document.max'      => 'Ukuran file maksimal 10 MB.',
        ]);

        $file = $request->file('pdf_document');
        $ext = strtolower($file ? $file->getClientOriginalExtension() : 'pdf');
        $fileType = $ext === 'pdf' ? 'pdf' : 'doc';

        $desc = trim((string) ($validated['description'] ?? ''));
        if (strlen($desc) < 5) {
            $desc = 'Dokumen referensi hukum: ' . $validated['title'];
        }

        $payload = array_filter([
            'title'        => $validated['title'],
            'description'  => $desc,
            'category'     => $validated['category'],
            'file_type'    => $fileType,
            'access_level' => 'LAWYER_ONLY',
            'status'       => 'PUBLISHED',
            'case_id'      => $validated['booking_id'] ?? null,
            'lawyer_name'  => session('lawyer_user.full_name'),
        ], static fn ($v) => $v !== null && $v !== '');

        try {
            $response = $this->api->upload('POST', '/legal-references', $payload, ['file' => $file]);
            return redirect()
                ->route('lawyer.pusatreferensi.index')
                ->with('success', $response['message'] ?? 'Dokumen referensi berhasil diunggah.');
        } catch (LbhApiException $e) {
            return back()
                ->withInput()
                ->withErrors($e->toValidationErrors())
                ->with('error', $e->friendlyMessage());
        }
    }

    public function download(string $id): SymfonyResponse|RedirectResponse
    {
        try {
            return $this->api->proxyDownload("/legal-references/{$id}/download");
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
