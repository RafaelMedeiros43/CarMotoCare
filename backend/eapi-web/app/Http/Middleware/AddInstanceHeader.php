<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds "X-Instance" to every response: the name of the container that served the request. With the two copies
 * behind the Nginx load balancer, it shows (in Postman, for instance) which one answered.
 */
class AddInstanceHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('X-Instance', gethostname());

        return $response;
    }
}
