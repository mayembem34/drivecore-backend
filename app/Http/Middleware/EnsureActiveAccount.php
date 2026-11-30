<?php

namespace App\Http\Middleware;

use App\Support\CompanyAccess;
use App\Support\CompanyPermissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->is_active, 403, 'Account disabled.');

        if ($companyId = CompanyPermissions::selectedCompany()) {
            CompanyAccess::company($request->user(), $companyId);
        }

        return $next($request);
    }
}
