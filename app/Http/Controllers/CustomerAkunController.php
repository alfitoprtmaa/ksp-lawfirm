<?php

namespace App\Http\Controllers;

use App\Exceptions\LbhApiException;
use App\Services\LbhApiService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CustomerAkunController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    public function index(): View
    {
        $sessionCustomer = session('customer_user', session('user', []));
        $profile = $this->api->getData('/customers/me', [], true, []);

        if (is_array($profile) && !empty($profile)) {
            $email = $profile['user']['email'] ?? ($sessionCustomer['email'] ?? '');
            $photoUrl = $this->api->assetUrl($profile['photo_url'] ?? null);

            $customer = array_merge($sessionCustomer, [
                'customer_id'  => $profile['id'] ?? ($sessionCustomer['customer_id'] ?? null),
                'full_name'    => $profile['full_name'] ?? ($sessionCustomer['full_name'] ?? 'Klien'),
                'email'        => $email,
                'phone_number' => $profile['phone_number'] ?? '',
                'address'      => $profile['address'] ?? '',
                'nik_masked'   => $profile['nik_masked'] ?? '',
                'photo_url'    => $photoUrl,
            ]);

            session([
                'customer_user' => $customer,
                'user'          => array_merge(session('user', []), [
                    'full_name'    => $customer['full_name'],
                    'phone_number' => $customer['phone_number'],
                    'address'      => $customer['address'],
                    'photo_url'    => $photoUrl,
                ]),
            ]);
        } else {
            $customer = $sessionCustomer;
            $photoUrl = $customer['photo_url'] ?? null;
        }

        $latestBookingPhone = $customer['phone_number'] ?? ($customer['phone'] ?? '');
        $avatarUrl = $photoUrl;

        return view('customer.akun.index', compact(
            'customer',
            'latestBookingPhone',
            'avatarUrl'
        ));
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'full_name' => ['required', 'string', 'min:2', 'max:150'],
            'phone'     => ['nullable', 'string', 'max:20'],
            'address'   => ['nullable', 'string', 'max:500'],
            'nik'       => ['nullable', 'digits:16'],
        ], [
            'full_name.required' => 'Nama lengkap wajib diisi.',
            'full_name.min'      => 'Nama lengkap minimal 2 karakter.',
            'nik.digits'         => 'NIK harus tepat 16 digit angka.',
        ]);

        $payload = array_filter([
            'full_name'    => $validated['full_name'],
            'phone_number' => $validated['phone'] ?? null,
            'address'      => $validated['address'] ?? null,
            'nik'          => $validated['nik'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '');

        try {
            $response = $this->api->patch('/customers/me', $payload);
            $updated = $response['data'] ?? [];

            $customer = array_merge(session('customer_user', []), [
                'full_name'    => $updated['full_name'] ?? $validated['full_name'],
                'phone_number' => $updated['phone_number'] ?? ($validated['phone'] ?? ''),
                'address'      => $updated['address'] ?? ($validated['address'] ?? ''),
            ]);

            session([
                'customer_user' => $customer,
                'user'          => array_merge(session('user', []), [
                    'full_name'    => $customer['full_name'],
                    'phone_number' => $customer['phone_number'],
                    'address'      => $customer['address'],
                ]),
            ]);

            return back()->with('success_profile', $response['message'] ?? 'Informasi pribadi berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()
                ->withInput()
                ->withErrors($e->toValidationErrors(['phone_number' => 'phone']))
                ->with('error_profile', $e->friendlyMessage());
        }
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password'         => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'current_password.required' => 'Kata sandi saat ini wajib diisi.',
            'password.required'         => 'Kata sandi baru wajib diisi.',
            'password.min'              => 'Kata sandi baru minimal 8 karakter.',
            'password.confirmed'        => 'Konfirmasi kata sandi baru tidak cocok.',
        ]);

        try {
            $response = $this->api->put('/customers/me/password', [
                'current_password' => $validated['current_password'],
                'new_password'     => $validated['password'],
                'confirm_password' => $request->input('password_confirmation', $validated['password']),
            ]);

            return back()->with('success_password', $response['message'] ?? 'Kata sandi berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()
                ->withErrors($e->toValidationErrors([
                    'new_password'     => 'password',
                    'confirm_password' => 'password_confirmation',
                ]))
                ->with('error_password', $e->friendlyMessage());
        }
    }

    public function updateAvatar(Request $request): RedirectResponse
    {
        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ], [
            'avatar.required' => 'Pilih foto profil terlebih dahulu.',
            'avatar.image'    => 'Berkas harus berupa gambar.',
            'avatar.mimes'    => 'Format gambar harus JPG, JPEG, PNG, atau WEBP.',
            'avatar.max'      => 'Ukuran foto maksimal 2 MB.',
        ]);

        try {
            $response = $this->api->upload(
                'POST',
                '/customers/me/avatar',
                [],
                ['photo' => $request->file('avatar')]
            );

            $photoUrl = $this->api->assetUrl($response['data']['photo_url'] ?? null);
            session([
                'customer_user' => array_merge(session('customer_user', []), ['photo_url' => $photoUrl]),
                'user'          => array_merge(session('user', []), ['photo_url' => $photoUrl]),
            ]);

            return back()->with('success_profile', $response['message'] ?? 'Foto profil berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()->with('error_profile', $e->friendlyMessage());
        }
    }

    public function deleteAvatar(): RedirectResponse
    {
        try {
            $response = $this->api->delete('/customers/me/avatar');

            session([
                'customer_user' => array_merge(session('customer_user', []), ['photo_url' => null]),
                'user'          => array_merge(session('user', []), ['photo_url' => null]),
            ]);

            return back()->with('success_profile', $response['message'] ?? 'Foto profil berhasil dihapus.');
        } catch (LbhApiException $e) {
            return back()->with('error_profile', $e->friendlyMessage());
        }
    }
}
