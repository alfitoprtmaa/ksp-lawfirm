<?php

namespace App\Http\Controllers;

use App\Exceptions\LbhApiException;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LawyerJadwalController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    public function index(): View
    {
        $sessionLawyer = session('lawyer_user', session('user', []));
        $lawyer = array_merge([
            'lawyer_id'  => null,
            'role_name'  => 'Advokat',
            'full_name'  => 'Advokat KSP',
            'photo_url'  => asset('images/lawyers/ketut.jpeg'),
            'photo_path' => 'images/lawyers/ketut.jpeg',
        ], is_array($sessionLawyer) ? $sessionLawyer : []);

        if (empty($lawyer['photo_url'])) {
            $lawyer['photo_url'] = asset('images/lawyers/ketut.jpeg');
        }

        $todayDate = Carbon::now('Asia/Jakarta')->format('Y-m-d');

        $query = ['limit' => 100];
        if (!empty($lawyer['profile_id'])) {
            $query['lawyer_id'] = (string) $lawyer['profile_id'];
        } elseif (!empty($lawyer['lawyer_id'])) {
            $query['lawyer_id'] = (string) $lawyer['lawyer_id'];
        }

        $rawSchedules = $this->api->getData('/schedules', $query, true, []);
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

                $rawType = (string) ($sch['event_type'] ?? 'Konsultasi');
                $normalizedType = $this->normalizeEventType($rawType);
                $title = (string) ($sch['event_title'] ?: ($normalizedType . ' — ' . ($sch['location'] ?? 'KSP')));

                $schedules[] = [
                    'calendar_id'      => (string) ($sch['id'] ?? ''),
                    'lawyer_id'        => (string) ($sch['lawyer_id'] ?? ''),
                    'date'             => $start->format('Y-m-d'),
                    'event_title'      => $title,
                    'event_type'       => $normalizedType,
                    'agenda_label'     => $rawType !== '' ? $rawType : $normalizedType,
                    'short_sub'        => (string) ($sch['case_code'] ?: ($sch['location'] ?: $normalizedType)),
                    'case_code'        => (string) ($sch['case_code'] ?: '-'),
                    'start_time'       => $start->format('Y-m-d H:i:s'),
                    'end_time'         => $end->format('Y-m-d H:i:s'),
                    'start_time_label' => $start->format('H:i'),
                    'end_time_label'   => $end->format('H:i'),
                    'location'         => (string) ($sch['location'] ?: 'Kantor KSP & Partners'),
                    'description'      => (string) ($sch['description'] ?: ($sch['notes'] ?: 'Tidak ada catatan tambahan.')),
                    'calendar_status'  => strtolower((string) ($sch['status'] ?? 'scheduled')),
                ];
            }
        }

        return view('lawyer.jadwal.index', compact('lawyer', 'schedules', 'todayDate'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'event_title'       => ['required', 'string', 'max:255'],
            'event_type'        => ['required', 'string', 'max:100'],
            'custom_event_type' => ['nullable', 'string', 'max:100'],
            'schedule_date'     => ['required', 'date'],
            'start_time'        => ['required', 'string'],
            'end_time'          => ['required', 'string'],
            'location'          => ['nullable', 'string', 'max:255'],
            'description'       => ['nullable', 'string', 'max:2000'],
        ], [
            'event_title.required'   => 'Nama kegiatan wajib diisi.',
            'schedule_date.required' => 'Tanggal jadwal wajib diisi.',
            'start_time.required'    => 'Waktu mulai wajib diisi.',
            'end_time.required'      => 'Waktu selesai wajib diisi.',
        ]);

        $finalEventType = $validated['event_type'] === 'Lainnya' && !empty($validated['custom_event_type'])
            ? trim((string) $validated['custom_event_type'])
            : (string) $validated['event_type'];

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
            'event_type'  => $finalEventType,
            'location'    => $validated['location'] ?? 'Kantor KSP & Partners',
            'description' => $validated['description'] ?? null,
            'notes'       => $validated['description'] ?? null,
            'status'      => 'SCHEDULED',
        ], static fn ($v) => $v !== null && $v !== '');

        try {
            $response = $this->api->post('/schedules', $payload);
            return back()->with('success', $response['message'] ?? "Jadwal \"{$validated['event_title']}\" berhasil ditambahkan.");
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
            default => in_array($raw, ['Sidang', 'Mediasi', 'Konsultasi', 'Internal'], true) ? $raw : 'Lainnya',
        };
    }
}
