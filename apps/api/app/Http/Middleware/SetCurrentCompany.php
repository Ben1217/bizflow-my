<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Tenancy\CurrentCompany;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finds the company named in the address and makes it the current one.
 */
class SetCurrentCompany
{
    public function __construct(private readonly CurrentCompany $currentCompany) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User $user */
        $user = $request->user();
        /** @var Route $route */
        $route = $request->route();
        $company = $user->companies()->whereKey($route->parameter('company'))->first();

        // 404 and not 403, with one message for both cases, so outsiders cannot learn that a company exists.
        abort_if($company === null, Response::HTTP_NOT_FOUND, 'Company not found.');

        $this->currentCompany->set($company);
        $route->setParameter('company', $company);

        return $next($request);
    }

    // Runs after the response is sent, so a streamed export still has its company.
    public function terminate(): void
    {
        $this->currentCompany->clear();
    }
}
