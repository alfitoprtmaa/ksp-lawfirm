<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApiAuthenticated
{
    /**
     * Protect portal routes based on session JWT token and RBAC role.
     *
     * Usage: ->middleware('api.auth:CUSTOMER'), ->middleware('api.auth:LAWYER'), ->middleware('api.auth:ADMIN')
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $accessToken = $request->session()->get('access_token');
        $user = $request->session()->get('user');

        $normalizedAllowed = array_map(
            static fn (string $role): string => strtoupper(trim($role)),
            $roles
        );

        $loginRoute = $this->resolveLoginRoute($normalizedAllowed, $request);

        if (empty($accessToken) || !is_array($user) || empty($user['role'])) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Sesi Anda telah berakhir. Silakan login kembali.',
                ], 401);
            }

            return redirect()
                ->route($loginRoute)
                ->with('error', 'Silakan masuk terlebih dahulu untuk mengakses halaman ini.');
        }

        $userRole = strtoupper((string) ($user['role'] ?? ''));

        if (!empty($normalizedAllowed) && !in_array($userRole, $normalizedAllowed, true)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki hak akses untuk resource ini.',
                ], 403);
            }

            return redirect()
                ->route($loginRoute)
                ->with('error', 'Akun Anda tidak memiliki hak akses untuk portal tersebut.');
        }

        return $next($request);
    }

    /**
     * Determine the right portal login route for redirect.
     *
     * @param array<int, string> $allowedRoles
     */
    protected function resolveLoginRoute(array $allowedRoles, Request $request): string
    {
        if (in_array('ADMIN', $allowedRoles, true) || $request->is('admin*')) {
            return 'admin.login';
        }

        if (in_array('LAWYER', $allowedRoles, true) || $request->is('lawyer*')) {
            return 'lawyer.login';
        }

        return 'customer.login';
    }
}
