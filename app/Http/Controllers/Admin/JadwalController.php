<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Concerns\FetchesPublicApiData;
use App\Http\Controllers\Controller;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class JadwalController extends Controller
{
    use FetchesPublicApiData;

    public function __construct(protected LbhApiService $api)
    {
    }

    protected function getAdminInfo(): array
    {
        $sessionAdmin = session('admin_user', session('user', []));
        $fullName = (string) ($sessionAdmin['full_name'] ?? 'Admin');

        return [
            'admin_id'  => $sessionAdmin['admin_id'] ?? ($sessionAdmin['id'] ?? null),
            'full_name' => $fullName,
            'initial'   => strtoupper(substr(trim($fullName) ?: 'A', 0, 1)),
        ];
    }

    protected function fetchLawyers(): array
    {
        $raw = $this->api->getData('/lawyers', ['limit' => 50], true, []);
        $lawyers = [];
        if (is_array($raw)) {
            foreach ($raw as $l) {
                if (!is_array($l) || (array_key_exists('is_active', $l) && !$l['is_active'])) {
                    continue;
                }
                $fullName = (string) ($l['full_name'] ?? 'Advokat');
                $shortName = trim(explode(',', $fullName)[0]);
                $specs = is_array($l['specializations'] ?? null)
                    ? array_map(fn ($s) => $this->formatSpecializationLabel((string) $s), $l['specializations'])
                    : [];

                $lawyers[] = [
                    'lawyer_id'      => (string) ($l['id'] ?? ''),
                    'full_name'      => $fullName,
                    'short_name'     => $shortName ?: $fullName,
                    'specialization' => !empty($specs) ? implode(', ', $specs) : 'Umum',
                    'photo_url'      => $this->api->assetUrl($l['photo_url'] ?? null, asset('images/lawyers/ketut.jpeg')),
                    'photo_path'     => 'images/lawyers/ketut.jpeg',
                    'is_conflict'    => false,
                ];
            }
        }
        return $lawyers;
    }

    protected function fetchCasesForDropdown(): array
    {
        $raw = $this->api->getData('/cases', ['limit' => 50], true, []);
        $cases = [];
        if (is_array($raw)) {
            foreach ($raw as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $cases[] = [
                    'booking_id'         => (string) ($c['id'] ?? ''),
                    'case_code'          => (string) ($c['case_number'] ?? '-'),
                    'consultation_title' => (string) ($c['title'] ?? '-'),
                ];
            }
        }
        return $cases;
    }

    public function index(): View
    {
        $admin = $this->getAdminInfo();
        $lawyers = $this->fetchLawyers();

        $rawSchedules = $this->api->getData('/schedules', ['limit' => 100], true, []);
        $schedules = [];

        if (is_array($rawSchedules)) {
            foreach ($rawSchedules as $sch) {
                if (!is_array($sch)) {
                    continue;
                }
                $start = !empty($sch['start_time'])
                    ? Carbon::parse((string) $sch['start_time'])->timezone('Asia/Jakarta')
                    : Carbon::now('Asia/Jakarta');
                $end = !empty($sch['end_time'])
                    ? Carbon::parse((string) $sch['end_time'])->timezone('Asia/Jakarta')
                    : $start->copy()->addHour();

                $lawyerFull = (string) ($sch['lawyer']['full_name'] ?? 'Seluruh tim');
                $lawyerShort = trim(explode(',', $lawyerFull)[0]) ?: $lawyerFull;
                $eventType = $this->normalizeEventType((string) ($sch['event_type'] ?? 'Konsultasi'));
                $caseCode = (string) ($sch['case_code'] ?: '-');
                $location = (string) ($sch['location'] ?: 'Kantor KSP & Partners');

                $schedules[] = [
                    'calendar_id'      => (string) ($sch['id'] ?? ''),
                    'lawyer_id'        => $sch['lawyer_id'] ? (string) $sch['lawyer_id'] : null,
                    'lawyer_name'      => $lawyerFull,
                    'lawyer_short'     => $lawyerShort,
                    'date'             => $start->format('Y-m-d'),
                    'event_title'      => (string) ($sch['event_title'] ?: ($eventType . ' — ' . $lawyerShort)),
                    'event_type'       => $eventType,
                    'case_code'        => $caseCode,
                    'sub_info'         => ($caseCode !== '-' ? "{$caseCode} · " : '') . $location,
                    'start_time_label' => $start->format('H:i'),
                    'end_time_label'   => $end->format('H:i'),
                    'location'         => $location,
                    'description'      => (string) ($sch['description'] ?: ($sch['notes'] ?: 'Tidak ada catatan tambahan.')),
                    'calendar_status'  => strtolower((string) ($sch['status'] ?? 'scheduled')),
                ];
            }
        }

        $now = Carbon::now('Asia/Jakarta')->locale('id');
        $todayDate = $now->format('Y-m-d');
        $currentMonth = $now->format('Y-m');

        $scheduledLawyerIds = array_unique(array_filter(array_column($schedules, 'lawyer_id')));

        $stats = [
            'monthly_count'     => count(array_filter($schedules, fn ($s) => str_starts_with($s['date'], $currentMonth))),
            'today_count'       => count(array_filter($schedules, fn ($s) => $s['date'] === $todayDate)),
            'today_label'       => $now->translatedFormat('l, j F Y'),
            'scheduled_lawyers' => count($scheduledLawyerIds) > 0 ? count($scheduledLawyerIds) : count($lawyers),
        ];

        $monthOptions = [];
        for ($i = -2; $i <= 3; $i++) {
            $m = $now->copy()->startOfMonth()->addMonths($i);
            $monthOptions[$m->format('Y-m')] = $m->locale('id')->translatedFormat('F Y');
        }

        return view('admin.jadwal.index', compact(
            'admin',
            'lawyers',
            'schedules',
            'todayDate',
            'currentMonth',
            'monthOptions',
            'stats'
        ));
    }

    public function create(): View
    {
        $admin = $this->getAdminInfo();
        $lawyers = $this->fetchLawyers();
        $bookings = $this->fetchCasesForDropdown();
        $todayDate = Carbon::now('Asia/Jakarta')->format('Y-m-d');

        return view('admin.jadwal.create', compact('admin', 'lawyers', 'bookings', 'todayDate'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'event_title'   => ['required', 'string', 'max:255'],
            'event_type'    => ['required', 'string', 'max:100'],
            'case_code'     => ['nullable', 'string', 'max:100'],
            'schedule_date' => ['required', 'date'],
            'start_time'    => ['required', 'string'],
            'end_time'      => ['required', 'string'],
            'location'      => ['required', 'string', 'max:255'],
            'description'   => ['nullable', 'string', 'max:2000'],
            'lawyer_ids'    => ['required', 'array', 'min:1'],
            'lawyer_ids.*'  => ['uuid'],
        ], [
            'lawyer_ids.required' => 'Pilih minimal satu lawyer yang bertugas.',
            'lawyer_ids.*.uuid'   => 'ID advokat tidak valid.',
        ]);

        $startTimeUtc = Carbon::parse($validated['schedule_date'] . ' ' . $validated['start_time'] . ':00', 'Asia/Jakarta')
            ->utc()
            ->format('Y-m-d\TH:i:s.000\Z');
        $endTimeUtc = Carbon::parse($validated['schedule_date'] . ' ' . $validated['end_time'] . ':00', 'Asia/Jakarta')
            ->utc()
            ->format('Y-m-d\TH:i:s.000\Z');

        $payload = array_filter([
            'start_time'  => $startTimeUtc,
            'end_time'    => $endTimeUtc,
            'event_title' => $validated['event_title'],
            'event_type'  => $validated['event_type'],
            'case_code'   => $validated['case_code'] ?: null,
            'location'    => $validated['location'],
            'description' => $validated['description'] ?: null,
            'notes'       => $validated['description'] ?: null,
            'status'      => 'SCHEDULED',
            'lawyer_ids'  => array_values($validated['lawyer_ids']),
        ], static fn ($v) => $v !== null && $v !== '');

        try {
            $response = $this->api->post('/schedules', $payload);
            $totalSelected = count($validated['lawyer_ids']);
            return redirect()
                ->route('admin.jadwal.index')
                ->with('success', $response['message'] ?? "Jadwal \"{$validated['event_title']}\" berhasil ditambahkan untuk {$totalSelected} lawyer.");
        } catch (LbhApiException $e) {
            return back()
                ->withInput()
                ->withErrors($e->toValidationErrors())
                ->with('error', $e->friendlyMessage());
        }
    }

    protected function normalizeEventType(string $raw): string
    {
        $upper = strtoupper(trim($raw));
        return match ($upper) {
            'HEARING', 'SIDANG' => 'Sidang',
            'MEDIATION', 'MEDIASI' => 'Mediasi',
            'CONSULTATION', 'KONSULTASI' => 'Konsultasi',
            'INTERNAL_MEETING', 'INTERNAL' => 'Internal',
            default => in_array($raw, ['Sidang', 'Mediasi', 'Konsultasi', 'Internal'], true) ? $raw : 'Konsultasi',
        };
    }
}
