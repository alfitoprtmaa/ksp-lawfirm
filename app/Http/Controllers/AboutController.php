<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FetchesPublicApiData;
use App\Services\LbhApiService;
use Illuminate\View\View;

class AboutController extends Controller
{
    use FetchesPublicApiData;

    public function __construct(protected LbhApiService $api)
    {
    }

    public function index(): View
    {
        $company = $this->fetchCompanyProfile($this->api);
        $areas = $this->fetchLegalFieldNames($this->api);
        $rawLawyers = $this->api->getData('/lawyers', ['limit' => 30], false, []);

        $fallbackPhotos = ['ketut.jpeg', 'mivcha.jpeg', 'christian.jpeg', 'yunus.jpeg', 'bagus.jpeg'];
        $mappedLawyers = [];

        if (is_array($rawLawyers)) {
            foreach ($rawLawyers as $i => $lawyer) {
                if (!is_array($lawyer) || (array_key_exists('is_active', $lawyer) && !$lawyer['is_active'])) {
                    continue;
                }

                $specs = is_array($lawyer['specializations'] ?? null) ? $lawyer['specializations'] : [];
                $points = array_map(fn ($s) => $this->formatSpecializationLabel((string) $s), $specs);
                if (!empty($lawyer['region'])) {
                    $points[] = 'Wilayah Praktik: ' . $lawyer['region'];
                }
                if (empty($points)) {
                    $points = ['Pendampingan dan konsultasi hukum profesional'];
                }

                $fallbackFile = $fallbackPhotos[$i % count($fallbackPhotos)];

                $mappedLawyers[] = [
                    'id'           => $lawyer['id'] ?? null,
                    'name'         => (string) ($lawyer['full_name'] ?? 'Advokat'),
                    'photo'        => $fallbackFile,
                    'photo_url'    => $this->api->assetUrl($lawyer['photo_url'] ?? null, asset('images/lawyers/' . $fallbackFile)),
                    'bio'          => (string) ($lawyer['track_record'] ?: 'Advokat dan konsultan hukum berpengalaman di Ketut Surya Putra & Partners.'),
                    'points'       => $points,
                    'linkedin_url' => $lawyer['linkedin_url'] ?? null,
                ];
            }
        }

        $founder = $mappedLawyers[0] ?? [
            'name'      => 'Ketut Surya Putra & Partners',
            'photo'     => 'ketut.jpeg',
            'photo_url' => asset('images/lawyers/ketut.jpeg'),
            'bio'       => $company['story'] ?: 'Kantor hukum dan lembaga bantuan hukum profesional.',
            'points'    => ['Pendampingan litigasi & non-litigasi', 'Konsultasi hukum strategis'],
        ];

        $partners = count($mappedLawyers) > 1 ? array_slice($mappedLawyers, 1) : [];

        return view('about', [
            'whatsapp'       => $company['whatsapp'],
            'companyEmail'   => $company['email'],
            'companyPhone'   => $company['phone_display'],
            'companyProfile' => $company,
            'areas'          => $areas,
            'intro'          => $company['story'] ?: 'Setiap persoalan memiliki konteks yang berbeda. Pilih layanan yang sesuai dengan kebutuhan Anda, mulai dari penanganan sengketa hingga pendampingan hukum berkelanjutan.',
            'founder'        => $founder,
            'partners'       => $partners,
        ]);
    }
}
