<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class DialedCallHistoryController extends Controller
{
    public function index(Request $request)
    {
        return $this->report($request);
    }

    public function report(Request $request)
    {
        abort_unless(
            $request->user()->can('calling-crm.view'),
            403
        );

        $filters = $request->only([
            'search',
            'user_id',
            'direction',
            'call_type',
            'without_lead',
            'per_page',
        ]);

        if ($request->filled('call_status')) {

            $filters['status'] = $request->input(
                'call_status'
            );
        }

        if ($request->filled('from_date')
            || $request->filled('to_date')) {

            $filters['date_range'] = 'custom';

            $filters['date_from'] = $request->input(
                'from_date'
            ) ?: '1970-01-01';

            $filters['date_to'] = $request->input(
                'to_date'
            ) ?: now('Asia/Kolkata')->format('Y-m-d');
        }

        return redirect()->route(
            'calling-crm.index',
            $filters
        );
    }
}