<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Webhooks are always the method they were sent with. A form field called
 * "_method" (some form builders add one) would otherwise turn the POST into a
 * PUT, answered with 405, and the lead would be lost.
 */
class IgnoreMethodOverride
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/webhooks/*')) {
            $request->headers->remove('X-HTTP-Method-Override');
            $request->request->remove('_method'); // also the JSON body's bag
            $request->query->remove('_method');
            $request->setMethod($request->server->get('REQUEST_METHOD', 'GET')); // forget a method already worked out
        }

        return $next($request);
    }
}
