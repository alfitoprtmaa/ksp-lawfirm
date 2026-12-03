<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Controller;
use App\Services\LbhApiService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;

class DataAdvokatController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    /**
     * Map Prisma CaseCategory enum -> Indonesian display label.
     */
    private const SPECIALIZATION_LABELS = [
        'PIDANA' => 'Hukum Pidana',
        'PERDATA' => 'Hukum Perdata',
        'KORPORASI' => 'Hukum Korporasi & Bisnis',
        'KELUARGA' => 'Hukum Keluarga & Waris',
        'KETENAGAKERJAAN' => 'Hukum Ketenagakerjaan',
        'PERTANAHAN' => 'Hukum Pertanahan & Properti',
        'TUN' => 'Hukum Tata Usaha Negara',
        'LAINNYA' => 'Hukum Lainnya',
    ];

    /**
     * Halaman Data Advokat (GET /admin/advokat)
     */
    public function index(): View
    {
        $admin = $this->resolveAdminProfile();
        $apiError = null;

        $lawyers = [];
        $summary = ['total' => 0, 'active' => 0, 'inactive' => 0];
        $rolesById = [];
        $articles = [];

        // 1. Ambil daftar custom roles untuk pemetaan nama role
        try {
            $rolesResp = $this->api->get('/roles', ['limit' => 100]);
            foreach (($rolesResp['data'] ?? []) as $role) {
                if (!empty($role['id'])) {
                    $rolesById[(string) $role['id']] = (string) ($role['role_name'] ?? 'Lawyer');
                }
            }
        } catch (LbhApiException) {
            // Non-blocking
        }

        // 2. Ambil daftar artikel untuk multi-article picker di modal Tambah/Edit
        try {
            $articlesResp = $this->api->get('/articles/admin/all', ['limit' => 50]);
            foreach (($articlesResp['data'] ?? []) as $art) {
                $articles[] = [
                    'article_id' => (string) ($art['id'] ?? ''),
                    'title' => (string) ($art['title'] ?? 'Tanpa Judul'),
                ];
            }
        } catch (LbhApiException) {
            // Non-blocking
        }

        // 3. Ambil daftar advokat & lengkapi detail internal (NIA, phone, email, article_ids) via /lawyers/admin/:id
        try {
            $lawyersResp = $this->api->get('/lawyers');
            $rawLawyers = is_array($lawyersResp['data'] ?? null) ? $lawyersResp['data'] : [];
            $metaSummary = $lawyersResp['meta']['summary'] ?? null;

            if (is_array($metaSummary)) {
                $summary = [
                    'total' => (int) ($metaSummary['total'] ?? count($rawLawyers)),
                    'active' => (int) ($metaSummary['active'] ?? count($rawLawyers)),
                    'inactive' => (int) ($metaSummary['inactive'] ?? 0),
                ];
            }

            foreach ($rawLawyers as $item) {
                $id = (string) ($item['id'] ?? '');
                if ($id === '') {
                    continue;
                }

                // Ambil data internal admin jika memungkinkan (NIA, email, phone, article_ids, custom_role_id)
                $detail = $item;
                if (count($rawLawyers) <= 30) {
                    try {
                        $detailResp = $this->api->get("/lawyers/admin/{$id}");
                        if (is_array($detailResp['data'] ?? null)) {
                            $detail = array_merge($item, $detailResp['data']);
                        }
                    } catch (LbhApiException) {
                        // Fallback ke data publik jika gagal
                    }
                }

                $lawyers[] = $this->normalizeLawyer($detail, $rolesById);
            }
        } catch (LbhApiException $e) {
            $apiError = $e->friendlyMessage();
        }

        $totalCount = max($summary['total'], count($lawyers));
        $activeCount = $summary['active'] > 0
            ? $summary['active']
            : count(array_filter($lawyers, fn ($l) => $l['account_status'] === 'Aktif'));
        $inactiveCount = max(0, $summary['inactive']);

        $stats = [
            'total' => $totalCount,
            'active' => $activeCount,
            'inactive' => $inactiveCount,
            'disabled' => $inactiveCount,
        ];

        $specializations = array_values(self::SPECIALIZATION_LABELS);

        return view('admin.advokat.index', compact(
            'admin',
            'lawyers',
            'stats',
            'specializations',
            'articles',
            'apiError'
        ));
    }

    /**
     * Simpan Advokat Baru (POST /admin/advokat) -> POST /lawyers
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'full_name' => 'required|string|min:3|max:150',
            'specialization' => 'required|string|max:120',
            'phone' => 'required|string|min:8|max:30',
            'email' => 'required|email|max:150',
            'password' => 'required|string|min:8|max:100',
            'nia' => 'required|string|min:3|max:50',
            'role_name' => 'nullable|string|max:50',
            'account_status' => 'required|in:Aktif,Tidak Aktif,Nonaktif',
            'region' => 'nullable|string|max:120',
            'article_ids' => 'nullable|array',
            'article_ids.*' => 'string',
            'photo' => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
        ], [
            'full_name.required' => 'Nama lengkap advokat wajib diisi.',
            'full_name.min' => 'Nama lengkap minimal 3 karakter.',
            'specialization.required' => 'Spesialisasi hukum wajib dipilih.',
            'phone.required' => 'Nomor telepon wajib diisi.',
            'phone.min' => 'Nomor telepon minimal 8 karakter.',
            'email.required' => 'Email advokat wajib diisi.',
            'password.required' => 'Kata sandi awal advokat wajib diisi.',
            'password.min' => 'Kata sandi minimal 8 karakter.',
            'nia.required' => 'Nomor Induk Advokat (NIA) wajib diisi.',
            'photo.max' => 'Ukuran foto maksimal 2 MB.',
        ]);

        $specEnum = $this->mapSpecializationToEnum($validated['specialization']);
        $customRoleId = $this->resolveCustomRoleId($validated['role_name'] ?? null);

        $fields = [
            'email' => trim($validated['email']),
            'password' => $validated['password'],
            'full_name' => trim($validated['full_name']),
            'role_type' => 'ADVOCATE',
            'specializations' => [$specEnum],
            'phone_number' => trim($validated['phone']),
            'nia' => trim($validated['nia']),
            'region' => trim((string) ($validated['region'] ?? 'Jakarta')),
            'track_record' => 'Advokat spesialis ' . $this->labelFromEnum($specEnum) . ' yang berpengalaman dalam litigasi dan konsultasi hukum.',
        ];

        $articleIds = array_values(array_filter(array_map('strval', $validated['article_ids'] ?? [])));
        if (!empty($articleIds)) {
            $fields['article_ids'] = $articleIds;
        }
        if ($customRoleId !== null) {
            $fields['custom_role_id'] = $customRoleId;
        }

        $files = [];
        if ($request->hasFile('photo') && $request->file('photo')->isValid()) {
            $files['photo'] = $request->file('photo');
        }

        try {
            $createdResp = $this->api->upload('POST', '/lawyers', $fields, $files);
            $createdData = $createdResp['data'] ?? [];
            $profileId = $createdData['lawyer_profile']['id'] ?? ($createdData['id'] ?? null);

            // Jika admin memilih status awal selain Aktif, sinkronkan via PATCH /lawyers/:id/status
            if ($profileId && $validated['account_status'] !== 'Aktif') {
                try {
                    $this->api->patch("/lawyers/{$profileId}/status", [
                        'is_active' => false,
                    ]);
                } catch (LbhApiException) {
                    // Akun sudah terbuat, abaikan error sekunder
                }
            }

            return redirect()->route('admin.advokat.index')
                ->with('success', 'Advokat ' . $validated['full_name'] . ' berhasil ditambahkan.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Perbarui Profil Advokat (PUT /admin/advokat/{id}) -> PUT /lawyers/:id
     */
    public function update(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'full_name' => 'required|string|min:3|max:150',
            'nia' => 'required|string|min:3|max:50',
            'specialization' => 'required|string|max:120',
            'role_name' => 'nullable|string|max:50',
            'self_description' => 'nullable|string|max:2000',
            'linkedin_url' => 'nullable|url|max:255',
            'phone' => 'nullable|string|min:8|max:30',
            'account_status' => 'nullable|in:Aktif,Tidak Aktif,Nonaktif',
            'article_ids' => 'nullable|array',
            'article_ids.*' => 'string',
            'photo' => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
        ]);

        $specEnum = $this->mapSpecializationToEnum($validated['specialization']);
        $customRoleId = $this->resolveCustomRoleId($validated['role_name'] ?? null);

        $fields = [
            'full_name' => trim($validated['full_name']),
            'nia' => trim($validated['nia']),
            'specializations' => [$specEnum],
            'track_record' => trim((string) ($validated['self_description'] ?? '')),
            'linkedin_url' => !empty($validated['linkedin_url']) ? trim($validated['linkedin_url']) : null,
        ];

        if (!empty($validated['phone'])) {
            $fields['phone_number'] = trim($validated['phone']);
        }

        $articleIds = array_values(array_filter(array_map('strval', $validated['article_ids'] ?? [])));
        if (!empty($articleIds)) {
            $fields['article_ids'] = $articleIds;
        }
        if ($customRoleId !== null) {
            $fields['custom_role_id'] = $customRoleId;
        }

        $files = [];
        if ($request->hasFile('photo') && $request->file('photo')->isValid()) {
            $files['photo'] = $request->file('photo');
        }

        try {
            $this->api->upload('PUT', "/lawyers/{$id}", $fields, $files);

            // Jika status dikirimkan dari form edit, perbarui via endpoint status khusus (JSON boolean aman)
            if (!empty($validated['account_status'])) {
                $isActive = $validated['account_status'] === 'Aktif';
                $this->api->patch("/lawyers/{$id}/status", [
                    'is_active' => $isActive,
                ]);
            }

            return redirect()->route('admin.advokat.index')
                ->with('success', 'Profil advokat ' . $validated['full_name'] . ' berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Toggle Status / Custom Role Advokat (PATCH /admin/advokat/{id}/status) -> PATCH /lawyers/:id/status
     */
    public function updateStatus(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'is_active' => 'nullable|boolean',
            'account_status' => 'nullable|in:Aktif,Tidak Aktif,Nonaktif',
            'custom_role_id' => 'nullable|uuid',
        ]);

        $payload = [];
        if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
            $payload['is_active'] = (bool) $validated['is_active'];
        } elseif (!empty($validated['account_status'])) {
            $payload['is_active'] = $validated['account_status'] === 'Aktif';
        }

        if (!empty($validated['custom_role_id'])) {
            $payload['custom_role_id'] = $validated['custom_role_id'];
        }

        try {
            $this->api->patch("/lawyers/{$id}/status", $payload);
            return redirect()->route('admin.advokat.index')
                ->with('success', 'Status akun advokat berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Nonaktifkan Advokat (DELETE /admin/advokat/{id}) -> PATCH /lawyers/:id/status { is_active: false }
     */
    public function destroy(string $id): RedirectResponse
    {
        try {
            $this->api->patch("/lawyers/{$id}/status", [
                'is_active' => false,
            ]);

            return redirect()->route('admin.advokat.index')
                ->with('success', 'Akun advokat berhasil dinonaktifkan.');
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
        }
    }

    private function normalizeLawyer(array $item, array $rolesById): array
    {
        $fullName = (string) ($item['full_name'] ?? 'Advokat');
        $specs = is_array($item['specializations'] ?? null) ? $item['specializations'] : [];
        $primaryEnum = strtoupper((string) ($specs[0] ?? 'PERDATA'));
        $primaryLabel = $this->labelFromEnum($primaryEnum);

        $linkedinUrl = (string) ($item['linkedin_url'] ?? '');
        $linkedinDisplay = $linkedinUrl !== ''
            ? preg_replace('#^https?://(www\.)?#i', '', $linkedinUrl)
            : '';

        $user = is_array($item['user'] ?? null) ? $item['user'] : [];
        $isActive = (bool) ($item['is_active'] ?? ($user['is_active'] ?? true));
        $customRoleId = $user['custom_role_id'] ?? null;
        $roleName = ($customRoleId && isset($rolesById[$customRoleId]))
            ? $rolesById[$customRoleId]
            : 'Lawyer';

        $photoUrl = $this->api->assetUrl(
            $item['photo_url'] ?? null,
            'https://ui-avatars.com/api/?name=' . urlencode($fullName) . '&background=6B2130&color=fff'
        );

        $articleIds = is_array($item['article_ids'] ?? null)
            ? array_values(array_map('strval', $item['article_ids']))
            : [];

        return [
            'lawyer_id' => (string) ($item['id'] ?? ''),
            'full_name' => $fullName,
            'specialization' => $primaryLabel,
            'specialization_enum' => $primaryEnum,
            'self_description' => (string) ($item['track_record'] ?? '-'),
            'linkedin_url' => $linkedinUrl,
            'linkedin_display' => (string) $linkedinDisplay,
            'phone' => (string) ($item['phone_number'] ?? ''),
            'email' => (string) ($user['email'] ?? ''),
            'nia' => (string) ($item['nia'] ?? ''),
            'region' => (string) ($item['region'] ?? ''),
            'role_name' => $roleName,
            'account_status' => $isActive ? 'Aktif' : 'Nonaktif',
            'is_active' => $isActive,
            'photo_url' => $photoUrl,
            'photo_path' => $photoUrl,
            'article_ids' => $articleIds,
        ];
    }

    private function labelFromEnum(string $enum): string
    {
        return self::SPECIALIZATION_LABELS[strtoupper($enum)] ?? 'Hukum Perdata';
    }

    private function mapSpecializationToEnum(string $input): string
    {
        $upper = strtoupper(trim($input));
        if (isset(self::SPECIALIZATION_LABELS[$upper])) {
            return $upper;
        }

        $lower = strtolower(trim($input));
        return match (true) {
            str_contains($lower, 'pidana') => 'PIDANA',
            str_contains($lower, 'perdata') => 'PERDATA',
            str_contains($lower, 'korporasi'), str_contains($lower, 'perusahaan'), str_contains($lower, 'bisnis') => 'KORPORASI',
            str_contains($lower, 'keluarga'), str_contains($lower, 'waris') => 'KELUARGA',
            str_contains($lower, 'ketenagakerjaan'), str_contains($lower, 'buruh') => 'KETENAGAKERJAAN',
            str_contains($lower, 'pertanahan'), str_contains($lower, 'properti') => 'PERTANAHAN',
            str_contains($lower, 'tata usaha'), str_contains($lower, 'tun') => 'TUN',
            default => 'LAINNYA',
        };
    }

    private function resolveCustomRoleId(?string $roleName): ?string
    {
        if (empty($roleName)) {
            return null;
        }

        try {
            $resp = $this->api->get('/roles', ['limit' => 100]);
            foreach (($resp['data'] ?? []) as $role) {
                if (strcasecmp((string) ($role['role_name'] ?? ''), trim($roleName)) === 0 && !empty($role['id'])) {
                    return (string) $role['id'];
                }
            }
        } catch (LbhApiException) {
            // Abaikan
        }

        return null;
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
