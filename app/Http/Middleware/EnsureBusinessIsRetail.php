<?php

namespace App\Http\Middleware;

use App\Services\Tenant\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureBusinessIsRetail
{
    /**
     * Restrict access to retail businesses only (blocks restaurant businesses with 403).
     */
    public function handle(Request $request, Closure $next): Response
    {
        $business = app(TenantManager::class)->get();

        if (! $business || $business->isRestaurant()) {
            abort(403, 'Acceso restringido a comercios de tipo Retail.');
        }

        return $next($request);
    }
}
