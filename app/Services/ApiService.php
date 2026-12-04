<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Client for the external HRIS API.
 *
 * Security hotfix (2026-12): login() no longer writes anything to the
 * session. The previous version stored the user's plaintext password there
 * so the 5-minute API token could be "refreshed" by logging in again every
 * few minutes. Identity now lives in the Laravel session (see JwtMiddleware),
 * and the token is only used once, at login, to cache the profile photo
 * (see App\Support\EmployeePhoto).
 *
 * Ported from DTISV2's ApiService, which talks to the same HRIS API.
 */
class ApiService
{
    protected $client;

    /** Once the API rate-limits our (shared) source IP, stop sending login
     *  calls for this long so the lockout window can clear. A Retry-After
     *  header from the API overrides it. */
    protected const LOGIN_COOLDOWN_SECONDS = 30;

    /** Cache flag backing the login cooldown above. */
    protected const LOGIN_COOLDOWN_KEY = 'api.login_cooldown';

    public function __construct()
    {
        $this->client = new Client([
            'base_uri' => config('jwt.api.base_url'),
            'timeout' => config('jwt.api.timeout'),
        ]);
    }

    /**
     * Authenticate against the HRIS API.
     *
     * Transient failures (connection drops, timeouts, 5xx) are retried once.
     * Definitive answers are not: a 401 is a real credential rejection, and a
     * 429 means the API's login rate limit has been hit, so retrying only
     * extends the lockout. Because every user's login is proxied through this
     * server, all of them share one source IP against the API's per-IP limit,
     * so a single 429 starts a short app-wide cooldown.
     *
     * @return array{success: bool, data?: array, error?: string, message?: string, api_message?: string|null}
     */
    public function login($credentials, int $maxAttempts = 2): array
    {
        if (Cache::has(self::LOGIN_COOLDOWN_KEY)) {
            return [
                'success' => false,
                'error' => 'rate_limited',
                'message' => 'Too many login attempts. Please wait a moment and try again.',
            ];
        }

        $lastResult = [
            'success' => false,
            'error' => 'unexpected_error',
            'message' => 'An unexpected error occurred during authentication.',
        ];

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                // http_errors => false so 4xx/5xx come back as normal
                // responses and are classified explicitly below.
                $response = $this->client->post('auth/login', [
                    'json' => $credentials,
                    'http_errors' => false,
                ]);

                $statusCode = $response->getStatusCode();
                $body = json_decode($response->getBody()->getContents(), true);
                $apiMessage = self::normalizeApiMessage(is_array($body) ? ($body['message'] ?? null) : null);
                $bodyStatus = is_array($body) ? ($body['statusCode'] ?? null) : null;

                // Success needs both a token and the employee profile.
                if ($statusCode === 200 && isset($body['token'], $body['employee'])) {
                    return [
                        'success' => true,
                        'data' => $body,
                    ];
                }

                // Token but no employee profile: a response-shape problem on
                // the API side, not something a retry or the user can fix.
                if ($statusCode === 200 && isset($body['token'])) {
                    Log::error('HRIS login succeeded but returned no employee profile', [
                        'attempt' => $attempt,
                        'body_keys' => is_array($body) ? array_keys($body) : null,
                    ]);

                    return [
                        'success' => false,
                        'error' => 'api_error',
                        'message' => 'Your account signed in but no employee profile was returned. Please contact the PMIS administrator.',
                    ];
                }

                // 200 without a token (e.g. a business error in the body).
                if ($statusCode === 200) {
                    Log::warning('HRIS login returned 200 without a token', [
                        'attempt' => $attempt,
                        'body_status' => $bodyStatus,
                        'api_message' => $apiMessage,
                    ]);

                    return [
                        'success' => false,
                        'error' => 'api_error',
                        'message' => $apiMessage ?? 'Invalid credentials',
                        'api_message' => $apiMessage,
                    ];
                }

                // Real credential rejection: do not retry.
                if ($statusCode === 401) {
                    Log::warning('HRIS login rejected (401)', [
                        'attempt' => $attempt,
                        'api_message' => $apiMessage,
                    ]);

                    return [
                        'success' => false,
                        'error' => 'invalid_credentials',
                        'message' => $apiMessage ?? 'Invalid credentials',
                        'api_message' => $apiMessage,
                    ];
                }

                // Rate limited: never retry; start an app-wide cooldown.
                if ($statusCode === 429) {
                    $retryAfter = (int) $response->getHeaderLine('Retry-After');
                    $cooldown = $retryAfter > 0 ? $retryAfter : self::LOGIN_COOLDOWN_SECONDS;
                    Cache::put(self::LOGIN_COOLDOWN_KEY, true, now()->addSeconds($cooldown));

                    Log::warning('HRIS login rate limited (429)', [
                        'attempt' => $attempt,
                        'retry_after' => $retryAfter ?: null,
                        'cooldown_seconds' => $cooldown,
                    ]);

                    return [
                        'success' => false,
                        'error' => 'rate_limited',
                        'message' => 'Too many login attempts. Please wait a moment and try again.',
                    ];
                }

                // Other client errors won't succeed on retry either.
                if ($statusCode >= 400 && $statusCode < 500) {
                    Log::warning('HRIS login attempt failed', [
                        'attempt' => $attempt,
                        'status' => $statusCode,
                        'body_status' => $bodyStatus,
                        'api_message' => $apiMessage,
                    ]);

                    return [
                        'success' => false,
                        'error' => 'api_error',
                        'message' => $apiMessage ?? 'An unexpected error occurred during login.',
                        'api_message' => $apiMessage,
                    ];
                }

                // 5xx or anything unexpected: treat as transient and retry.
                $lastResult = [
                    'success' => false,
                    'error' => 'server_error',
                    'message' => 'The authentication server is currently unavailable. Please try again later.',
                ];

                Log::warning('HRIS login attempt failed', [
                    'attempt' => $attempt,
                    'status' => $statusCode,
                    'body_status' => $bodyStatus,
                ]);
            } catch (ConnectException $e) {
                // Connection refused / DNS / timeout.
                $lastResult = [
                    'success' => false,
                    'error' => 'connection_error',
                    'message' => 'Unable to connect to the authentication server.',
                ];

                Log::warning('HRIS login connection error', [
                    'attempt' => $attempt,
                    'message' => $e->getMessage(),
                ]);
            } catch (\Exception $e) {
                $lastResult = [
                    'success' => false,
                    'error' => 'unexpected_error',
                    'message' => 'An unexpected error occurred during authentication.',
                ];

                Log::warning('HRIS login unexpected error', [
                    'attempt' => $attempt,
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ]);
            }

            if ($attempt < $maxAttempts) {
                usleep(250000); // 250ms backoff before retrying
            }
        }

        return $lastResult;
    }

    /**
     * Reduce whatever the API put in `message` to a single display string.
     * Validation failures arrive as an array of messages, which would break a
     * Blade echo, so flatten them here once.
     */
    protected static function normalizeApiMessage($message): ?string
    {
        if (is_string($message)) {
            return trim($message) !== '' ? trim($message) : null;
        }

        if (is_array($message)) {
            $parts = array_filter(array_map(
                fn ($part) => is_scalar($part) ? trim((string) $part) : null,
                $message
            ));

            return $parts ? implode('. ', $parts) : null;
        }

        return is_scalar($message) ? (string) $message : null;
    }
}
