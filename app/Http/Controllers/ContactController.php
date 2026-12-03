<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FetchesPublicApiData;
use App\Services\LbhApiService;
use Illuminate\View\View;

class ContactController extends Controller
{
    use FetchesPublicApiData;

    public function __construct(protected LbhApiService $api)
    {
    }

    public function index(): View
    {
        $company = $this->fetchCompanyProfile($this->api);
        $whatsapp = $company['whatsapp'];
        $areas = $this->fetchLegalFieldNames($this->api);

        return view('contact', [
            'whatsapp'       => $whatsapp,
            'companyEmail'   => $company['email'],
            'companyPhone'   => $company['phone_display'],
            'companyProfile' => $company,
            'areas'          => $areas,
            'intro'          => $company['story'] ?: 'Setiap persoalan memiliki konteks yang berbeda. Pilih layanan yang sesuai dengan kebutuhan Anda, mulai dari penanganan sengketa hingga pendampingan hukum berkelanjutan.',
            'cards'          => [
                [
                    'color'    => 'green',
                    'icon'     => 'fa-brands fa-whatsapp',
                    'wide'     => true,
                    'title'    => 'WhatsApp Consultation',
                    'desc'     => 'Connect directly with our legal team for a quick and convenient consultation. Get professional guidance wherever you are.',
                    'cta'      => 'Selengkapnya',
                    'url'      => 'https://wa.me/' . $whatsapp,
                    'external' => true,
                ],
                [
                    'color'    => 'rose',
                    'icon'     => 'fa-regular fa-envelope',
                    'wide'     => true,
                    'title'    => 'Via Email',
                    'desc'     => 'Have a legal question or need further assistance? Send us an email and our team will get back to you with the information you need.',
                    'cta'      => 'Selengkapnya',
                    'url'      => 'mailto:' . $company['email'],
                    'external' => false,
                ],
                [
                    'color'    => 'blue',
                    'icon'     => 'fa-regular fa-calendar-check',
                    'wide'     => false,
                    'title'    => 'Online Meeting',
                    'desc'     => 'Discuss your legal concerns with our experienced legal team through a convenient online meeting. Get professional advice and explore your legal options.',
                    'cta'      => 'Jadwalkan Konsultasi',
                    'url'      => null,
                    'external' => false,
                ],
            ],
            'offline'        => [
                'icon'  => 'fa-solid fa-location-dot',
                'title' => 'Offline',
                'desc'  => $company['address'] ?: 'Kunjungi kantor kami untuk berkonsultasi langsung bersama tim advokat kami.',
                'cta'   => 'Lihat Lokasi',
                'url'   => 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($company['address'] ?: 'Ketut Surya Putra & Partners'),
            ],
        ]);
    }
}
