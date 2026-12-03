<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Local cache for employee profile photos.
 *
 * The HRIS token issued at login expires in about five minutes and is used
 * for nothing but fetching this image, so the copy is taken while the token
 * is fresh and then served from disk for the rest of the session. This
 * replaces the old behaviour of calling HRIS on every page render.
 *
 * Files are keyed by employee id, not by the bare filename, so two employees
 * whose photos share a filename never see each other's picture.
 *
 * Ported from DTISV2's App\Support\EmployeePhoto (same HRIS API).
 */
class EmployeePhoto
{
    /** Photo fetching must never hold up the user for long. */
    protected const FETCH_TIMEOUT_SECONDS = 5;

    /** Anything smaller than this is an error page, not an image. */
    protected const MIN_IMAGE_BYTES = 100;

    /**
     * Storage path for this employee's cached photo, or null when the
     * employee has no photo or it is an external URL we do not cache.
     */
    public static function path(array $employee): ?string
    {
        $photoUrl = $employee['photoUrl'] ?? null;

        if (!$photoUrl || filter_var($photoUrl, FILTER_VALIDATE_URL)) {
            return null;
        }

        $filename = basename(str_replace('\\', '/', $photoUrl));

        if ($filename === '' || $filename === '.' || $filename === '..') {
            return null;
        }

        $id = $employee['id'] ?? null;

        return 'photos/' . ($id !== null ? $id . '-' : '') . $filename;
    }

    /**
     * Public URL of the already-cached photo, or null if nothing is cached.
     * Never touches the network, so it is safe on every page render.
     */
    public static function cachedUrl(array $employee): ?string
    {
        $photoUrl = $employee['photoUrl'] ?? null;

        // An external URL is already directly usable.
        if ($photoUrl && filter_var($photoUrl, FILTER_VALIDATE_URL)) {
            return $photoUrl;
        }

        $path = self::path($employee);

        if ($path && Storage::disk('public')->exists($path)) {
            return asset('storage/' . $path);
        }

        // Photos cached by the previous PMIS build were stored under
        // photos/<filename> without the employee id.
        if ($photoUrl) {
            $legacy = 'photos/' . basename(str_replace('\\', '/', $photoUrl));
            if (Storage::disk('public')->exists($legacy)) {
                return asset('storage/' . $legacy);
            }
        }

        return null;
    }

    /**
     * Fetch and store the photo. Intended to run after the login response has
     * been sent; failures are logged and otherwise ignored, since the navbar
     * falls back to the default avatar.
     *
     * With $refresh = true an existing copy is replaced, so a photo changed in
     * HRIS shows up after the user's next login (PMIS previously re-fetched it
     * on every login as well).
     */
    public static function cache(array $employee, ?string $token, bool $refresh = false): void
    {
        $path = self::path($employee);

        if (!$path || !$token) {
            return;
        }

        if (!$refresh && Storage::disk('public')->exists($path)) {
            return;
        }

        try {
            $baseUrl = rtrim((string) config('jwt.api.base_url'), '/') . '/';

            $response = Http::withToken($token)
                ->timeout(self::FETCH_TIMEOUT_SECONDS)
                ->get($baseUrl . 'employee/image/' . urlencode($employee['photoUrl']));

            if ($response->successful() && strlen($response->body()) > self::MIN_IMAGE_BYTES) {
                Storage::disk('public')->put($path, $response->body());
            }
        } catch (\Exception $e) {
            Log::warning('Could not cache employee photo at login', [
                'employee_id' => $employee['id'] ?? null,
                'message' => $e->getMessage(),
            ]);
        }
    }
}
