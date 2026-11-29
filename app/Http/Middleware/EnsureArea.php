<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps each audience in its own area of the web app, re-checked on every
 * request (a user deactivated mid-session loses access immediately):
 * - area:staff  operations team (/app)
 * - area:portal school users with at least one school (/portal)
 * Wrong area redirects to the user's own home instead of a bare 403.
 */
class EnsureArea
{
    public function handle(Request $request, Closure $next, string $area): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->is_active || $user->roles()->doesntExist()) {
            auth()->guard('web')->logout();
            $request->session()->invalidate();

            return redirect()->route('login');
        }

        $isSchool = $user->isSchoolScoped();

        if ($area === 'portal' && $isSchool) {
            abort_unless($user->schools()->exists(), 403, 'Nenhuma escola vinculada a este usuário.');

            return $next($request);
        }

        if ($area === 'staff' && ! $isSchool) {
            return $next($request);
        }

        return redirect()->route($isSchool ? 'portal.dashboard' : 'app.dashboard');
    }
}
