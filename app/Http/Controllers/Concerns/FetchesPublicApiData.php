<?php

namespace App\Http\Controllers\Concerns;

use App\Services\LbhApiService;

trait FetchesPublicApiData
{
    /**
     * Fetch company profile from GET /company-profile with safe defaults.
     *
     * @return array{
     *   whatsapp: string,
     *   phone_display: string,
     *   email: string,
     *   address: string,
     *   story: string,
     *   vision: string,
     *   mission: string,
     *   values: string,
     *   contact_person: string
     * }
     */
    protected function fetchCompanyProfile(LbhApiService $api): array
    {
        $profile = $api->getData('/company-profile', [], false, []);
        if (!is_array($profile)) {
            $profile = [];
        }

        $rawWa = preg_replace('/[^0-9]/', '', (string) ($profile['whatsapp_number'] ?? '6281919044044'));
        if ($rawWa === '') {
            $rawWa = '6281919044044';
        } elseif (str_starts_with($rawWa, '0')) {
            $rawWa = '62' . substr($rawWa, 1);
        }

        $phoneDisplay = $rawWa;
        if (str_starts_with($rawWa, '62')) {
            $local = '0' . substr($rawWa, 2);
            $phoneDisplay = implode('-', str_split($local, 4));
        }

        return [
            'whatsapp'       => $rawWa,
            'phone_display'  => $phoneDisplay,
            'email'          => (string) ($profile['email'] ?? 'ketutsuryaputraandpartners@gmail.com'),
            'address'        => (string) ($profile['address'] ?? 'Ketut Surya Putra & Partners'),
            'story'          => (string) ($profile['story'] ?? ''),
            'vision'         => (string) ($profile['vision'] ?? ''),
            'mission'        => (string) ($profile['mission'] ?? ''),
            'values'         => (string) ($profile['values'] ?? ''),
            'contact_person' => (string) ($profile['contact_person'] ?? 'Admin Pelayanan Klien'),
        ];
    }

    /**
     * Fetch active legal fields (practicing areas) from GET /legal-fields.
     *
     * @return array<int, string>
     */
    protected function fetchLegalFieldNames(LbhApiService $api): array
    {
        $fields = $api->getData('/legal-fields', [], false, []);
        if (!is_array($fields)) {
            return [];
        }

        $names = [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            if (array_key_exists('is_active', $field) && !$field['is_active']) {
                continue;
            }
            if (!empty($field['name'])) {
                $names[] = (string) $field['name'];
            }
        }

        return $names;
    }

    /**
     * Convert backend CaseCategory enum string (e.g. PIDANA_UMUM) to readable Indonesian label.
     */
    protected function formatSpecializationLabel(string $code): string
    {
        $map = [
            'PIDANA_UMUM'          => 'Hukum Pidana Umum',
            'PIDANA_KHUSUS'        => 'Hukum Pidana Khusus',
            'PERDATA'              => 'Hukum Perdata',
            'HUKUM_KELUARGA'       => 'Hukum Keluarga & Waris',
            'KETENAGAKERJAAN'      => 'Hukum Ketenagakerjaan',
            'TATA_USAHA_NEGARA'    => 'Hukum Tata Usaha Negara',
            'LINGKUNGAN_HIDUP'     => 'Hukum Lingkungan Hidup',
            'HUTANG_PIUTANG'       => 'Hutang Piutang & Perbankan',
            'LEGAL_AUDIT'          => 'Legal Audit & Kepatuhan',
            'KEPAILITAN'           => 'Kepailitan & PKPU',
            'KEKAYAAN_INTELEKTUAL' => 'Kekayaan Intelektual (HAKI)',
            'PERPAJAKAN'           => 'Hukum Perpajakan',
            'LAINNYA'              => 'Bidang Hukum Lainnya',
        ];

        $upper = strtoupper(trim($code));
        if (isset($map[$upper])) {
            return $map[$upper];
        }

        return ucwords(strtolower(str_replace('_', ' ', $code)));
    }
}
