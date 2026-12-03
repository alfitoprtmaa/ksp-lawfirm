<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FetchesPublicApiData;
use App\Services\LbhApiService;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ServicesController extends Controller
{
    use FetchesPublicApiData;

    public function __construct(protected LbhApiService $api)
    {
    }

    public function index(): View
    {
        $company = $this->fetchCompanyProfile($this->api);
        $areas = $this->fetchLegalFieldNames($this->api);
        $rawServices = $this->api->getData('/services', [], false, []);

        $categoryTaglines = [
            'PRO_BONO'     => 'Bantuan hukum cuma-cuma bagi masyarakat yang membutuhkan',
            'LITIGASI'     => 'Pendampingan dalam proses pengadilan',
            'NON_LITIGASI' => 'Penyelesaian sengketa di luar pengadilan',
            'CORPORATE'    => 'Dukungan hukum untuk kegiatan usaha dan korporasi',
        ];

        $services = [];
        if (is_array($rawServices)) {
            foreach ($rawServices as $svc) {
                if (!is_array($svc) || (array_key_exists('is_active', $svc) && !$svc['is_active'])) {
                    continue;
                }

                $name = (string) ($svc['name'] ?? 'Layanan Hukum');
                $desc = (string) ($svc['description'] ?? '');
                $catCode = strtoupper((string) ($svc['category'] ?? ''));

                $points = [];
                if ($desc !== '') {
                    $clauses = array_values(array_filter(array_map('trim', preg_split('/[.;\n]+/', $desc) ?: [])));
                    $points = array_slice($clauses, 0, 3);
                }
                if (empty($points)) {
                    $points = ['Konsultasi awal & analisis hukum', 'Pendampingan strategis oleh tim advokat'];
                }

                $services[] = [
                    'id'      => $svc['id'] ?? null,
                    'slug'    => (string) ($svc['slug'] ?? Str::slug($name)),
                    'title'   => $name,
                    'tagline' => $categoryTaglines[$catCode] ?? $this->formatSpecializationLabel($catCode ?: 'Layanan Hukum'),
                    'desc'    => $desc,
                    'points'  => $points,
                ];
            }
        }

        return view('services', [
            'whatsapp'       => $company['whatsapp'],
            'companyEmail'   => $company['email'],
            'companyPhone'   => $company['phone_display'],
            'companyProfile' => $company,
            'areas'          => $areas,
            'intro'          => $company['mission'] ?: 'Setiap persoalan memiliki konteks yang berbeda. Pilih layanan yang sesuai dengan kebutuhan Anda, mulai dari penanganan sengketa hingga pendampingan hukum berkelanjutan.',
            'services'       => $services,
        ]);
    }
}
