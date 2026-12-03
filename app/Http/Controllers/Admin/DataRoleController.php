<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Controller;
use App\Services\LbhApiService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;

class DataRoleController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    /**
     * Daftar 6 modul hak akses standar pada UI Data Role.
     */
    private const DEFAULT_MODULES = [
        'Dashboard',
        'Kelola Jadwal',
        'Konsultasi',
        'Perkara',
        'Pengguna',
        'Konten',
    ];

    /**
     * Halaman Data Role (GET /admin/role) -> GET /roles
     */
    public function index(): View
    {
        $admin = $this->resolveAdminProfile();
        $apiError = null;
        $roles = [];

        try {
            $response = $this->api->get('/roles', ['limit' => 100]);
            $rawRoles = is_array($response['data'] ?? null) ? $response['data'] : [];

            foreach ($rawRoles as $item) {
                $statusRaw = strtoupper((string) ($item['status'] ?? 'ACTIVE'));
                $roles[] = [
                    'role_id' => (string) ($item['id'] ?? ''),
                    'role_code' => (string) ($item['role_code'] ?? ''),
                    'role_name' => (string) ($item['role_name'] ?? ''),
                    'status' => $statusRaw === 'ACTIVE' ? 'Aktif' : 'Nonaktif',
                    'description' => (string) ($item['description'] ?? ''),
                    'permissions' => is_array($item['permissions'] ?? null)
                        ? array_values(array_map('strval', $item['permissions']))
                        : [],
                ];
            }
        } catch (LbhApiException $e) {
            $apiError = $e->friendlyMessage();
        }

        $total = count($roles);
        $active = count(array_filter($roles, fn ($r) => $r['status'] === 'Aktif'));
        $inactive = $total - $active;

        $stats = [
            'total' => $total,
            'active' => $active,
            'inactive' => $inactive,
        ];

        $nextRoleCode = $this->generateNextRoleCode($roles);
        $modules = self::DEFAULT_MODULES;

        return view('admin.role.index', compact(
            'admin',
            'roles',
            'stats',
            'nextRoleCode',
            'modules',
            'apiError'
        ));
    }

    /**
     * Simpan Role Baru (POST /admin/role) -> POST /roles
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'role_name' => 'required|string|min:2|max:100',
            'status' => 'required|in:Aktif,Nonaktif',
            'description' => 'nullable|string|max:500',
            'permissions' => 'nullable|array',
            'permissions.*' => 'string',
        ], [
            'role_name.required' => 'Nama role wajib diisi.',
            'role_name.min' => 'Nama role minimal 2 karakter.',
        ]);

        $payload = [
            'role_name' => trim($validated['role_name']),
            'status' => $validated['status'] === 'Aktif' ? 'ACTIVE' : 'INACTIVE',
            'description' => trim((string) ($validated['description'] ?? '')),
            'permissions' => array_values($validated['permissions'] ?? []),
        ];

        try {
            $created = $this->api->post('/roles', $payload);
            $code = (string) ($created['data']['role_code'] ?? '');
            $suffix = $code !== '' ? " ({$code})" : '';

            return redirect()->route('admin.role.index')
                ->with('success', 'Role "' . $validated['role_name'] . '"' . $suffix . ' berhasil ditambahkan.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Perbarui Role & Hak Akses (PUT /admin/role/{roleCode}) -> PUT /roles/:id
     */
    public function update(Request $request, string $roleCode): RedirectResponse
    {
        $validated = $request->validate([
            'role_name' => 'required|string|min:2|max:100',
            'status' => 'required|in:Aktif,Nonaktif',
            'description' => 'nullable|string|max:500',
            'permissions' => 'nullable|array',
            'permissions.*' => 'string',
        ]);

        $payload = [
            'role_name' => trim($validated['role_name']),
            'status' => $validated['status'] === 'Aktif' ? 'ACTIVE' : 'INACTIVE',
            'description' => trim((string) ($validated['description'] ?? '')),
            'permissions' => array_values($validated['permissions'] ?? []),
        ];

        try {
            $this->api->put("/roles/{$roleCode}", $payload);

            return redirect()->route('admin.role.index')
                ->with('success', 'Role ' . $roleCode . ' (' . $validated['role_name'] . ') berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Hapus Role (DELETE /admin/role/{roleCode}) -> DELETE /roles/:id
     */
    public function destroy(string $roleCode): RedirectResponse
    {
        try {
            $this->api->delete("/roles/{$roleCode}");

            return redirect()->route('admin.role.index')
                ->with('success', 'Role ' . $roleCode . ' berhasil dihapus.');
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
        }
    }

    private function generateNextRoleCode(array $roles): string
    {
        $maxNumber = 0;
        foreach ($roles as $r) {
            if (preg_match('/RL-(\d+)/', (string) ($r['role_code'] ?? ''), $matches)) {
                $maxNumber = max($maxNumber, (int) $matches[1]);
            }
        }

        return 'RL-' . str_pad((string) ($maxNumber + 1), 3, '0', STR_PAD_LEFT);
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
