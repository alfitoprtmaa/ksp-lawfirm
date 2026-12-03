<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Controller;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class KonsultasiOnlineController extends Controller
{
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

    public function index(): View
    {
        $admin = $this->getAdminInfo();
        $now = Carbon::now('Asia/Jakarta');

        // 1. Fetch availability config from GET /consultations/availability
        $availData = $this->api->getData('/consultations/availability', [], true, []);
        $cfg = is_array($availData['availability_config'] ?? null) ? $availData['availability_config'] : [];

        $fullToShort = [
            'senin' => 'Sen', 'selasa' => 'Sel', 'rabu' => 'Rab',
            'kamis' => 'Kam', 'jumat' => 'Jum', 'sabtu' => 'Sab', 'minggu' => 'Min',
            'sen' => 'Sen', 'sel' => 'Sel', 'rab' => 'Rab',
            'kam' => 'Kam', 'jum' => 'Jum', 'sab' => 'Sab', 'min' => 'Min',
        ];

        $rawDays = is_array($cfg['days'] ?? null) ? $cfg['days'] : ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat'];
        $daysShort = [];
        foreach ($rawDays as $d) {
            $key = strtolower(trim((string) $d));
            if (isset($fullToShort[$key])) {
                $daysShort[] = $fullToShort[$key];
            }
        }
        if (empty($daysShort)) {
            $daysShort = ['Sen', 'Sel', 'Rab', 'Kam', 'Jum'];
        }

        $startTimes = is_array($cfg['start_times'] ?? null) ? $cfg['start_times'] : ['09:00', '13:00'];
        $endTimes = is_array($cfg['end_times'] ?? null) ? $cfg['end_times'] : ['11:00', '15:00'];
        $timeSlots = [];
        $slotCount = max(count($startTimes), count($endTimes));
        for ($i = 0; $i < $slotCount; $i++) {
            $s = (string) ($startTimes[$i] ?? '09:00');
            $e = (string) ($endTimes[$i] ?? '11:00');
            $timeSlots[] = ['start' => $s, 'end' => $e];
        }
        if (empty($timeSlots)) {
            $timeSlots = [['start' => '09:00', 'end' => '11:00']];
        }

        $duration = (int) ($cfg['duration'] ?? 30);
        $availability = [
            'start_date' => !empty($cfg['start_date']) ? Carbon::parse((string) $cfg['start_date'])->format('Y-m-d') : $now->format('Y-m-d'),
            'end_date'   => !empty($cfg['end_date']) ? Carbon::parse((string) $cfg['end_date'])->format('Y-m-d') : $now->copy()->endOfMonth()->format('Y-m-d'),
            'days'       => array_values(array_unique($daysShort)),
            'time_slots' => $timeSlots,
            'duration'   => $duration,
        ];

        $dailySlots = 0;
        foreach ($availability['time_slots'] as $slot) {
            $sParts = array_map('intval', explode(':', $slot['start']));
            $eParts = array_map('intval', explode(':', $slot['end']));
            if (count($sParts) >= 2 && count($eParts) >= 2) {
                $diff = (($eParts[0] * 60) + $eParts[1]) - (($sParts[0] * 60) + $sParts[1]);
                if ($diff > 0 && $duration > 0) {
                    $dailySlots += intdiv($diff, $duration);
                }
            }
        }

        // 2. Fetch consultations from GET /consultations/admin
        $rawConsults = $this->api->getData('/consultations/admin', ['limit' => 50], true, []);
        if (!is_array($rawConsults)) {
            $rawConsults = [];
        }

        $consultations = [];
        $todayStr = $now->format('Y-m-d');
        $todaySessions = 0;
        $completedTotal = 0;
        $scheduledTotal = 0;

        foreach ($rawConsults as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (string) ($item['id'] ?? '');
            $statusUpper = strtoupper((string) ($item['status'] ?? 'NEW'));
            $emailStatusRaw = strtoupper((string) ($item['email_status'] ?? 'PENDING'));
            $emailStatusLabel = $emailStatusRaw === 'SENT' ? 'Terkirim' : ($emailStatusRaw === 'FAILED' ? 'Gagal' : 'Menunggu');

            $schedDate = !empty($item['scheduled_date'])
                ? Carbon::parse((string) $item['scheduled_date'])->timezone('Asia/Jakarta')
                : (!empty($item['created_at']) ? Carbon::parse((string) $item['created_at'])->timezone('Asia/Jakarta') : $now);

            $schedDateRaw = $schedDate->format('Y-m-d');
            if ($schedDateRaw === $todayStr) {
                $todaySessions++;
            }
            if ($statusUpper === 'FOLLOWED_UP') {
                $completedTotal++;
            } elseif ($statusUpper !== 'CANCELLED') {
                $scheduledTotal++;
            }

            $itemDuration = (int) ($item['duration'] ?? $duration);
            $schedTimeRaw = (string) ($item['scheduled_time'] ?? $schedDate->format('H:i'));
            $timeRangeLabel = $schedTimeRaw;
            if (preg_match('/^(\d{2}):(\d{2})$/', $schedTimeRaw, $m)) {
                $startCarbon = Carbon::createFromTime((int) $m[1], (int) $m[2]);
                $endCarbon = $startCarbon->copy()->addMinutes($itemDuration);
                $timeRangeLabel = $startCarbon->format('H.i') . '–' . $endCarbon->format('H.i') . ' WIB';
            }

            $consultations[] = [
                'consultation_id'      => $id,
                'customer_id'          => $item['customer_id'] ?? null,
                'calendar_id'          => $item['calendar_id'] ?? null,
                'lawyer_id'            => $item['lawyer_id'] ?? null,
                'title'                => (string) ($item['title'] ?? 'Konsultasi Online'),
                'client_name'          => (string) ($item['name'] ?? 'Klien'),
                'email'                => (string) ($item['email_or_phone'] ?? '-'),
                'consultation_date'    => $schedDate->locale('id')->translatedFormat('d M Y'),
                'scheduled_date_raw'   => $schedDateRaw,
                'consultation_time'    => $timeRangeLabel,
                'scheduled_time_raw'   => $schedTimeRaw,
                'duration'             => $itemDuration . ' menit',
                'duration_raw'         => $itemDuration,
                'email_status'         => $emailStatusLabel,
                'email_status_raw'     => $emailStatusRaw,
                'consultation_status'  => strtolower($statusUpper),
                'meet_link'            => (string) ($item['meet_link'] ?? ''),
                'description'          => (string) ($item['message'] ?? '-'),
                'meet_link_update_url' => $id !== '' ? route('admin.konsultasionline.meetLink', ['id' => $id]) : '',
            ];
        }

        // Fetch active lawyers for optional lawyer assignment in meet-link modal
        $rawLawyers = $this->api->getData('/lawyers', ['limit' => 50], true, []);
        $lawyers = is_array($rawLawyers) ? array_values(array_filter($rawLawyers, 'is_array')) : [];

        $stats = [
            'scheduled_total' => $scheduledTotal,
            'today_sessions'  => $todaySessions,
            'available_slots' => $dailySlots,
            'slot_duration'   => $duration,
            'completed_total' => $completedTotal,
            'period_label'    => 'Periode ' . $now->locale('id')->translatedFormat('F Y'),
        ];

        $periodDisplay = Carbon::parse($availability['start_date'])->locale('id')->translatedFormat('d M')
            . '–' . Carbon::parse($availability['end_date'])->locale('id')->translatedFormat('d M Y');

        return view('admin.konsultasionline.index', compact(
            'admin',
            'stats',
            'availability',
            'consultations',
            'lawyers',
            'periodDisplay'
        ));
    }

    public function saveAvailability(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'start_date'  => ['required', 'date'],
            'end_date'    => ['required', 'date', 'after_or_equal:start_date'],
            'days'        => ['required', 'array', 'min:1'],
            'days.*'      => ['string'],
            'start_times' => ['required', 'array', 'min:1'],
            'end_times'   => ['required', 'array', 'min:1'],
            'duration'    => ['required', 'integer', 'in:15,30,45,60'],
        ], [
            'days.required' => 'Pilih minimal satu hari tersedia.',
        ]);

        $shortToFull = [
            'sen' => 'Senin', 'sel' => 'Selasa', 'rab' => 'Rabu',
            'kam' => 'Kamis', 'jum' => 'Jumat', 'sab' => 'Sabtu', 'min' => 'Minggu',
        ];
        $normalizedDays = array_map(function ($d) use ($shortToFull) {
            $k = strtolower(trim((string) $d));
            return $shortToFull[$k] ?? (string) $d;
        }, $validated['days']);

        try {
            $response = $this->api->post('/consultations/availability', [
                'start_date'  => $validated['start_date'],
                'end_date'    => $validated['end_date'],
                'days'        => array_values($normalizedDays),
                'start_times' => array_values($validated['start_times']),
                'end_times'   => array_values($validated['end_times']),
                'duration'    => (int) $validated['duration'],
                'is_active'   => true,
            ]);

            return redirect()
                ->route('admin.konsultasionline.index')
                ->with('success', $response['message'] ?? 'Pengaturan ketersediaan slot konsultasi online berhasil disimpan.');
        } catch (LbhApiException $e) {
            return back()
                ->withInput()
                ->withErrors($e->toValidationErrors())
                ->with('error', $e->friendlyMessage());
        }
    }

    public function updateMeetLink(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'meet_link'      => ['nullable', 'string', 'min:5', 'max:500'],
            'auto_generate'  => ['nullable', 'boolean'],
            'scheduled_date' => ['nullable', 'date'],
            'scheduled_time' => ['nullable', 'regex:/^\d{2}:\d{2}$/'],
            'duration'       => ['nullable', 'integer', 'in:15,30,45,60'],
            'lawyer_id'      => ['nullable', 'uuid'],
            'email_status'   => ['nullable', 'in:PENDING,SENT,FAILED'],
        ]);

        $autoGenerate = filter_var($request->input('auto_generate', false), FILTER_VALIDATE_BOOLEAN);
        if (empty($validated['meet_link']) && !$autoGenerate) {
            $autoGenerate = true;
        }

        $payload = array_filter([
            'meet_link'      => $validated['meet_link'] ?: null,
            'auto_generate'  => $autoGenerate ? true : null,
            'scheduled_date' => $validated['scheduled_date'] ?? null,
            'scheduled_time' => $validated['scheduled_time'] ?? null,
            'duration'       => isset($validated['duration']) ? (int) $validated['duration'] : null,
            'lawyer_id'      => $validated['lawyer_id'] ?? null,
            'email_status'   => $validated['email_status'] ?? 'SENT',
        ], static fn ($v) => $v !== null && $v !== '');

        try {
            $response = $this->api->patch("/consultations/{$id}/meet-link", $payload);
            return redirect()
                ->route('admin.konsultasionline.index')
                ->with('success', $response['message'] ?? 'Link meeting konsultasi berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()
                ->withErrors($e->toValidationErrors())
                ->with('error', $e->friendlyMessage());
        }
    }
}
