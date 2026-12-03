<?php

namespace App\Http\Controllers\Lawyer;

use App\Exceptions\LbhApiException;
use App\Http\Controllers\Controller;
use App\Services\LbhApiService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AkunController extends Controller
{
    public function __construct(protected LbhApiService $api)
    {
    }

    public function index(): View
    {
        $sessionLawyer = session('lawyer_user', session('user', []));
        $profile = $this->api->getData('/lawyers/me', [], true, []);

        if (is_array($profile) && !empty($profile)) {
            $photoUrl = $this->api->assetUrl($profile['photo_url'] ?? null, asset('images/lawyers/ketut.jpeg'));
            $specs = is_array($profile['specializations'] ?? null) ? $profile['specializations'] : [];

            $lawyer = array_merge(is_array($sessionLawyer) ? $sessionLawyer : [], [
                'lawyer_id'        => $profile['id'] ?? null,
                'role_name'        => $sessionLawyer['role_name'] ?? 'Advokat',
                'full_name'        => $profile['full_name'] ?? ($sessionLawyer['full_name'] ?? 'Advokat'),
                'email'            => $profile['user']['email'] ?? ($sessionLawyer['email'] ?? ''),
                'phone'            => $profile['phone_number'] ?? '',
                'phone_number'     => $profile['phone_number'] ?? '',
                'nia'              => $profile['nia'] ?? '',
                'region'           => $profile['region'] ?? '',
                'linkedin_url'     => $profile['linkedin_url'] ?? '',
                'specializations'  => $specs,
                'specialization'   => implode(', ', $specs),
                'self_description' => $profile['track_record'] ?? '',
                'account_status'   => ($profile['is_active'] ?? true) ? 'active' : 'inactive',
                'photo_url'        => $photoUrl,
                'photo_path'       => 'images/lawyers/ketut.jpeg',
            ]);

            session([
                'lawyer_user' => $lawyer,
                'user'        => array_merge(session('user', []), [
                    'full_name'    => $lawyer['full_name'],
                    'phone_number' => $lawyer['phone_number'],
                    'photo_url'    => $photoUrl,
                ]),
            ]);
        } else {
            $lawyer = array_merge([
                'lawyer_id'        => null,
                'role_name'        => 'Advokat',
                'full_name'        => 'Advokat KSP',
                'email'            => '',
                'phone'            => '',
                'region'           => '',
                'linkedin_url'     => '',
                'self_description' => '',
                'photo_url'        => asset('images/lawyers/ketut.jpeg'),
                'photo_path'       => 'images/lawyers/ketut.jpeg',
            ], is_array($sessionLawyer) ? $sessionLawyer : []);
        }

        return view('lawyer.akun.index', compact('lawyer'));
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'full_name'        => ['required', 'string', 'min:3', 'max:255'],
            'phone'            => ['nullable', 'string', 'min:8', 'max:30'],
            'region'           => ['nullable', 'string', 'max:150'],
            'self_description' => ['nullable', 'string', 'max:2000'],
            'linkedin_url'     => ['nullable', 'string', 'max:255'],
            'avatar'           => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'current_password' => ['nullable', 'string'],
            'new_password'     => ['nullable', 'string', 'min:8', 'required_with:current_password'],
        ], [
            'full_name.required'         => 'Nama lengkap wajib diisi.',
            'full_name.min'              => 'Nama lengkap minimal 3 karakter.',
            'phone.min'                  => 'Nomor telepon minimal 8 karakter.',
            'avatar.max'                 => 'Ukuran foto maksimal 2 MB.',
            'new_password.min'           => 'Sandi baru minimal 8 karakter.',
            'new_password.required_with' => 'Masukkan sandi baru jika ingin mengubah sandi.',
        ]);

        try {
            $profilePayload = array_filter([
                'full_name'    => $validated['full_name'],
                'phone_number' => $validated['phone'] ?? null,
                'region'       => $validated['region'] ?? null,
                'track_record' => $validated['self_description'] ?? null,
                'linkedin_url' => $validated['linkedin_url'] ?? null,
            ], static fn ($v) => $v !== null && $v !== '');

            $this->api->patch('/lawyers/me', $profilePayload);

            $newPhotoUrl = session('lawyer_user.photo_url');
            if ($request->hasFile('avatar')) {
                $avatarRes = $this->api->upload(
                    'POST',
                    '/lawyers/me/avatar',
                    [],
                    ['photo' => $request->file('avatar')]
                );
                $newPhotoUrl = $this->api->assetUrl($avatarRes['data']['photo_url'] ?? null, $newPhotoUrl);
            }

            if (!empty($validated['current_password']) && !empty($validated['new_password'])) {
                $this->api->put('/lawyers/me/password', [
                    'current_password' => $validated['current_password'],
                    'new_password'     => $validated['new_password'],
                    'confirm_password' => $request->input('confirm_password', $validated['new_password']),
                ]);
            }

            session([
                'lawyer_user' => array_merge(session('lawyer_user', []), [
                    'full_name'        => $validated['full_name'],
                    'phone'            => $validated['phone'] ?? session('lawyer_user.phone'),
                    'phone_number'     => $validated['phone'] ?? session('lawyer_user.phone_number'),
                    'region'           => $validated['region'] ?? session('lawyer_user.region'),
                    'self_description' => $validated['self_description'] ?? session('lawyer_user.self_description'),
                    'linkedin_url'     => $validated['linkedin_url'] ?? session('lawyer_user.linkedin_url'),
                    'photo_url'        => $newPhotoUrl,
                ]),
                'user' => array_merge(session('user', []), [
                    'full_name' => $validated['full_name'],
                    'photo_url' => $newPhotoUrl,
                ]),
            ]);

            return redirect()
                ->route('lawyer.akun.index')
                ->with('success', 'Perubahan pengaturan akun berhasil disimpan.');
        } catch (LbhApiException $e) {
            return back()
                ->withInput($request->except(['current_password', 'new_password', 'confirm_password']))
                ->withErrors($e->toValidationErrors([
                    'phone_number' => 'phone',
                    'track_record' => 'self_description',
                ]))
                ->with('error', $e->friendlyMessage());
        }
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password'     => ['required', 'string', 'min:8'],
            'confirm_password' => ['required', 'same:new_password'],
        ]);

        try {
            $response = $this->api->put('/lawyers/me/password', $validated);
            return redirect()
                ->route('lawyer.akun.index')
                ->with('success', $response['message'] ?? 'Kata sandi berhasil diperbarui.');
        } catch (LbhApiException $e) {
            return back()
                ->withErrors($e->toValidationErrors())
                ->with('error', $e->friendlyMessage());
        }
    }

    public function deleteAvatar(): RedirectResponse
    {
        try {
            $response = $this->api->delete('/lawyers/me/avatar');
            $fallback = asset('images/lawyers/ketut.jpeg');
            session([
                'lawyer_user' => array_merge(session('lawyer_user', []), ['photo_url' => $fallback]),
                'user'        => array_merge(session('user', []), ['photo_url' => null]),
            ]);

            return redirect()
                ->route('lawyer.akun.index')
                ->with('success', $response['message'] ?? 'Foto profil berhasil dihapus.');
        } catch (LbhApiException $e) {
            return back()->with('error', $e->friendlyMessage());
        }
    }
}
