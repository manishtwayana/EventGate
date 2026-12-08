<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

class RegisterResponse implements RegisterResponseContract
{
    /**
     * Redirect newly registered users straight to their home route instead of
     * a stale intended URL from a prior session (which may 404 on workspaces).
     */
    public function toResponse($request): Response
    {
        if ($request->hasSession()) {
            $request->session()->forget('url.intended');
        }

        return $request->wantsJson()
            ? new JsonResponse('', 201)
            : redirect(Fortify::redirects('register'));
    }
}
