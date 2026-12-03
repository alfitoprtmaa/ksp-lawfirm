<?php

namespace App\Http\Controllers;

use App\Services\LbhApiService;
use Illuminate\View\View;

class LawyerDashboardController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    public function index(): View
    {
        $sessionLawyer = session('lawyer_user', session('user', []));
        $lawyer = array_merge([
            'lawyer_id'        => null,
            'role_name'        => 'Advokat',
            'full_name'        => 'Advokat KSP',
            'email'            => '',
            'specialization'   => '',
            'self_description' => '',
            'account_status'   => 'active',
            'photo_url'        => asset('images/lawyers/ketut.jpeg'),
            'photo_path'       => 'images/lawyers/ketut.jpeg',
        ], is_array($sessionLawyer) ? $sessionLawyer : []);

        if (empty($lawyer['photo_url'])) {
            $lawyer['photo_url'] = asset('images/lawyers/ketut.jpeg');
        }

        $overview = $this->api->getData('/lawyers/me/dashboard', [], true, []);
        if (!is_array($overview)) {
            $overview = [];
        }

        $metrics = is_array($overview['metrics'] ?? null) ? $overview['metrics'] : [];
        $activeCases = is_array($overview['active_cases'] ?? null) ? $overview['active_cases'] : [];
        $upcomingSchedules = is_array($overview['upcoming_schedules'] ?? null) ? $overview['upcoming_schedules'] : [];

        $activeCount = (int) ($metrics['active_cases_count'] ?? ($overview['active_cases_count'] ?? count($activeCases)));
        $completedCount = (int) ($metrics['completed_cases_count'] ?? 0) + (int) ($metrics['archived_cases_count'] ?? 0);
        $totalCount = (int) ($metrics['total_cases_count'] ?? ($activeCount + $completedCount));
        $upcomingCount = (int) ($metrics['upcoming_schedules_count'] ?? count($upcomingSchedules));

        $stats = [
            'total_cases'       => $totalCount,
            'in_progress'       => $activeCount,
            'waiting_documents' => $upcomingCount,
            'completed'         => $completedCount,
        ];

        return view('lawyer.index', compact(
            'lawyer',
            'stats',
            'activeCases',
            'upcomingSchedules'
        ));
    }
}
