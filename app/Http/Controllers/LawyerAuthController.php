<?php

namespace App\Http\Controllers;

use App\Exceptions\LbhApiException;
use App\Services\LbhApiService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LawyerAuthController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    public function showLoginForm(): View|RedirectResponse
    {
        if (session('access_token') && strtoupper((string) session('user.role')) === 'LAWYER') {
            return redirect()->route('lawyer.index');
        }

        return view('lawyer.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email'    => ['required', 'email'],
            'password' => ['required', 'string'],
        ], [
            'email.required'    => 'Email advokat wajib diisi.',
            'email.email'       => 'Format email tidak valid.',
            'password.required' => 'Kata sandi wajib diisi.',
        ]);

        try {
            $response = $this->api->post('/auth/login', [
                'email'    => $credentials['email'],
                'password' => $credentials['password'],
            ], false);

            $data = $response['data'] ?? [];
            $user = $data['user'] ?? [];
            $tokens = $data['tokens'] ?? [];

            if (strtoupper((string) ($user['role'] ?? '')) !== 'LAWYER') {
                return back()
                    ->withInput($request->only('email'))
                    ->with('error', 'Akun ini tidak memiliki hak akses Portal Advokat.');
            }

            $meProfile = null;
            if (!empty($tokens['access_token'])) {
                try {
                    $meResponse = $this->api->get('/auth/me', [], true, (string) $tokens['access_token']);
                    $meProfile = $meResponse['data'] ?? null;
                } catch (\Throwable) {
                }
            }

            $this->api->storeAuthSession($user, $tokens, is_array($meProfile) ? $meProfile : null);
            $request->session()->regenerate();

            return redirect()->route('lawyer.index');
        } catch (LbhApiException $e) {
            return back()
                ->withInput($request->only('email'))
                ->with('error', $e->friendlyMessage());
        }
    }

    public function logout(Request $request): RedirectResponse
    {
        try {
            if ($request->session()->has('access_token')) {
                $this->api->post('/auth/logout', []);
            }
        } catch (\Throwable) {
            // Proceed with local logout regardless of remote token state
        }

        $this->api->clearAuthSession();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()
            ->route('lawyer.login')
            ->with('success', 'Anda telah keluar dari Portal Advokat.');
    }
}
