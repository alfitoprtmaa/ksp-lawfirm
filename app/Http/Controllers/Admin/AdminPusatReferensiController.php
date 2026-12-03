<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Controller;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class AdminPusatReferensiController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    private const REFERENCE_TYPES = [
        'Peraturan Perundang-undangan',
        'Putusan Pengadilan',
        'Jurnal & Artikel',
        'Dokumen Sidang',
        'Template Perjanjian',
    ];

    /**
     * Halaman Kelola Pusat Referensi (GET /admin/pusat-referensi)
     */
    public function index(): View
    {
        $admin = $this->resolveAdminProfile();
        $apiError = null;
        $references = [];
        $caseMap = [];
        $casesById = [];
        $lawyers = [];

        // 1. Ambil daftar perkara dari Backend untuk relasi Case ID <-> Kategori & Advokat
        try {
            $casesResp = $this->api->get('/cases', ['limit' => 100]);
            foreach (($casesResp['data'] ?? []) as $caseItem) {
                $caseId = (string) ($caseItem['id'] ?? '');
                $caseCode = (string) ($caseItem['office_case_number'] ?? $caseItem['case_number'] ?? '');
                if ($caseId === '' || $caseCode === '') {
                    continue;
                }
                $category = $this->formatCategoryLabel((string) ($caseItem['case_category'] ?? 'Umum'));
                $lawyerName = (string) ($caseItem['lawyer']['full_name'] ?? '');

                $entry = [
                    'case_id' => $caseId,
                    'case_code' => $caseCode,
                    'category' => $category,
                    'default_lawyer' => $lawyerName,
                ];
                $caseMap[$caseCode] = $entry;
                $casesById[$caseId] = $entry;
            }
        } catch (LbhApiException) {
            // Non-blocking
        }

        // 2. Ambil daftar advokat untuk dropdown Lawyer Penanggung Jawab
        try {
            $lawyersResp = $this->api->get('/lawyers');
            foreach (($lawyersResp['data'] ?? []) as $lawyerItem) {
                $name = trim((string) ($lawyerItem['full_name'] ?? ''));
                if ($name !== '' && !in_array($name, $lawyers, true)) {
                    $lawyers[] = $name;
                }
            }
        } catch (LbhApiException) {
            // Non-blocking
        }

        // 3. Ambil daftar dokumen Pusat Referensi dari GET /legal-references
        try {
            $refResp = $this->api->get('/legal-references', ['limit' => 100]);
            $rawRefs = is_array($refResp['data'] ?? null) ? $refResp['data'] : [];

            foreach ($rawRefs as $item) {
                $refId = (string) ($item['id'] ?? '');
                $linkedCaseId = (string) ($item['case_id'] ?? '');
                $linkedCase = $linkedCaseId !== '' ? ($casesById[$linkedCaseId] ?? null) : null;

                $statusRaw = strtoupper((string) ($item['status'] ?? 'PUBLISHED'));
                $isPublic = in_array($statusRaw, ['PUBLISHED', 'PUBLIK'], true) && ($item['is_active'] ?? true);

                $dateSrc = $item['published_at'] ?? ($item['created_at'] ?? null);
                $publishedLabel = '-';
                $rawDate = Carbon::now('Asia/Jakarta')->format('Y-m-d');
                if (!empty($dateSrc)) {
                    try {
                        $parsed = Carbon::parse($dateSrc)->timezone('Asia/Jakarta');
                        $publishedLabel = $parsed->locale('id')->translatedFormat('d M Y');
                        $rawDate = $parsed->format('Y-m-d');
                    } catch (\Throwable) {
                        $publishedLabel = (string) $dateSrc;
                    }
                }

                $fileUrl = (string) ($item['file_url'] ?? '');
                $externalUrl = (string) ($item['external_url'] ?? '');
                $fileName = $fileUrl !== ''
                    ? basename($fileUrl)
                    : ($externalUrl !== '' ? $externalUrl : '-');

                $references[] = [
                    'reference_id' => $refId,
                    'case_id' => $linkedCaseId,
                    'case_code' => $linkedCase['case_code'] ?? '-',
                    'title' => (string) ($item['title'] ?? 'Dokumen Referensi'),
                    'subtitle' => (string) ($item['subtitle'] ?? $item['description'] ?? '-'),
                    'description' => (string) ($item['description'] ?? ''),
                    'category' => $this->formatCategoryLabel((string) ($item['category'] ?? ($linkedCase['category'] ?? 'Umum'))),
                    'reference_type' => (string) ($item['reference_type'] ?? 'Peraturan Perundang-undangan'),
                    'file_type' => strtolower((string) ($item['file_type'] ?? 'pdf')),
                    'published_at' => $publishedLabel,
                    'raw_date' => $rawDate,
                    'lawyer_name' => (string) ($item['lawyer_name'] ?? ($linkedCase['default_lawyer'] ?? 'Admin')),
                    'status' => $isPublic ? 'Publik' : 'Draf',
                    'access_level' => (string) ($item['access_level'] ?? 'PUBLIC'),
                    'pdf_document' => $fileName,
                    'external_url' => $externalUrl,
                    'download_url' => route('admin.referensi.download', $refId),
                ];
            }
        } catch (LbhApiException $e) {
            $apiError = $e->friendlyMessage();
        }

        // Hitung statistik real
        $regulationsCount = count(array_filter($references, fn ($r) => str_contains(strtolower($r['reference_type']), 'peraturan')));
        $verdictsCount = count(array_filter($references, fn ($r) => str_contains(strtolower($r['reference_type']), 'putusan')));
        $journalsCount = count(array_filter($references, fn ($r) => str_contains(strtolower($r['reference_type']), 'jurnal') || str_contains(strtolower($r['reference_type']), 'artikel')));

        $stats = [
            'total' => count($references),
            'regulations' => $regulationsCount,
            'verdicts' => $verdictsCount,
            'journals' => $journalsCount,
        ];

        $categories = ['Pidana', 'Perdata', 'Korporasi', 'Keluarga', 'Ketenagakerjaan', 'Pertanahan', 'TUN', 'Umum'];
        foreach ($references as $ref) {
            if (!empty($ref['category']) && !in_array($ref['category'], $categories, true)) {
                $categories[] = $ref['category'];
            }
        }

        if (empty($lawyers)) {
            $lawyers = ['Tim Advokat KSP'];
        }

        $referenceTypes = self::REFERENCE_TYPES;

        return view('admin.referensi.index', compact(
            'admin',
            'references',
            'stats',
            'caseMap',
            'categories',
            'referenceTypes',
            'lawyers',
            'apiError'
        ));
    }

    /**
     * Unggah / Simpan Dokumen Referensi Baru (POST /admin/pusat-referensi) -> POST /legal-references
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'document_file' => 'required|file|mimes:pdf,doc,docx|max:10240',
            'document_name' => 'nullable|string|max:255',
            'title' => 'nullable|string|min:3|max:255',
            'case_code' => 'nullable|string|max:100',
            'category' => 'nullable|string|max:100',
            'reference_type' => 'required|string|max:100',
            'lawyer_name' => 'required|string|max:150',
            'document_date' => 'nullable|date',
            'status' => 'required|in:Draf,Publik',
            'description' => 'nullable|string|max:2000',
        ], [
            'document_file.required' => 'Berkas dokumen referensi (PDF/DOC/DOCX) wajib diunggah.',
            'document_file.mimes' => 'Format dokumen harus PDF, DOC, atau DOCX.',
            'document_file.max' => 'Ukuran dokumen maksimal 10 MB.',
            'reference_type.required' => 'Jenis referensi wajib dipilih.',
            'lawyer_name.required' => 'Lawyer penanggung jawab wajib dipilih.',
        ]);

        $uploadedFile = $request->file('document_file');
        $originalName = $uploadedFile->getClientOriginalName();
        $ext = strtolower($uploadedFile->getClientOriginalExtension());
        $fileType = $ext === 'pdf' ? 'pdf' : 'doc';

        $rawTitle = trim((string) ($validated['title'] ?? ''));
        if ($rawTitle === '') {
            $fallbackName = trim((string) ($validated['document_name'] ?? pathinfo($originalName, PATHINFO_FILENAME)));
            $rawTitle = str_replace(['_', '-'], ' ', pathinfo($fallbackName, PATHINFO_FILENAME));
            $rawTitle = trim($rawTitle) !== '' ? trim($rawTitle) : 'Dokumen Referensi Hukum';
        }
        if (mb_strlen($rawTitle) < 3) {
            $rawTitle .= ' - Dokumen';
        }

        $description = trim((string) ($validated['description'] ?? ''));
        if (mb_strlen($description) < 5) {
            $description = 'Dokumen ' . $validated['reference_type'] . ' — ' . $rawTitle;
        }

        // Resolve case_id & category jika case_code dipilih
        [$caseId, $resolvedCategory] = $this->resolveCaseByCode($validated['case_code'] ?? null);
        $category = trim((string) ($validated['category'] ?? '')) ?: ($resolvedCategory ?? 'Umum');

        $isPublic = $validated['status'] === 'Publik';

        $fields = [
            'title' => $rawTitle,
            'subtitle' => $description,
            'description' => $description,
            'category' => $category,
            'reference_type' => trim($validated['reference_type']),
            'lawyer_name' => trim($validated['lawyer_name']),
            'file_type' => $fileType,
            'status' => $isPublic ? 'PUBLISHED' : 'DRAFT',
            'access_level' => $isPublic ? 'PUBLIC' : 'ADMIN_ONLY',
        ];

        if ($caseId !== null) {
            $fields['case_id'] = $caseId;
        }

        try {
            $this->api->upload('POST', '/legal-references', $fields, [
                'file' => $uploadedFile,
            ]);

            return redirect()->route('admin.referensi.index')
                ->with('success', 'Dokumen referensi "' . $rawTitle . '" berhasil ditambahkan.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Perbarui Dokumen Referensi (PUT /admin/pusat-referensi/{id}) -> PATCH /legal-references/:id
     */
    public function update(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'title' => 'required|string|min:3|max:255',
            'case_code' => 'nullable|string|max:100',
            'category' => 'nullable|string|max:100',
            'reference_type' => 'required|string|max:100',
            'lawyer_name' => 'required|string|max:150',
            'document_date' => 'nullable|date',
            'status' => 'required|in:Draf,Publik',
            'description' => 'nullable|string|max:2000',
            'document_file' => 'nullable|file|mimes:pdf,doc,docx|max:10240',
        ]);

        [$caseId, $resolvedCategory] = $this->resolveCaseByCode($validated['case_code'] ?? null);
        $category = trim((string) ($validated['category'] ?? '')) ?: ($resolvedCategory ?? 'Umum');

        $description = trim((string) ($validated['description'] ?? ''));
        if (mb_strlen($description) < 5) {
            $description = 'Dokumen ' . $validated['reference_type'] . ' — ' . trim($validated['title']);
        }

        $isPublic = $validated['status'] === 'Publik';

        $fields = [
            'title' => trim($validated['title']),
            'subtitle' => $description,
            'description' => $description,
            'category' => $category,
            'reference_type' => trim($validated['reference_type']),
            'lawyer_name' => trim($validated['lawyer_name']),
            'status' => $isPublic ? 'PUBLISHED' : 'DRAFT',
            'access_level' => $isPublic ? 'PUBLIC' : 'ADMIN_ONLY',
            'is_active' => $isPublic,
        ];

        if ($caseId !== null) {
            $fields['case_id'] = $caseId;
        }

        $files = [];
        if ($request->hasFile('document_file') && $request->file('document_file')->isValid()) {
            $files['file'] = $request->file('document_file');
            $ext = strtolower($request->file('document_file')->getClientOriginalExtension());
            $fields['file_type'] = $ext === 'pdf' ? 'pdf' : 'doc';
        }

        try {
            $this->api->upload('PATCH', "/legal-references/{$id}", $fields, $files);

            return redirect()->route('admin.referensi.index')
                ->with('success', 'Dokumen referensi "' . $validated['title'] . '" berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Hapus Dokumen Referensi (DELETE /admin/pusat-referensi/{id}) -> DELETE /legal-references/:id
     */
    public function destroy(string $id): RedirectResponse
    {
        try {
            $this->api->delete("/legal-references/{$id}");

            return redirect()->route('admin.referensi.index')
                ->with('success', 'Dokumen referensi berhasil dihapus.');
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Unduh Terproteksi Dokumen Referensi (GET /admin/pusat-referensi/{id}/download)
     */
    public function download(string $id): SymfonyResponse|RedirectResponse
    {
        try {
            return $this->api->proxyDownload("/legal-references/{$id}/download", 'referensi-hukum.pdf');
        } catch (LbhApiException $e) {
            return redirect()->route('admin.referensi.index')->with('error', $e->friendlyMessage());
        }
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveCaseByCode(?string $caseCode): array
    {
        $code = trim((string) ($caseCode ?? ''));
        if ($code === '' || $code === '-') {
            return [null, null];
        }

        try {
            $casesResp = $this->api->get('/cases', ['limit' => 100]);
            foreach (($casesResp['data'] ?? []) as $caseItem) {
                $itemCode = (string) ($caseItem['office_case_number'] ?? $caseItem['case_number'] ?? '');
                if ($itemCode === $code && !empty($caseItem['id'])) {
                    return [
                        (string) $caseItem['id'],
                        $this->formatCategoryLabel((string) ($caseItem['case_category'] ?? 'Umum')),
                    ];
                }
            }
        } catch (LbhApiException) {
            // Abaikan
        }

        return [null, null];
    }

    private function formatCategoryLabel(string $raw): string
    {
        return match (strtoupper(trim($raw))) {
            'PIDANA' => 'Pidana',
            'PERDATA' => 'Perdata',
            'KORPORASI' => 'Korporasi',
            'KELUARGA' => 'Keluarga',
            'KETENAGAKERJAAN' => 'Ketenagakerjaan',
            'PERTANAHAN' => 'Pertanahan',
            'TUN' => 'TUN',
            'LAINNYA' => 'Umum',
            default => trim($raw) !== '' ? trim($raw) : 'Umum',
        };
    }

    private function resolveAdminProfile(): array
    {
        $sessionUser = Session::get('admin_user') ?? Session::get('user') ?? [];
        $fullName = (string) ($sessionUser['full_name'] ?? 'Admin Utama');

        return [
            'full_name' => $fullName,
            'initial' => strtoupper(substr(trim($fullName), 0, 1)) ?: 'A',
        ];
    }
}
