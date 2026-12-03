<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Controller;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\View\View;

class DataArtikelController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    private const DEFAULT_CATEGORIES = [
        'Seminar',
        'Pengabdian',
        'Kajian Hukum',
        'Kerja Sama',
        'Publikasi',
        'Edukasi Hukum',
    ];

    /**
     * Halaman 1: Daftar Artikel Kegiatan (GET /admin/artikel) -> GET /articles/admin/all
     */
    public function index(): View
    {
        $admin = $this->resolveAdminProfile();
        $apiError = null;
        $articles = [];
        $summary = ['total' => 0, 'published' => 0, 'draft' => 0, 'scheduled' => 0];

        try {
            $response = $this->api->get('/articles/admin/all', ['limit' => 50]);
            $rawArticles = is_array($response['data'] ?? null) ? $response['data'] : [];
            $metaSummary = $response['meta']['summary'] ?? null;

            if (is_array($metaSummary)) {
                $summary = [
                    'total' => (int) ($metaSummary['total'] ?? count($rawArticles)),
                    'published' => (int) ($metaSummary['published'] ?? 0),
                    'draft' => (int) ($metaSummary['draft'] ?? 0),
                    'scheduled' => (int) ($metaSummary['scheduled'] ?? 0),
                ];
            }

            foreach ($rawArticles as $item) {
                $articles[] = $this->normalizeArticle($item);
            }
        } catch (LbhApiException $e) {
            $apiError = $e->friendlyMessage();
        }

        $stats = [
            'total' => max($summary['total'], count($articles)),
            'published' => $summary['published'] > 0
                ? $summary['published']
                : count(array_filter($articles, fn ($a) => $a['status'] === 'Dipublikasikan')),
            'draft' => $summary['draft'] > 0
                ? $summary['draft']
                : count(array_filter($articles, fn ($a) => $a['status'] === 'Draf')),
            'scheduled' => $summary['scheduled'] > 0
                ? $summary['scheduled']
                : count(array_filter($articles, fn ($a) => $a['status'] === 'Terjadwal')),
        ];

        $categories = $this->mergeCategories($articles);

        return view('admin.artikel.index', compact('admin', 'articles', 'stats', 'categories', 'apiError'));
    }

    /**
     * Halaman 2: Form Tambah Artikel (GET /admin/artikel/create)
     */
    public function create(): View
    {
        $admin = $this->resolveAdminProfile();
        $categories = self::DEFAULT_CATEGORIES;
        $article = null;

        return view('admin.artikel.create', compact('admin', 'categories', 'article'));
    }

    /**
     * Halaman Edit Artikel (GET /admin/artikel/{id}/edit)
     */
    public function edit(string $id): View|RedirectResponse
    {
        $admin = $this->resolveAdminProfile();
        $article = null;
        $allArticles = [];

        try {
            $response = $this->api->get('/articles/admin/all', ['limit' => 100]);
            $rawArticles = is_array($response['data'] ?? null) ? $response['data'] : [];
            foreach ($rawArticles as $item) {
                $normalized = $this->normalizeArticle($item);
                $allArticles[] = $normalized;
                if ($normalized['article_id'] === $id) {
                    $article = $normalized;
                }
            }
        } catch (LbhApiException $e) {
            return redirect()->route('admin.artikel.index')->with('error', $e->friendlyMessage());
        }

        if ($article === null) {
            return redirect()->route('admin.artikel.index')->with('error', 'Artikel tidak ditemukan.');
        }

        $categories = $this->mergeCategories($allArticles);

        return view('admin.artikel.create', compact('admin', 'categories', 'article'));
    }

    /**
     * Simpan Artikel Baru (POST /admin/artikel) -> POST /articles
     */
    public function store(Request $request): RedirectResponse
    {
        [$fields, $files, $statusLabel] = $this->validateAndBuildArticlePayload($request);

        try {
            $this->api->upload('POST', '/articles', $fields, $files);

            $msg = match ($statusLabel) {
                'Draf' => 'Artikel "' . $fields['title'] . '" berhasil disimpan sebagai Draf.',
                'Terjadwal' => 'Artikel "' . $fields['title'] . '" berhasil dijadwalkan untuk publikasi.',
                default => 'Artikel "' . $fields['title'] . '" berhasil dipublikasikan.',
            };

            return redirect()->route('admin.artikel.index')->with('success', $msg);
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Perbarui Artikel (PUT /admin/artikel/{id}) -> PUT /articles/:id
     */
    public function update(Request $request, string $id): RedirectResponse
    {
        [$fields, $files] = $this->validateAndBuildArticlePayload($request);

        try {
            $this->api->upload('PUT', "/articles/{$id}", $fields, $files);

            return redirect()->route('admin.artikel.index')
                ->with('success', 'Artikel "' . $fields['title'] . '" berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()->withInput()->withErrors($e->toValidationErrors())->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Hapus Artikel (DELETE /admin/artikel/{id}) -> DELETE /articles/:id
     */
    public function destroy(string $id): RedirectResponse
    {
        try {
            $this->api->delete("/articles/{$id}");

            return redirect()->route('admin.artikel.index')
                ->with('success', 'Artikel berhasil dihapus.');
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
        }
    }

    /**
     * Validasi & susun payload untuk POST /articles atau PUT /articles/:id.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: string}
     */
    private function validateAndBuildArticlePayload(Request $request): array
    {
        $validated = $request->validate([
            'title' => 'required|string|min:5|max:200',
            'summary' => 'nullable|string|max:160',
            'article_body' => 'required|string|min:20',
            'category' => 'required|string|min:2|max:80',
            'author_name' => 'nullable|string|max:120',
            'publish_mode' => 'required|in:now,schedule',
            'scheduled_date' => 'nullable|date',
            'action_type' => 'nullable|in:draft,publish',
            'article_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ], [
            'title.required' => 'Judul artikel wajib diisi.',
            'title.min' => 'Judul artikel minimal 5 karakter.',
            'article_body.required' => 'Isi artikel wajib diisi.',
            'article_body.min' => 'Isi artikel minimal 20 karakter.',
            'category.required' => 'Kategori artikel wajib dipilih.',
            'article_image.max' => 'Ukuran gambar sampul maksimal 5 MB.',
        ]);

        $actionType = $validated['action_type'] ?? 'publish';
        $publishMode = $validated['publish_mode'] ?? 'now';

        $apiStatus = 'PUBLISHED';
        $statusLabel = 'Dipublikasikan';
        $scheduledAt = null;

        if ($actionType === 'draft') {
            $apiStatus = 'DRAFT';
            $statusLabel = 'Draf';
        } elseif ($publishMode === 'schedule') {
            $apiStatus = 'SCHEDULED';
            $statusLabel = 'Terjadwal';
            $dateStr = !empty($validated['scheduled_date'])
                ? $validated['scheduled_date']
                : Carbon::now('Asia/Jakarta')->addDay()->format('Y-m-d');
            $scheduledAt = Carbon::parse($dateStr . ' 09:00:00', 'Asia/Jakarta')
                ->utc()
                ->format('Y-m-d\TH:i:s.000\Z');
        }

        $body = trim($validated['article_body']);
        $summary = trim((string) ($validated['summary'] ?? ''));
        if (mb_strlen($summary) < 10) {
            $plain = trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '');
            $summary = Str::limit($plain !== '' ? $plain : $validated['title'] . ' — artikel kegiatan KSP.', 155, '');
        }
        $summary = mb_substr($summary, 0, 160);

        $fields = [
            'title' => trim($validated['title']),
            'summary' => $summary,
            'article_body' => $body,
            'category' => trim($validated['category']),
            'author_name' => trim((string) ($validated['author_name'] ?? 'Admin')) ?: 'Admin',
            'status' => $apiStatus,
        ];

        if ($scheduledAt !== null) {
            $fields['scheduled_at'] = $scheduledAt;
        }

        $files = [];
        if ($request->hasFile('article_image') && $request->file('article_image')->isValid()) {
            $files['article_image'] = $request->file('article_image');
        }

        return [$fields, $files, $statusLabel];
    }

    private function normalizeArticle(array $item): array
    {
        $rawStatus = strtoupper((string) ($item['status'] ?? 'DRAFT'));
        $statusLabel = match ($rawStatus) {
            'PUBLISHED' => 'Dipublikasikan',
            'SCHEDULED' => 'Terjadwal',
            default => 'Draf',
        };

        $dateRef = $item['published_at'] ?? ($item['scheduled_at'] ?? ($item['created_at'] ?? null));
        $publishedDate = '-';
        if (!empty($dateRef)) {
            try {
                $publishedDate = Carbon::parse($dateRef)
                    ->timezone('Asia/Jakarta')
                    ->locale('id')
                    ->translatedFormat('d M Y');
            } catch (\Throwable) {
                $publishedDate = (string) $dateRef;
            }
        }

        $updatedNote = 'Baru diperbarui';
        if (!empty($item['updated_at'])) {
            try {
                $updatedNote = Carbon::parse($item['updated_at'])
                    ->timezone('Asia/Jakarta')
                    ->locale('id')
                    ->diffForHumans();
            } catch (\Throwable) {
                $updatedNote = 'Diperbarui';
            }
        }

        $scheduledDate = '';
        if (!empty($item['scheduled_at'])) {
            try {
                $scheduledDate = Carbon::parse($item['scheduled_at'])->timezone('Asia/Jakarta')->format('Y-m-d');
            } catch (\Throwable) {
                $scheduledDate = '';
            }
        }

        return [
            'article_id' => (string) ($item['id'] ?? ''),
            'title' => (string) ($item['title'] ?? 'Tanpa Judul'),
            'slug' => (string) ($item['slug'] ?? ''),
            'summary' => (string) ($item['excerpt'] ?? $item['summary'] ?? ''),
            'article_body' => (string) ($item['content'] ?? ''),
            'category' => (string) ($item['category'] ?? 'Publikasi'),
            'author_name' => (string) ($item['author_name'] ?? ($item['admin']['full_name'] ?? 'Admin')),
            'status' => $statusLabel,
            'raw_status' => $rawStatus,
            'published_date' => $publishedDate,
            'updated_note' => $updatedNote,
            'scheduled_date' => $scheduledDate,
            'cover_image_url' => $this->api->assetUrl($item['cover_image_url'] ?? null),
        ];
    }

    private function mergeCategories(array $articles): array
    {
        $categories = self::DEFAULT_CATEGORIES;
        foreach ($articles as $art) {
            $cat = trim((string) ($art['category'] ?? ''));
            if ($cat !== '' && !in_array($cat, $categories, true)) {
                $categories[] = $cat;
            }
        }

        return $categories;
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
