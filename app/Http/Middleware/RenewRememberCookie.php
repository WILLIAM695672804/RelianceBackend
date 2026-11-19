<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Délai glissant du « se souvenir de moi » : lorsqu'une requête a été authentifiée par le cookie
 * de rappel (session expirée), ce cookie est réémis pour une période complète. L'application
 * mobile reste ainsi connectée tant qu'elle sert au moins une fois par période.
 */
class RenewRememberCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $guard = Auth::guard('web');
        if ($guard->hasUser() && $guard->viaRemember()) {
            // Ouvre une session neuve et remet en file le cookie de rappel, sans changer de jeton.
            $guard->login($guard->user(), true);
        }

        return $response;
    }
}
