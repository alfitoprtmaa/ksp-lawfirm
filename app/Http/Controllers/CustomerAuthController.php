<?php

namespace App\Http\Controllers;

use App\Exceptions\LbhApiException;
use App\Services\LbhApiService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerAuthController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    public function showLoginForm(): View|RedirectResponse
    {
        if (session('access_token') && strtoupper((string) session('user.role')) === 'CUSTOMER') {
            return redirect()->route('customer.index');
        }

        return view('customer.login.login');
    }

    public function showSignInForm(): View|RedirectResponse
    {
        if (session('access_token') && strtoupper((string) session('user.role')) === 'CUSTOMER') {
            return redirect()->route('customer.index');
        }

        return view('customer.login.signin');
    }

    public function showSignUpForm(): View|RedirectResponse
    {
        if (session('access_token') && strtoupper((string) session('user.role')) === 'CUSTOMER') {
            return redirect()->route('customer.index');
        }

        return view('customer.login.signup');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email'    => ['required', 'email'],
            'password' => ['required', 'string'],
        ], [
            'email.required'    => 'Email wajib diisi.',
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

            if (strtoupper((string) ($user['role'] ?? '')) !== 'CUSTOMER') {
                return back()
                    ->withInput($request->only('email'))
                    ->with('error', 'Akun yang Anda gunakan bukan akun Klien (Customer).');
            }

            $meProfile = null;
            if (!empty($tokens['access_token'])) {
                try {
                    $meResponse = $this->api->get('/auth/me', [], true, (string) $tokens['access_token']);
                    $meProfile = $meResponse['data'] ?? null;
                } catch (\Throwable) {
                    // Fallback to login payload if /auth/me fails transiently
                }
            }

            $this->api->storeAuthSession($user, $tokens, is_array($meProfile) ? $meProfile : null);
            $request->session()->regenerate();

            return redirect()->route('customer.index');
        } catch (LbhApiException $e) {
            return back()
                ->withInput($request->only('email'))
                ->with('error', $e->friendlyMessage());
        }
    }

    public function register(Request $request): RedirectResponse
    {
        $fullName = trim((string) ($request->input('full_name') ?? $request->input('nama_lengkap') ?? ''));
        $phone = trim((string) ($request->input('phone_number') ?? $request->input('no_hp') ?? ''));
        $address = trim((string) ($request->input('address') ?? $request->input('alamat') ?? ''));
        $nik = trim((string) ($request->input('nik') ?? ''));

        $request->merge([
            'full_name'    => $fullName,
            'phone_number' => $phone !== '' ? $phone : null,
            'address'      => $address !== '' ? $address : null,
            'nik'          => $nik !== '' ? $nik : null,
        ]);

        $validated = $request->validate([
            'full_name'    => ['required', 'string', 'min:3', 'max:150'],
            'email'        => ['required', 'email', 'max:150'],
            'password'     => ['required', 'string', 'min:8'],
            'phone_number' => ['nullable', 'string', 'max:25'],
            'nik'          => ['nullable', 'digits:16'],
            'address'      => ['nullable', 'string', 'max:500'],
        ], [
            'full_name.required' => 'Nama lengkap wajib diisi.',
            'full_name.min'      => 'Nama lengkap minimal 3 karakter.',
            'email.required'     => 'Email wajib diisi.',
            'email.email'        => 'Format email tidak valid.',
            'password.required'  => 'Kata sandi wajib diisi.',
            'password.min'       => 'Kata sandi minimal 8 karakter.',
            'nik.digits'         => 'NIK harus tepat 16 digit angka.',
        ]);

        $payload = array_filter([
            'email'        => $validated['email'],
            'password'     => $validated['password'],
            'full_name'    => $validated['full_name'],
            'phone_number' => $validated['phone_number'] ?? null,
            'nik'          => $validated['nik'] ?? null,
            'address'      => $validated['address'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '');

        try {
            $response = $this->api->post('/auth/register', $payload, false);

            $data = $response['data'] ?? [];
            $user = $data['user'] ?? [];
            $tokens = $data['tokens'] ?? [];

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

            return redirect()
                ->route('customer.index')
                ->with('success', 'Registrasi berhasil! Selamat datang di Portal Klien.');
        } catch (LbhApiException $e) {
            $errors = $e->toValidationErrors([
                'full_name'    => 'nama_lengkap',
                'phone_number' => 'no_hp',
                'address'      => 'alamat',
            ]);

            return back()
                ->withInput($request->except('password'))
                ->withErrors($errors)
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
            // Always proceed with local logout even if token expired
        }

        $this->api->clearAuthSession();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()
            ->route('customer.login')
            ->with('success', 'Anda telah keluar dari Portal Klien.');
    }
}
