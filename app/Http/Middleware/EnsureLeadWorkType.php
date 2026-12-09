<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureLeadWorkType
{
    public function handle(Request $request, Closure $next): Response
    {
        $type = match (true) {
            $request->is('api/renewal-leads', 'api/renewal-leads/*'),
            $request->routeIs(
                'renewal-leads.*',
                'renewal-call-history.hot.update',
                'renewal-web-reminders.store'
            ) => 'renewal',

            $request->is(
                'api/leads',
                'api/leads/*',
                'api/get-more-leads',
                'api/get-more-leads/states',
                'api/call-logs/*'
            ),
            $request->is('api/lead-contacts', 'api/lead-contacts/*')
                && !$request->is('api/lead-contacts/call_status'),
            $request->routeIs(
                'leads.*',
                'manage.leads.*',
                'simple-leads.*',
                'calls.store',
                'calling-crm.leads.*',
                'calling-crm.hot.update',
                'calling-crm.reminders.store'
            ) => 'normal',

            default => null,
        };

        if ($type !== null) {
            abort_unless(
                $request->user()?->canWorkOnLeads($type),
                403,
                'Your account is not assigned to this lead type.'
            );
        }

        return $next($request);
    }
}