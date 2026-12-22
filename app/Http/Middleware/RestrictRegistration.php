<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Models\WorkspaceInvitation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies REGISTRATION_MODE to the sign-up page and its form submission:
 *
 *   open    anyone can register (the default)
 *   invite  only people holding a valid invitation link can register
 *   closed  nobody can register
 *
 * An install without any user can always create its first account, so nobody gets locked out.
 * Unknown values behave like "invite" (fail closed).
 */
class RestrictRegistration
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('register')) {
            return $next($request);
        }

        $mode = config('gateway.registration');

        if ($mode === 'open' || ! User::query()->exists()) {
            return $next($request);
        }

        if ($mode === 'invite'
            && WorkspaceInvitation::findValid($request->session()->get('pending_invitation')) !== null) {
            return $next($request);
        }

        abort_if($mode === 'closed', 404);

        return redirect()->route('login')->with(
            'status',
            'Registration is by invitation only. Ask a workspace admin for an invitation link.'
        );
    }
}
