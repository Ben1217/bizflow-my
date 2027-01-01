<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stops other websites from changing data through a visitor's browser, including with plain HTML forms.
 *
 * Sanctum checks this too, but only for requests with a session. This one also covers the others, such as a login that
 * another site starts.
 */
class RejectCrossSiteWrites
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(
            ! $request->isMethodSafe() && $this->comesFromAnotherSite($request),
            Response::HTTP_FORBIDDEN,
            'Cross-site requests cannot change data.',
        );

        return $next($request);
    }

    private function comesFromAnotherSite(Request $request): bool
    {
        // Browsers set both headers themselves, so a page cannot forge them.
        $fetchSite = $request->headers->get('Sec-Fetch-Site');
        if ($fetchSite !== null) {
            return $fetchSite !== 'same-origin';
        }

        // Older browsers only send the origin. A client that sends neither header is not a browser.
        $origin = $request->headers->get('Origin');

        return $origin !== null && ! in_array($origin, config()->array('cors.allowed_origins'), true);
    }
}
