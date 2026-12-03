<?php

namespace App\Http\Controllers;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Concerns\FetchesPublicApiData;
use App\Services\LbhApiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class LandingController extends Controller
{
    use FetchesPublicApiData;

    public function __construct(protected LbhApiService $api)
    {
    }

    public function index(): View
    {
        $company = $this->fetchCompanyProfile($this->api);
        $whatsapp = $company['whatsapp'];
        $companyEmail = $company['email'];
        $companyPhone = $company['phone_display'];
        $companyProfile = $company;

        $palette = [
            ['color' => 'blue',   'icon' => 'fa-solid fa-scale-balanced'],
            ['color' => 'red',    'icon' => 'fa-solid fa-building-columns'],
            ['color' => 'green',  'icon' => 'fa-solid fa-lightbulb'],
            ['color' => 'olive',  'icon' => 'fa-regular fa-building'],
            ['color' => 'orange', 'icon' => 'fa-regular fa-handshake'],
        ];

        $rawServices = $this->api->getData('/services', [], false, []);
        $services = [];
        $idx = 0;
        if (is_array($rawServices)) {
            foreach ($rawServices as $svc) {
                if (!is_array($svc) || (array_key_exists('is_active', $svc) && !$svc['is_active'])) {
                    continue;
                }
                $style = $palette[$idx % count($palette)];
                $services[] = [
                    'title' => (string) ($svc['name'] ?? 'Layanan Hukum'),
                    'color' => $style['color'],
                    'icon'  => $style['icon'],
                    'desc'  => (string) ($svc['description'] ?? ''),
                ];
                $idx++;
            }
        }

        $areas = $this->fetchLegalFieldNames($this->api);

        $rawLawyers = $this->api->getData('/lawyers', ['limit' => 20], false, []);
        $fallbackPhotos = ['ketut.jpeg', 'mivcha.jpeg', 'christian.jpeg', 'yunus.jpeg', 'bagus.jpeg'];
        $team = [];
        if (is_array($rawLawyers)) {
            foreach ($rawLawyers as $i => $lawyer) {
                if (!is_array($lawyer) || (array_key_exists('is_active', $lawyer) && !$lawyer['is_active'])) {
                    continue;
                }
                $fallbackFile = $fallbackPhotos[$i % count($fallbackPhotos)];
                $team[] = [
                    'name'      => (string) ($lawyer['full_name'] ?? 'Advokat'),
                    'photo'     => $fallbackFile,
                    'photo_url' => $this->api->assetUrl($lawyer['photo_url'] ?? null, asset('images/lawyers/' . $fallbackFile)),
                    'url'       => !empty($lawyer['linkedin_url']) ? (string) $lawyer['linkedin_url'] : route('about'),
                ];
            }
        }

        $rawArticles = $this->api->getData('/articles', ['limit' => 3, 'status' => 'PUBLISHED'], false, []);
        $news = [];
        if (is_array($rawArticles)) {
            foreach ($rawArticles as $art) {
                if (!is_array($art)) {
                    continue;
                }
                $title = (string) ($art['title'] ?? 'Artikel Hukum');
                $excerpt = (string) ($art['excerpt'] ?? Str::limit(strip_tags((string) ($art['content'] ?? '')), 150));
                $news[] = [
                    'category'  => (string) ($art['category'] ?: 'Wawasan Hukum'),
                    'title'     => $title,
                    'excerpt'   => $excerpt,
                    'image'     => 'Ilustrasi_hukum.png',
                    'image_url' => $this->api->assetUrl($art['cover_image_url'] ?? null, asset('images/Ilustrasi_hukum.png')),
                    'url'       => route('articles', ['q' => $title]),
                ];
            }
        }

        $rawFaqs = $this->api->getData('/faqs', [], false, []);
        $faqs = [];
        if (is_array($rawFaqs)) {
            foreach ($rawFaqs as $faq) {
                if (!is_array($faq) || (array_key_exists('is_active', $faq) && !$faq['is_active'])) {
                    continue;
                }
                $faqs[] = [
                    'q' => (string) ($faq['question'] ?? ''),
                    'a' => (string) ($faq['answer'] ?? ''),
                ];
            }
        }

        return view('welcome', compact(
            'whatsapp',
            'companyEmail',
            'companyPhone',
            'companyProfile',
            'services',
            'areas',
            'team',
            'news',
            'faqs'
        ));
    }

    /**
     * Submit public initial consultation / booking form -> POST /consultations.
     */
    public function submitConsultation(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'name'                    => ['required', 'string', 'min:3', 'max:150'],
            'email_or_phone'          => ['required', 'string', 'min:5', 'max:150'],
            'title'                   => ['required', 'string', 'min:3', 'max:200'],
            'message'                 => ['required', 'string', 'min:10', 'max:2000'],
            'scheduled_date'          => ['nullable', 'date_format:Y-m-d'],
            'scheduled_time'          => ['nullable', 'regex:/^\d{2}:\d{2}$/'],
            'duration'                => ['nullable', 'integer', 'in:15,30,45,60'],
            'auto_generate_meet_link' => ['nullable', 'boolean'],
        ], [
            'name.required'           => 'Nama lengkap wajib diisi.',
            'name.min'                => 'Nama minimal 3 karakter.',
            'email_or_phone.required' => 'Nomor WhatsApp atau email wajib diisi.',
            'email_or_phone.min'      => 'Nomor WhatsApp atau email minimal 5 karakter.',
            'title.required'          => 'Bidang hukum / topik wajib dipilih.',
            'message.required'        => 'Ringkasan masalah wajib diisi.',
            'message.min'             => 'Ringkasan masalah minimal 10 karakter.',
        ]);

        $payload = array_filter([
            'name'                    => $validated['name'],
            'email_or_phone'          => $validated['email_or_phone'],
            'title'                   => $validated['title'],
            'message'                 => $validated['message'],
            'scheduled_date'          => $validated['scheduled_date'] ?? null,
            'scheduled_time'          => $validated['scheduled_time'] ?? null,
            'duration'                => isset($validated['duration']) ? (int) $validated['duration'] : null,
            'auto_generate_meet_link' => isset($validated['auto_generate_meet_link']) ? (bool) $validated['auto_generate_meet_link'] : null,
        ], static fn ($v) => $v !== null && $v !== '');

        try {
            $withAuth = (bool) $request->session()->has('access_token');
            $response = $this->api->post('/consultations', $payload, $withAuth);
            $data = $response['data'] ?? [];
            $waUrl = $data['whatsapp_redirect_url'] ?? null;

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $response['message'] ?? 'Pesan konsultasi berhasil disimpan.',
                    'data'    => $data,
                ], 201);
            }

            if (!empty($waUrl)) {
                return redirect()->away((string) $waUrl);
            }

            return back()->with('success', $response['message'] ?? 'Konsultasi berhasil dikirim.');
        } catch (LbhApiException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->friendlyMessage(),
                    'errors'  => $e->toValidationErrors(),
                ], $e->statusCode >= 400 && $e->statusCode < 600 ? $e->statusCode : 422);
            }

            return back()
                ->withInput()
                ->withErrors($e->toValidationErrors())
                ->with('error', $e->friendlyMessage());
        }
    }
}
