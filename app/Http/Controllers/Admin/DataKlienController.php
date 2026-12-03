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

class DataKlienController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    /**
     * Halaman 1: Kelola Klien (GET /admin/klien) -> GET /customers
     */
    public function index(): View
    {
        $admin = $this->resolveAdminProfile();
        $apiError = null;
        $clients = [];
        $summary = ['total' => 0, 'active' => 0, 'inactive' => 0];

        try {
            $response = $this->api->get('/customers', ['limit' => 100]);
            $rawClients = is_array($response['data'] ?? null) ? $response['data'] : [];
            $metaSummary = $response['meta']['summary'] ?? null;

            if (is_array($metaSummary)) {
                $summary = [
                    'total' => (int) ($metaSummary['total'] ?? count($rawClients)),
                    'active' => (int) ($metaSummary['active'] ?? 0),
                    'inactive' => (int) ($metaSummary['inactive'] ?? 0),
                ];
            }

            foreach ($rawClients as $item) {
                $user = is_array($item['user'] ?? null) ? $item['user'] : [];
                $isActive = (bool) ($user['is_active'] ?? true);

                $createdRaw = $item['updated_at'] ?? ($user['created_at'] ?? ($item['created_at'] ?? null));
                $lastLoginLabel = '-';
                if (!empty($createdRaw)) {
                    try {
                        $lastLoginLabel = Carbon::parse($createdRaw)
                            ->timezone('Asia/Jakarta')
                            ->locale('id')
                            ->translatedFormat('d M Y, H:i') . ' WIB';
                    } catch (\Throwable) {
                        $lastLoginLabel = (string) $createdRaw;
                    }
                }

                $clients[] = [
                    'customer_id' => (string) ($item['id'] ?? ''),
                    'full_name' => (string) ($item['full_name'] ?? 'Klien'),
                    'email' => (string) ($user['email'] ?? '-'),
                    'whatsapp' => (string) ($item['phone_number'] ?? '-'),
                    'role_name' => 'Klien',
                    'account_status' => $isActive ? 'Aktif' : 'Nonaktif',
                    'is_active' => $isActive,
                    'last_login' => $lastLoginLabel,
                    'total_cases' => (int) ($item['_count']['cases'] ?? 0),
                    'total_bookings' => (int) ($item['_count']['bookings'] ?? 0),
                ];
            }
        } catch (LbhApiException $e) {
            $apiError = $e->friendlyMessage();
        }

        $stats = [
            'total' => max($summary['total'], count($clients)),
            'active' => $summary['active'] > 0
                ? $summary['active']
                : count(array_filter($clients, fn ($c) => $c['account_status'] === 'Aktif')),
            'inactive' => $summary['inactive'] > 0
                ? $summary['inactive']
                : count(array_filter($clients, fn ($c) => $c['account_status'] === 'Nonaktif')),
        ];

        return view('admin.klien.index', compact('admin', 'clients', 'stats', 'apiError'));
    }

    /**
     * Halaman 2: Daftarkan Akun Pengguna (GET /admin/klien/create)
     */
    public function create(): View
    {
        $admin = $this->resolveAdminProfile();
        return view('admin.klien.create', compact('admin'));
    }

    /**
     * Simpan Akun Klien Baru (POST /admin/klien) -> POST /customers
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'role_name' => 'required|in:Klien,Lawyer,Admin',
            'full_name' => 'required|string|min:2|max:150',
            'whatsapp' => 'required|string|min:8|max:30',
            'email' => 'required|email|max:150',
            'password' => 'required|string|min:8|max:100',
            'address' => 'nullable|string|max:500',
        ], [
            'full_name.required' => 'Nama lengkap pengguna wajib diisi.',
            'full_name.min' => 'Nama lengkap minimal 2 karakter.',
            'whatsapp.required' => 'Nomor WhatsApp wajib diisi.',
            'email.required' => 'Email untuk masuk wajib diisi.',
            'password.required' => 'Kata sandi awal wajib diisi.',
            'password.min' => 'Kata sandi awal minimal 8 karakter.',
        ]);

        $payload = [
            'email' => trim($validated['email']),
            'password' => $validated['password'],
            'full_name' => trim($validated['full_name']),
            'phone_number' => trim($validated['whatsapp']),
            'is_active' => true,
        ];

        if (!empty($validated['address'])) {
            $payload['address'] = trim($validated['address']);
        }

        $customRoleId = $this->resolveCustomRoleId($validated['role_name']);
        if ($customRoleId !== null) {
            $payload['custom_role_id'] = $customRoleId;
        }

        try {
            $this->api->post('/customers', $payload);

            return redirect()->route('admin.klien.index')
                ->with('success', 'Akun ' . $validated['full_name'] . ' berhasil didaftarkan.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Perbarui Status Akun & Custom Role Klien (PATCH /admin/klien/{id}/role) -> PATCH /customers/:id/status
     */
    public function updateRole(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'role_name' => 'required|in:Klien,Lawyer,Admin',
            'account_status' => 'nullable|in:Aktif,Nonaktif',
        ]);

        $payload = [
            'is_active' => ($validated['account_status'] ?? 'Aktif') === 'Aktif',
        ];

        $customRoleId = $this->resolveCustomRoleId($validated['role_name']);
        if ($customRoleId !== null) {
            $payload['custom_role_id'] = $customRoleId;
        }

        try {
            $this->api->patch("/customers/{$id}/status", $payload);

            return redirect()->route('admin.klien.index')
                ->with('success', 'Status akun & role klien berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
        }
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
