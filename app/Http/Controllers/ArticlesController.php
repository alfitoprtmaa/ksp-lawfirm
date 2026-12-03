<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FetchesPublicApiData;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ArticlesController extends Controller
{
    use FetchesPublicApiData;

    public function __construct(protected LbhApiService $api)
    {
    }

    public function index(): View
    {
        $company = $this->fetchCompanyProfile($this->api);
        $areas = $this->fetchLegalFieldNames($this->api);

        $rawArticles = $this->api->getData('/articles', ['limit' => 50, 'status' => 'PUBLISHED'], false, []);
        $articles = [];
        $categorySet = [];

        if (is_array($rawArticles)) {
            foreach ($rawArticles as $art) {
                if (!is_array($art)) {
                    continue;
                }
                $category = (string) ($art['category'] ?: 'Wawasan Hukum');
                $categorySet[$category] = true;

                $contentText = strip_tags((string) ($art['content'] ?? ''));
                $wordCount = str_word_count($contentText);
                $minutes = max(1, (int) ceil($wordCount / 180));

                $rawDate = $art['published_at'] ?? ($art['created_at'] ?? null);
                $dateStr = $rawDate ? Carbon::parse((string) $rawDate)->format('Y-m-d') : date('Y-m-d');

                $articles[] = [
                    'id'        => $art['id'] ?? null,
                    'slug'      => $art['slug'] ?? '',
                    'category'  => $category,
                    'minutes'   => $minutes,
                    'title'     => (string) ($art['title'] ?? 'Artikel Hukum'),
                    'excerpt'   => (string) ($art['excerpt'] ?: Str::limit($contentText, 160)),
                    'content'   => (string) ($art['content'] ?? ''),
                    'date'      => $dateStr,
                    'image'     => 'Ilustrasi_hukum.png',
                    'image_url' => $this->api->assetUrl($art['cover_image_url'] ?? null, asset('images/Ilustrasi_hukum.png')),
                    'author'    => (string) ($art['author_name'] ?? ($art['admin']['full_name'] ?? 'Tim Redaksi KSP')),
                    'url'       => '#artikel-' . ($art['slug'] ?? ($art['id'] ?? '')),
                ];
            }
        }

        $first = $articles[0] ?? null;
        $featured = $first ? [
            'kicker'    => $first['category'],
            'title'     => $first['title'],
            'excerpt'   => $first['excerpt'],
            'image'     => $first['image'],
            'image_url' => $first['image_url'],
            'caption'   => 'Ditulis oleh ' . $first['author'] . ' • ' . $first['date'],
            'url'       => $first['url'],
        ] : [
            'kicker'    => 'Wawasan Hukum',
            'title'     => 'Belum ada artikel dipublikasikan',
            'excerpt'   => 'Informasi dan panduan hukum terbaru akan segera hadir di sini.',
            'image'     => 'Ilustrasi_hukum.png',
            'image_url' => asset('images/Ilustrasi_hukum.png'),
            'caption'   => 'Ketut Surya Putra & Partners',
            'url'       => '#jelajah',
        ];

        $categories = array_keys($categorySet);

        return view('articles', [
            'whatsapp'       => $company['whatsapp'],
            'companyEmail'   => $company['email'],
            'companyPhone'   => $company['phone_display'],
            'companyProfile' => $company,
            'areas'          => $areas,
            'intro'          => [
                'Memahami hukum. Membela hak.',
                'Informasi, panduan praktis, dan cerita pendampingan untuk membantu Anda mengambil langkah yang tepat.',
            ],
            'featured'       => $featured,
            'categories'     => $categories,
            'articles'       => $articles,
        ]);
    }
}
