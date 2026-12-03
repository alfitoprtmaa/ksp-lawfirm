<?php

namespace App\Services;

use App\Exceptions\LbhApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class LbhApiService
{
    protected string $baseUrl;
    protected int $timeout;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.backend_api.url', 'http://localhost:5000/api/v1'), '/');
        $this->timeout = (int) config('services.backend_api.timeout', 30);
    }

    /**
     * Base API URL (e.g. http://localhost:5000/api/v1).
     */
    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * Base origin URL for serving static uploaded files (e.g. http://localhost:5000).
     */
    public function assetBaseUrl(): string
    {
        return preg_replace('#/api/v\d+$#i', '', $this->baseUrl) ?: $this->baseUrl;
    }

    /**
     * Resolve a relative /uploads/... backend path into an absolute URL.
     */
    public function assetUrl(?string $path, ?string $fallback = null): ?string
    {
        if (empty($path)) {
            return $fallback;
        }

        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        return rtrim($this->assetBaseUrl(), '/') . '/' . ltrim($path, '/');
    }

    /**
     * Build a base PendingRequest with optional Bearer token from session.
     */
    protected function buildClient(bool $withAuth = true, ?string $overrideToken = null): PendingRequest
    {
        $token = $overrideToken ?? ($withAuth ? Session::get('access_token') : null);

        $client = Http::baseUrl($this->baseUrl)
            ->timeout($this->timeout)
            ->acceptJson();

        if (!empty($token)) {
            $client = $client->withToken((string) $token);
        }

        return $client;
    }

    /**
     * Execute a JSON/standard HTTP request with automatic HTTP 401 refresh-token retry.
     */
    public function request(
        string $method,
        string $endpoint,
        array $payload = [],
        bool $withAuth = true,
        ?string $token = null
    ): array {
        $method = strtoupper($method);
        $endpoint = '/' . ltrim($endpoint, '/');

        $send = function (?string $activeToken) use ($method, $endpoint, $payload, $withAuth): Response {
            $client = $this->buildClient($withAuth, $activeToken);

            return match ($method) {
                'GET' => $client->get($endpoint, $payload),
                'POST' => $client->post($endpoint, $payload),
                'PUT' => $client->put($endpoint, $payload),
                'PATCH' => $client->patch($endpoint, $payload),
                'DELETE' => empty($payload) ? $client->delete($endpoint) : $client->delete($endpoint, $payload),
                default => $client->send($method, $endpoint, ['json' => $payload]),
            };
        };

        $response = $this->executeWithAutoRefresh($send, $endpoint, $withAuth, $token);

        return $this->parseJsonResponse($response);
    }

    public function get(string $endpoint, array $query = [], bool $withAuth = true, ?string $token = null): array
    {
        return $this->request('GET', $endpoint, $query, $withAuth, $token);
    }

    /**
     * Safe GET helper that returns the `data` key or a fallback value on error.
     */
    public function getData(string $endpoint, array $query = [], bool $withAuth = true, mixed $default = []): mixed
    {
        try {
            $response = $this->get($endpoint, $query, $withAuth);
            return $response['data'] ?? $default;
        } catch (LbhApiException $e) {
            Log::warning('LBH API GET failed', [
                'endpoint' => $endpoint,
                'status' => $e->statusCode,
                'message' => $e->getMessage(),
            ]);
            return $default;
        }
    }

    public function post(string $endpoint, array $data = [], bool $withAuth = true, ?string $token = null): array
    {
        return $this->request('POST', $endpoint, $data, $withAuth, $token);
    }

    public function put(string $endpoint, array $data = [], bool $withAuth = true, ?string $token = null): array
    {
        return $this->request('PUT', $endpoint, $data, $withAuth, $token);
    }

    public function patch(string $endpoint, array $data = [], bool $withAuth = true, ?string $token = null): array
    {
        return $this->request('PATCH', $endpoint, $data, $withAuth, $token);
    }

    public function delete(string $endpoint, array $data = [], bool $withAuth = true, ?string $token = null): array
    {
        return $this->request('DELETE', $endpoint, $data, $withAuth, $token);
    }

    /**
     * Send a multipart/form-data request (POST, PUT, PATCH) with files & fields.
     *
     * Supports single UploadedFile values and arrays of UploadedFile values
     * (repeated field name for Express/Multer upload.array()).
     *
     * @param array<string, mixed> $fields
     * @param array<string, UploadedFile|array<int, UploadedFile>|null> $files
     */
    public function upload(
        string $method,
        string $endpoint,
        array $fields = [],
        array $files = [],
        bool $withAuth = true,
        ?string $token = null
    ): array {
        $method = strtoupper($method);
        $endpoint = '/' . ltrim($endpoint, '/');

        $hasAnyFile = false;
        foreach ($files as $fileItem) {
            if ($fileItem instanceof UploadedFile) {
                $hasAnyFile = true;
                break;
            }
            if (is_array($fileItem)) {
                foreach ($fileItem as $subFile) {
                    if ($subFile instanceof UploadedFile) {
                        $hasAnyFile = true;
                        break 2;
                    }
                }
            }
        }

        // If no files are attached, send as standard JSON to preserve types (booleans, arrays, ints)
        if (!$hasAnyFile) {
            return $this->request($method, $endpoint, $fields, $withAuth, $token);
        }

        $send = function (?string $activeToken) use ($method, $endpoint, $fields, $files, $withAuth): Response {
            $client = $this->buildClient($withAuth, $activeToken)->asMultipart();

            foreach ($fields as $key => $value) {
                if ($value === null) {
                    continue;
                }
                if (is_bool($value)) {
                    $client->attach((string) $key, $value ? 'true' : 'false');
                } elseif (is_array($value)) {
                    foreach (array_values($value) as $idx => $item) {
                        if ($item !== null) {
                            $client->attach("{$key}[{$idx}]", (string) $item);
                        }
                    }
                } else {
                    $client->attach((string) $key, (string) $value);
                }
            }

            foreach ($files as $fieldName => $fileItem) {
                if ($fileItem instanceof UploadedFile && $fileItem->isValid()) {
                    $contents = file_get_contents($fileItem->getRealPath());
                    $client->attach(
                        (string) $fieldName,
                        $contents !== false ? $contents : '',
                        $fileItem->getClientOriginalName()
                    );
                } elseif (is_array($fileItem)) {
                    foreach ($fileItem as $subFile) {
                        if ($subFile instanceof UploadedFile && $subFile->isValid()) {
                            $contents = file_get_contents($subFile->getRealPath());
                            $client->attach(
                                (string) $fieldName,
                                $contents !== false ? $contents : '',
                                $subFile->getClientOriginalName()
                            );
                        }
                    }
                }
            }

            return $client->send($method, $endpoint);
        };

        $response = $this->executeWithAutoRefresh($send, $endpoint, $withAuth, $token);

        return $this->parseJsonResponse($response);
    }

    /**
     * Download a protected file (binary stream or redirect) with Bearer Token & auto-refresh.
     */
    public function download(
        string $endpoint,
        array $query = [],
        bool $withAuth = true,
        ?string $token = null
    ): Response {
        $endpoint = '/' . ltrim($endpoint, '/');

        $send = function (?string $activeToken) use ($endpoint, $query, $withAuth): Response {
            $client = $this->buildClient($withAuth, $activeToken)
                ->withOptions(['allow_redirects' => false]);

            return $client->get($endpoint, $query);
        };

        return $this->executeWithAutoRefresh($send, $endpoint, $withAuth, $token);
    }

    /**
     * Convert a protected download API call directly into a Laravel HTTP response
     * (handles both 302 external redirects and binary file downloads).
     */
    public function proxyDownload(
        string $endpoint,
        ?string $fallbackFilename = 'document.pdf',
        bool $inline = false,
        bool $withAuth = true
    ): SymfonyResponse|RedirectResponse {
        $response = $this->download($endpoint, [], $withAuth);

        if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
            $location = $response->header('Location');
            if (!empty($location)) {
                return redirect()->away($location);
            }
        }

        if ($response->failed()) {
            $this->parseJsonResponse($response);
        }

        $contentType = $response->header('Content-Type') ?: 'application/octet-stream';
        $disposition = $response->header('Content-Disposition');

        if (empty($disposition)) {
            $mode = $inline ? 'inline' : 'attachment';
            $disposition = $mode . '; filename="' . addslashes($fallbackFilename ?: 'document.pdf') . '"';
        } elseif ($inline && str_starts_with(strtolower($disposition), 'attachment')) {
            $disposition = preg_replace('/^attachment/i', 'inline', $disposition) ?: $disposition;
        }

        return response($response->body(), 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => $disposition,
        ]);
    }

    /**
     * Execute request callback and automatically refresh JWT token once on HTTP 401.
     */
    protected function executeWithAutoRefresh(
        callable $send,
        string $endpoint,
        bool $withAuth,
        ?string $overrideToken
    ): Response {
        try {
            $response = $send($overrideToken);
        } catch (ConnectionException $e) {
            throw new LbhApiException(
                'Tidak dapat terhubung ke server Backend API. Pastikan layanan API sedang berjalan.',
                503,
                [],
                null,
                $e
            );
        }

        $isAuthEndpoint = in_array($endpoint, ['/auth/login', '/auth/register', '/auth/refresh', '/auth/refresh-token'], true);

        if (
            $response->status() === 401
            && $withAuth
            && $overrideToken === null
            && !$isAuthEndpoint
            && Session::has('refresh_token')
        ) {
            $newAccessToken = $this->attemptTokenRefresh();

            if ($newAccessToken !== null) {
                try {
                    $response = $send($newAccessToken);
                } catch (ConnectionException $e) {
                    throw new LbhApiException(
                        'Tidak dapat terhubung ke server Backend API saat memperbarui sesi.',
                        503,
                        [],
                        null,
                        $e
                    );
                }
            }
        }

        return $response;
    }

    /**
     * Refresh JWT access & refresh tokens via POST /auth/refresh.
     */
    public function attemptTokenRefresh(): ?string
    {
        $refreshToken = Session::get('refresh_token');
        if (empty($refreshToken)) {
            return null;
        }

        try {
            $refreshResponse = Http::baseUrl($this->baseUrl)
                ->timeout($this->timeout)
                ->acceptJson()
                ->post('/auth/refresh', [
                    'refresh_token' => $refreshToken,
                ]);

            if ($refreshResponse->successful()) {
                $body = $refreshResponse->json();
                $data = is_array($body) ? ($body['data'] ?? []) : [];

                $newAccess = $data['access_token'] ?? ($data['tokens']['access_token'] ?? null);
                $newRefresh = $data['refresh_token'] ?? ($data['tokens']['refresh_token'] ?? null);

                if (!empty($newAccess)) {
                    Session::put('access_token', $newAccess);
                    if (!empty($newRefresh)) {
                        Session::put('refresh_token', $newRefresh);
                    }
                    return (string) $newAccess;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('LBH API token refresh exception', ['error' => $e->getMessage()]);
        }

        $this->clearAuthSession();
        return null;
    }

    /**
     * Store authenticated user session consistently across all portals.
     */
    public function storeAuthSession(array $user, array $tokens, ?array $meProfile = null): array
    {
        $role = strtoupper((string) ($user['role'] ?? ''));

        $profile = $meProfile['profile'] ?? ($user['profile'] ?? []);
        if (!is_array($profile)) {
            $profile = [];
        }

        $fullName = $user['full_name']
            ?? ($profile['full_name'] ?? 'Pengguna');

        $photoUrl = $this->assetUrl($profile['photo_url'] ?? ($user['photo_url'] ?? null));

        $mergedUser = array_merge($user, [
            'role' => $role,
            'full_name' => $fullName,
            'profile_id' => $user['profile_id'] ?? ($profile['id'] ?? null),
            'phone_number' => $profile['phone_number'] ?? ($user['phone_number'] ?? null),
            'phone' => $profile['phone_number'] ?? ($user['phone_number'] ?? null),
            'address' => $profile['address'] ?? ($user['address'] ?? null),
            'nik_masked' => $profile['nik_masked'] ?? ($user['nik_masked'] ?? null),
            'nia' => $profile['nia'] ?? ($user['nia'] ?? null),
            'specializations' => $profile['specializations'] ?? ($user['specializations'] ?? []),
            'region' => $profile['region'] ?? ($user['region'] ?? null),
            'track_record' => $profile['track_record'] ?? ($user['track_record'] ?? null),
            'linkedin_url' => $profile['linkedin_url'] ?? ($user['linkedin_url'] ?? null),
            'photo_url' => $photoUrl,
            'raw_photo_url' => $profile['photo_url'] ?? ($user['photo_url'] ?? null),
            'created_at' => $meProfile['created_at'] ?? ($user['created_at'] ?? now()->toIso8601String()),
            'custom_role' => $meProfile['custom_role'] ?? ($user['custom_role'] ?? null),
            'profile' => $profile,
        ]);

        // Clear any stale portal keys from other roles
        Session::forget(['customer_user', 'lawyer_user', 'admin_user']);

        Session::put('access_token', $tokens['access_token'] ?? null);
        Session::put('refresh_token', $tokens['refresh_token'] ?? null);
        Session::put('user', $mergedUser);

        if ($role === 'CUSTOMER') {
            Session::put('customer_user', array_merge($mergedUser, [
                'customer_id' => $mergedUser['profile_id'] ?? $mergedUser['id'] ?? null,
                'account_status' => 'active',
            ]));
        } elseif ($role === 'LAWYER') {
            $specs = is_array($mergedUser['specializations']) ? $mergedUser['specializations'] : [];
            Session::put('lawyer_user', array_merge($mergedUser, [
                'lawyer_id' => $mergedUser['profile_id'] ?? $mergedUser['id'] ?? null,
                'role_name' => $mergedUser['custom_role']['role_name'] ?? 'Advokat',
                'specialization' => implode(', ', $specs),
                'self_description' => $mergedUser['track_record'] ?? '',
                'account_status' => 'active',
            ]));
        } elseif ($role === 'ADMIN') {
            Session::put('admin_user', array_merge($mergedUser, [
                'admin_id' => $mergedUser['profile_id'] ?? $mergedUser['id'] ?? null,
                'role_name' => $mergedUser['custom_role']['role_name'] ?? 'Administrator',
                'account_status' => 'active',
            ]));
        }

        return $mergedUser;
    }

    /**
     * Clear all authentication session keys.
     */
    public function clearAuthSession(): void
    {
        Session::forget([
            'access_token',
            'refresh_token',
            'user',
            'customer_user',
            'lawyer_user',
            'admin_user',
        ]);
    }

    /**
     * Parse API JSON response or throw LbhApiException on non-2xx.
     */
    protected function parseJsonResponse(Response $response): array
    {
        $body = $response->json();
        if (!is_array($body)) {
            $body = [];
        }

        if ($response->failed()) {
            $message = (string) ($body['message'] ?? 'Permintaan ke server gagal diproses.');
            $details = [];

            if (!empty($body['details']) && is_array($body['details'])) {
                $details = $body['details'];
            } elseif (!empty($body['errors']) && is_array($body['errors'])) {
                $details = $body['errors'];
            }

            if ($response->status() === 401) {
                $this->clearAuthSession();
            }

            throw new LbhApiException($message, $response->status(), $details, $body);
        }

        return $body;
    }
}
