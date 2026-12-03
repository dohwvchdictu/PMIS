<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class JwtMiddleware
{
    /**
     * Guard the authenticated area.
     *
     * Security hotfix (2026-12): identity lives in the Laravel session
     * (SESSION_LIFETIME idle timeout plus the SESSION_ABSOLUTE_LIFETIME
     * ceiling), not in the 5-minute HRIS token. The token used to be
     * "refreshed" every 4 minutes by logging in to HRIS again with the user's
     * password, which therefore had to be kept in plain text in the session.
     * The password is no longer stored anywhere, and the token is only used
     * once at login to cache the profile photo.
     *
     * Approach ported from DTISV2's JwtMiddleware (same HRIS API).
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();

        // Sessions created before this hotfix still carry the plaintext
        // password. Drop it on the first request after the deploy.
        if ($session->has('login_credentials')) {
            $session->forget('login_credentials');
        }

        if (!Auth::check()) {
            $session->forget(['jwt_token', 'token_created_at']);
            return redirect()->route('login')->with('error', 'Please login to continue.');
        }

        if (!$session->get('jwt_token')) {
            return $this->endSession($request, 'Session expired. Please login again.');
        }

        if ($response = $this->enforceAbsoluteLifetime($request)) {
            return $response;
        }

        return $next($request);
    }

    /**
     * SESSION_LIFETIME is an idle timeout that resets on every request, so a
     * user who is active every day would never be signed out. This applies a
     * hard ceiling measured from the moment of login.
     */
    protected function enforceAbsoluteLifetime(Request $request): ?Response
    {
        $minutes = (int) config('session.absolute_lifetime', 0);

        if ($minutes <= 0) {
            return null;
        }

        $createdAt = (int) $request->session()->get('token_created_at', 0);

        // A session without a login timestamp: stamp it now rather than
        // signing everybody out the moment this deploys.
        if ($createdAt <= 0) {
            $request->session()->put('token_created_at', time());
            return null;
        }

        if ((time() - $createdAt) < ($minutes * 60)) {
            return null;
        }

        Log::info('Session reached its absolute lifetime', [
            'user_id' => Auth::id(),
            'age_minutes' => (int) ((time() - $createdAt) / 60),
        ]);

        return $this->endSession($request, 'Your session has expired. Please sign in again.');
    }

    /**
     * Log out, tear the session down and send the user back to the login page
     * with an explanation. The message is flashed after invalidate(), which
     * wipes everything already in the session.
     */
    protected function endSession(Request $request, string $message): Response
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->flash('error', $message);

        return redirect()->route('login');
    }
}
