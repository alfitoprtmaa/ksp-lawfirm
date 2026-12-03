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

class DataFaqController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    private const DEFAULT_CATEGORIES = [
        'Konsultasi',
        'Perkara',
        'Biaya',
        'Layanan',
        'Akun & Privasi',
        'Umum',
    ];

    /**
     * Halaman Data FAQ (GET /admin/faq) -> GET /faqs?include_inactive=true
     */
    public function index(): View
    {
        $admin = $this->resolveAdminProfile();
        $apiError = null;
        $faqs = [];
        $summary = ['total' => 0, 'active' => 0, 'inactive' => 0];

        try {
            $response = $this->api->get('/faqs', ['include_inactive' => 'true']);
            $rawFaqs = is_array($response['data'] ?? null) ? $response['data'] : [];
            $metaSummary = $response['meta']['summary'] ?? null;

            if (is_array($metaSummary)) {
                $summary = [
                    'total' => (int) ($metaSummary['total'] ?? count($rawFaqs)),
                    'active' => (int) ($metaSummary['active'] ?? 0),
                    'inactive' => (int) ($metaSummary['inactive'] ?? 0),
                ];
            }

            foreach ($rawFaqs as $idx => $item) {
                $isActive = (bool) ($item['is_active'] ?? true);
                $updatedDate = '-';
                if (!empty($item['updated_at'] ?? $item['created_at'])) {
                    try {
                        $updatedDate = Carbon::parse($item['updated_at'] ?? $item['created_at'])
                            ->timezone('Asia/Jakarta')
                            ->locale('id')
                            ->translatedFormat('d M Y');
                    } catch (\Throwable) {
                        $updatedDate = '-';
                    }
                }

                $adminName = (string) ($item['admin']['full_name'] ?? 'Admin');

                $faqs[] = [
                    'faq_id' => (string) ($item['id'] ?? ''),
                    'question' => (string) ($item['question'] ?? ''),
                    'answer' => (string) ($item['answer'] ?? ''),
                    'category' => (string) ($item['category'] ?? 'Umum'),
                    'display_order' => (int) ($item['order_index'] ?? ($idx + 1)),
                    'is_active' => $isActive,
                    'status_label' => $isActive ? 'Dipublikasikan' : 'Draf',
                    'updated_date' => $updatedDate,
                    'updated_by' => 'oleh ' . $adminName,
                ];
            }
        } catch (LbhApiException $e) {
            $apiError = $e->friendlyMessage();
        }

        usort($faqs, fn ($a, $b) => $a['display_order'] <=> $b['display_order']);

        $categories = self::DEFAULT_CATEGORIES;
        $usedCategories = [];
        foreach ($faqs as $f) {
            $cat = trim((string) ($f['category'] ?? ''));
            if ($cat !== '') {
                $usedCategories[$cat] = true;
                if (!in_array($cat, $categories, true)) {
                    $categories[] = $cat;
                }
            }
        }

        $stats = [
            'total' => max($summary['total'], count($faqs)),
            'published' => $summary['active'] > 0
                ? $summary['active']
                : count(array_filter($faqs, fn ($f) => $f['is_active'])),
            'draft' => $summary['inactive'] > 0
                ? $summary['inactive']
                : count(array_filter($faqs, fn ($f) => !$f['is_active'])),
            'categories' => max(count($usedCategories), count(self::DEFAULT_CATEGORIES)),
        ];

        return view('admin.faq.index', compact('admin', 'faqs', 'stats', 'categories', 'apiError'));
    }

    /**
     * Simpan FAQ Baru (POST /admin/faq) -> POST /faqs
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'question' => 'required|string|min:5|max:500',
            'answer' => 'required|string|min:10|max:5000',
            'category' => 'required|string|min:2|max:100',
            'display_order' => 'nullable|integer|min:0',
            'is_active' => 'required|in:0,1',
        ], [
            'question.required' => 'Pertanyaan FAQ wajib diisi.',
            'question.min' => 'Pertanyaan FAQ minimal 5 karakter.',
            'answer.required' => 'Jawaban FAQ wajib diisi.',
            'answer.min' => 'Jawaban FAQ minimal 10 karakter.',
            'category.required' => 'Kategori FAQ wajib dipilih.',
        ]);

        $payload = [
            'question' => trim($validated['question']),
            'answer' => trim($validated['answer']),
            'category' => trim($validated['category']),
            'order_index' => (int) ($validated['display_order'] ?? 0),
            'is_active' => $validated['is_active'] === '1',
        ];

        try {
            $this->api->post('/faqs', $payload);

            return redirect()->route('admin.faq.index')
                ->with('success', 'FAQ baru berhasil ditambahkan.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Perbarui FAQ (PUT /admin/faq/{id}) -> PUT /faqs/:id
     */
    public function update(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'question' => 'required|string|min:5|max:500',
            'answer' => 'required|string|min:10|max:5000',
            'category' => 'required|string|min:2|max:100',
            'display_order' => 'required|integer|min:0',
            'is_active' => 'required|in:0,1',
        ]);

        $payload = [
            'question' => trim($validated['question']),
            'answer' => trim($validated['answer']),
            'category' => trim($validated['category']),
            'order_index' => (int) $validated['display_order'],
            'is_active' => $validated['is_active'] === '1',
        ];

        try {
            $this->api->put("/faqs/{$id}", $payload);

            return redirect()->route('admin.faq.index')
                ->with('success', 'Data FAQ berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Hapus FAQ (DELETE /admin/faq/{id}) -> DELETE /faqs/:id
     */
    public function destroy(string $id): RedirectResponse
    {
        try {
            $this->api->delete("/faqs/{$id}");

            return redirect()->route('admin.faq.index')
                ->with('success', 'Data FAQ berhasil dihapus.');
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
