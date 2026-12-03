<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\FetchesPublicApiData;
use App\Http\Controllers\Controller;
use App\Services\LbhApiService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    use FetchesPublicApiData;

    public function __construct(protected LbhApiService $api)
    {
    }

    public function index(Request $request): View
    {
        $sessionAdmin = session('admin_user', session('user', []));
        $fullName = (string) ($sessionAdmin['full_name'] ?? 'Admin');
        $admin = [
            'admin_id'  => $sessionAdmin['admin_id'] ?? ($sessionAdmin['id'] ?? null),
            'full_name' => $fullName,
            'initial'   => strtoupper(substr(trim($fullName) ?: 'A', 0, 1)),
        ];

        $now = Carbon::now('Asia/Jakarta');
        $availableMonths = [];
        for ($i = 0; $i < 6; $i++) {
            $m = $now->copy()->startOfMonth()->subMonths($i);
            $availableMonths[$m->format('Y-m')] = $m->locale('id')->translatedFormat('F Y');
        }

        $selectedMonth = (string) $request->query('month', $now->format('Y-m'));
        if (!preg_match('/^\d{4}-\d{2}$/', $selectedMonth)) {
            $selectedMonth = $now->format('Y-m');
        }
        $selectedMonthLabel = $availableMonths[$selectedMonth]
            ?? Carbon::createFromFormat('Y-m', $selectedMonth, 'Asia/Jakarta')->locale('id')->translatedFormat('F Y');

        $data = $this->api->getData('/admin/dashboard', ['month' => $selectedMonth], true, []);
        if (!is_array($data)) {
            $data = [];
        }

        $monthly = is_array($data['monthly_metrics'] ?? null) ? $data['monthly_metrics'] : [];
        $stats = is_array($data['statistics'] ?? null) ? $data['statistics'] : [];
        $casesByStatus = is_array($stats['totalCasesByStatus'] ?? null) ? $stats['totalCasesByStatus'] : [];

        $activeLawyers = (int) ($stats['totalActiveLawyers'] ?? ($data['total_active_lawyers'] ?? 0));
        $lawyersSummary = [];
        try {
            $lawyersRes = $this->api->get('/lawyers', ['limit' => 1]);
            $lawyersSummary = is_array($lawyersRes['meta']['summary'] ?? null) ? $lawyersRes['meta']['summary'] : [];
        } catch (\Throwable) {
        }
        $totalLawyers = (int) ($lawyersSummary['total'] ?? $activeLawyers);

        $monthlyConsults = (int) ($monthly['consultations_count'] ?? ($monthly['total_bookings_this_month'] ?? 0));
        $newCasesCount = (int) ($monthly['new_cases_count'] ?? ($monthly['new_cases_this_month'] ?? 0));
        $monthlyTotalActivity = $monthlyConsults + $newCasesCount;
        $growthPct = (int) ($monthly['growth_percentage'] ?? 0);
        $prevMonthName = Carbon::createFromFormat('Y-m', $selectedMonth, 'Asia/Jakarta')
            ->subMonth()
            ->locale('id')
            ->translatedFormat('F');

        $growthPrefix = $growthPct >= 0 ? '↑' : '↓';
        $growthLabel = "{$growthPrefix} " . abs($growthPct) . "% dari {$prevMonthName}";

        $pendingConfirmations = (int) ($stats['pendingBookingsCount'] ?? ($data['pending_bookings_count'] ?? 0));
        $completedCases = (int) (($casesByStatus['CLOSED'] ?? 0) + ($casesByStatus['ARCHIVED'] ?? 0));
        $totalCases = max((int) ($stats['totalCases'] ?? 0), $completedCases);
        $completionPct = $totalCases > 0 ? round(($completedCases / $totalCases) * 100, 1) : 0;

        $metrics = [
            'total_lawyers'           => $totalLawyers,
            'active_lawyers'          => $activeLawyers,
            'monthly_consultations'   => $monthlyTotalActivity,
            'consultation_growth'     => $growthLabel,
            'growth_positive'         => $growthPct >= 0,
            'pending_confirmations'   => $pendingConfirmations,
            'completed_consultations' => $completedCases,
            'completion_rate'         => "{$completionPct}% dari total perkara",
        ];

        // 6-month trend bars
        $rawTrend = is_array($data['six_month_trend'] ?? null) ? $data['six_month_trend'] : [];
        $maxCount = 1;
        foreach ($rawTrend as $t) {
            $c = (int) ($t['consultations_count'] ?? 0) + (int) ($t['cases_count'] ?? 0);
            if ($c > $maxCount) {
                $maxCount = $c;
            }
        }
        $scaleMax = max(10, (int) (ceil($maxCount / 10) * 10));

        $selectedTrendNote = "0 aktivitas pada {$selectedMonthLabel}";
        $consultationTrends = [];
        foreach ($rawTrend as $t) {
            if (!is_array($t)) {
                continue;
            }
            $mKey = (string) ($t['month'] ?? '');
            $count = (int) ($t['consultations_count'] ?? 0) + (int) ($t['cases_count'] ?? 0);
            $isCurrent = $mKey === $selectedMonth;

            $mCarbon = preg_match('/^\d{4}-\d{2}$/', $mKey)
                ? Carbon::createFromFormat('Y-m', $mKey, 'Asia/Jakarta')->locale('id')
                : null;
            $shortMonth = $mCarbon ? $mCarbon->translatedFormat('M') : (string) ($t['label'] ?? $mKey);
            $fullMonth = $mCarbon ? $mCarbon->translatedFormat('F Y') : $shortMonth;

            if ($isCurrent) {
                $selectedTrendNote = "{$count} konsultasi & perkara pada {$fullMonth}";
            }

            $consultationTrends[] = [
                'month'      => $shortMonth,
                'count'      => $count,
                'percentage' => $scaleMax > 0 ? round(($count / $scaleMax) * 100, 2) : 0,
                'is_current' => $isCurrent,
            ];
        }

        // Upcoming schedules
        $scheduleDate = $now->locale('id')->translatedFormat('l, j F Y');
        $rawSchedules = is_array($data['upcoming_schedules'] ?? null) ? $data['upcoming_schedules'] : [];
        $upcomingSchedules = [];
        foreach (array_slice($rawSchedules, 0, 5) as $sch) {
            if (!is_array($sch)) {
                continue;
            }
            $start = !empty($sch['start_time'])
                ? Carbon::parse((string) $sch['start_time'])->timezone('Asia/Jakarta')
                : $now;
            $upcomingSchedules[] = [
                'calendar_id' => $sch['id'] ?? '',
                'time'        => $start->format('H.i'),
                'event_title' => (string) ($sch['event_title'] ?: ($sch['notes'] ?: 'Jadwal Konsultasi')),
                'lawyer_name' => (string) ($sch['lawyer']['full_name'] ?? 'Tim Advokat'),
                'event_type'  => (string) ($sch['event_type'] ?: ($sch['location'] ?: 'Terjadwal')),
            ];
        }

        // Recent cases
        $statusLabels = [
            'DRAFT'       => 'Draft',
            'ACTIVE'      => 'Aktif',
            'IN_PROGRESS' => 'Dalam Proses',
            'ON_HOLD'     => 'Ditunda',
            'CLOSED'      => 'Selesai',
            'ARCHIVED'    => 'Diarsipkan',
            'REJECTED'    => 'Ditolak',
        ];
        $rawRecentCases = is_array($data['recent_cases'] ?? null) ? $data['recent_cases'] : [];
        $recentCases = [];
        foreach ($rawRecentCases as $rc) {
            if (!is_array($rc)) {
                continue;
            }
            $st = strtoupper((string) ($rc['status'] ?? 'ACTIVE'));
            $createdAt = !empty($rc['created_at'])
                ? Carbon::parse((string) $rc['created_at'])->timezone('Asia/Jakarta')->locale('id')->translatedFormat('j M Y')
                : '-';
            $recentCases[] = [
                'id'                 => $rc['id'] ?? '',
                'booking_id'         => $rc['booking_id'] ?? null,
                'case_code'          => (string) ($rc['case_number'] ?? '-'),
                'consultation_title' => (string) ($rc['title'] ?? '-'),
                'applicant_name'     => (string) ($rc['customer']['full_name'] ?? '-'),
                'category_name'      => $this->formatSpecializationLabel((string) ($rc['case_category'] ?? 'PERDATA')),
                'booking_status'     => $statusLabels[$st] ?? $st,
                'created_at'         => $createdAt,
            ];
        }

        return view('admin.dashboard', compact(
            'admin',
            'availableMonths',
            'selectedMonth',
            'selectedMonthLabel',
            'metrics',
            'consultationTrends',
            'selectedTrendNote',
            'scaleMax',
            'scheduleDate',
            'upcomingSchedules',
            'recentCases'
        ));
    }
}
