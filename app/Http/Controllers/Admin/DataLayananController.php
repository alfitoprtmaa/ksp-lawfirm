<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Controller;
use App\Services\LbhApiService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Illuminate\View\View;

class DataLayananController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    /**
     * Halaman Data Layanan (GET /admin/layanan) -> GET /legal-fields & GET /services
     */
    public function index(): View
    {
        $admin = $this->resolveAdminProfile();
        $apiError = null;
        $practicingAreas = [];
        $legalServices = [];

        try {
            $paResp = $this->api->get('/legal-fields', ['includeInactive' => 'true']);
            $rawPa = is_array($paResp['data'] ?? null) ? $paResp['data'] : [];

            foreach ($rawPa as $idx => $item) {
                $practicingAreas[] = [
                    'legal_field_id' => (string) ($item['id'] ?? ''),
                    'order' => (int) ($item['order_index'] ?? ($idx + 1)),
                    'field_name' => (string) ($item['name'] ?? ''),
                    'description' => (string) ($item['description'] ?? ''),
                    'status' => ($item['is_active'] ?? true) ? 'Aktif' : 'Nonaktif',
                ];
            }
        } catch (LbhApiException $e) {
            $apiError = $e->friendlyMessage();
        }

        try {
            $lsResp = $this->api->get('/services', ['includeInactive' => 'true']);
            $rawLs = is_array($lsResp['data'] ?? null) ? $lsResp['data'] : [];

            foreach ($rawLs as $idx => $item) {
                $legalServices[] = [
                    'category_id' => (string) ($item['id'] ?? ''),
                    'order' => (int) ($item['order_index'] ?? ($idx + 1)),
                    'category_name' => (string) ($item['name'] ?? ''),
                    'category' => (string) ($item['category'] ?? 'LITIGASI'),
                    'description' => (string) ($item['description'] ?? ''),
                    'status' => ($item['is_active'] ?? true) ? 'Aktif' : 'Nonaktif',
                ];
            }
        } catch (LbhApiException $e) {
            $apiError = $apiError ?? $e->friendlyMessage();
        }

        usort($practicingAreas, fn ($a, $b) => $a['order'] <=> $b['order']);
        usort($legalServices, fn ($a, $b) => $a['order'] <=> $b['order']);

        $paTotalCount = count($practicingAreas);
        $lsTotalCount = count($legalServices);

        return view('admin.layanan.index', compact(
            'admin',
            'practicingAreas',
            'legalServices',
            'paTotalCount',
            'lsTotalCount',
            'apiError'
        ));
    }

    /**
     * Tambah Practicing Area -> POST /legal-fields
     */
    public function storePracticingArea(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'field_name' => 'required|string|min:2|max:150',
            'order' => 'nullable|integer|min:0',
            'status' => 'required|in:Aktif,Nonaktif',
            'description' => 'nullable|string|max:2000',
        ], [
            'field_name.required' => 'Nama Practicing Area wajib diisi.',
            'field_name.min' => 'Nama Practicing Area minimal 2 karakter.',
        ]);

        $payload = [
            'name' => trim($validated['field_name']),
            'order_index' => (int) ($validated['order'] ?? 0),
            'is_active' => $validated['status'] === 'Aktif',
        ];

        if (!empty(trim((string) ($validated['description'] ?? '')))) {
            $payload['description'] = trim((string) $validated['description']);
        }

        try {
            $this->api->post('/legal-fields', $payload);

            return redirect()->route('admin.layanan.index')
                ->with('success', 'Practicing Area "' . $validated['field_name'] . '" berhasil ditambahkan.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Edit Practicing Area -> PUT /legal-fields/:id
     */
    public function updatePracticingArea(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'field_name' => 'required|string|min:2|max:150',
            'order' => 'required|integer|min:0',
            'status' => 'required|in:Aktif,Nonaktif',
            'description' => 'nullable|string|max:2000',
        ]);

        $payload = [
            'name' => trim($validated['field_name']),
            'order_index' => (int) $validated['order'],
            'is_active' => $validated['status'] === 'Aktif',
            'description' => trim((string) ($validated['description'] ?? '')),
        ];

        try {
            $this->api->put("/legal-fields/{$id}", $payload);

            return redirect()->route('admin.layanan.index')
                ->with('success', 'Practicing Area "' . $validated['field_name'] . '" berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Hapus Practicing Area -> DELETE /legal-fields/:id
     */
    public function destroyPracticingArea(string $id): RedirectResponse
    {
        try {
            $this->api->delete("/legal-fields/{$id}");

            return redirect()->route('admin.layanan.index')
                ->with('success', 'Practicing Area berhasil dihapus.');
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Tambah Legal Service -> POST /services
     */
    public function storeLegalService(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'category_name' => 'required|string|min:3|max:150',
            'category' => 'nullable|string|min:2|max:80',
            'order' => 'nullable|integer|min:0',
            'status' => 'required|in:Aktif,Nonaktif',
            'description' => 'nullable|string|max:2000',
        ], [
            'category_name.required' => 'Nama Legal Service wajib diisi.',
            'category_name.min' => 'Nama Legal Service minimal 3 karakter.',
        ]);

        $name = trim($validated['category_name']);
        $desc = trim((string) ($validated['description'] ?? ''));
        if (mb_strlen($desc) < 10) {
            $desc = 'Layanan hukum ' . $name . ' oleh tim advokat Kantor Hukum KSP.';
        }

        $payload = [
            'name' => $name,
            'description' => $desc,
            'category' => !empty($validated['category']) ? trim($validated['category']) : 'LITIGASI',
            'order_index' => (int) ($validated['order'] ?? 0),
            'is_active' => $validated['status'] === 'Aktif',
        ];

        try {
            $this->api->post('/services', $payload);

            return redirect()->route('admin.layanan.index')
                ->with('success', 'Legal Service "' . $name . '" berhasil ditambahkan.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Edit Legal Service -> PUT /services/:id
     */
    public function updateLegalService(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'category_name' => 'required|string|min:3|max:150',
            'category' => 'nullable|string|min:2|max:80',
            'order' => 'required|integer|min:0',
            'status' => 'required|in:Aktif,Nonaktif',
            'description' => 'nullable|string|max:2000',
        ]);

        $name = trim($validated['category_name']);
        $desc = trim((string) ($validated['description'] ?? ''));
        if (mb_strlen($desc) < 10) {
            $desc = 'Layanan hukum ' . $name . ' oleh tim advokat Kantor Hukum KSP.';
        }

        $payload = [
            'name' => $name,
            'description' => $desc,
            'order_index' => (int) $validated['order'],
            'is_active' => $validated['status'] === 'Aktif',
        ];

        if (!empty($validated['category'])) {
            $payload['category'] = trim($validated['category']);
        }

        try {
            $this->api->put("/services/{$id}", $payload);

            return redirect()->route('admin.layanan.index')
                ->with('success', 'Legal Service "' . $name . '" berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Hapus Legal Service -> DELETE /services/:id
     */
    public function destroyLegalService(string $id): RedirectResponse
    {
        try {
            $this->api->delete("/services/{$id}");

            return redirect()->route('admin.layanan.index')
                ->with('success', 'Legal Service berhasil dihapus.');
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
        }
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
