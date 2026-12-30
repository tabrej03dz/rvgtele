<?php

namespace App\Http\Controllers;

use App\Imports\LeadsImport;
use App\Models\Category;
use App\Models\Lead;
use App\Models\LeadAssignment;
use App\Models\LeadSource;
use App\Models\LeadStatus;
use App\Models\User;
use App\Support\DistributionValue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Illuminate\Validation\ValidationException;

class SimpleLeadController extends Controller
{
    private function companyId(Request $request): int
    {
        abort_unless(
            $request->user()->hasAnyRole([
                'super_admin',
                'admin',
            ]),
            403
        );

        $companyId = (int) $request->user()->company_id;

        abort_unless(
            $companyId > 0,
            403,
            'Please select a company workspace first.'
        );

        return $companyId;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $canManageCompanyLeads = $user->hasAnyRole([
            'super_admin',
            'admin',
        ]);

        // Sales executives may view their own assigned leads with leads.view.
        // Do not change the admin-only authorization used by write actions.
        abort_unless(
            $canManageCompanyLeads || $user->can('leads.view'),
            403
        );

        $companyId = (int) $user->company_id;
        abort_unless($companyId > 0, 403, 'Please select a company workspace first.');

        $filters = $request->validate([
            'search' => [
                'nullable', 'string', 'max:255'
            ],
            'category_id' => [
                'nullable', 'integer', 'min:1'
            ],
            'employee' => [
                'nullable',
                'string',
                'regex:/^(unassigned|[1-9][0-9]*)$/',
            ],
            'call_status' => [
                'nullable', 'string', 'max:255'
            ],
            'sale_status' => ['nullable', 'string', Rule::in(['marked'])],
            'state' => [
                'nullable', 'string', 'max:255'
            ],
            'city' => [
                'nullable', 'string', 'max:255'
            ],
            'per_page' => [
                'nullable', 'integer', 'min:1', 'max:500'
            ],
            'page' => [
                'nullable', 'integer', 'min:1'
            ],
        ]);

        $perPage = (int) ($filters['per_page'] ?? 50);

        $selectedState = trim(
            (string) ($filters['state'] ?? '')
        );

        $selectedCity = trim(
            (string) ($filters['city'] ?? '')
        );

        /*
         |-----------------------------------------
         | MAIN LEADS QUERY
         |-----------------------------------------
         */

        // Reuse this scope for the list and all lead-derived filters.
        $visibleLeads = Lead::query()
            ->where('company_id', $companyId)
            ->when(!$canManageCompanyLeads, fn ($q) => $q->where('assigned_to', $user->id));

        $query = clone $visibleLeads;

        $search = trim(
            (string) ($filters['search'] ?? '')
        );

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%");
            });
        }

        if (!empty($filters['category_id'])) {
            $query->where(
                'category_id',
                $filters['category_id']
            );
        }

        /*
         |-----------------------------------------
         | EMPLOYEE FILTER
         |-----------------------------------------
        */

        $employee = $filters['employee'] ?? '';

        if ($canManageCompanyLeads) {

            if ($employee === 'unassigned') {
                $query->whereNull('assigned_to');

            } elseif ($employee !== '') {
                $query->where(
                    'assigned_to',
                    (int) $employee
                );
            }

        } else {

            // Employees can only see their own assigned leads.
            $query->where('assigned_to', $user->id);

        }

        /*
         |-----------------------------------------
         | CALL STATUS FILTER
         |-----------------------------------------
         */

        if (!empty($filters['call_status'])) {
            $query->where(
                'call_status',
                $filters['call_status']
            );
        }

        if (($filters['sale_status'] ?? null) === 'marked') {
            $query->whereHas('status', function ($statusQuery) {
                $statusQuery->where('is_converted', true);
            });
        }

        /*
         |-----------------------------------------
         | STATE FILTER
         |-----------------------------------------
         */

        if ($selectedState !== '') {
            $query->whereRaw(
                'TRIM(state) = ?',
                [$selectedState]
            );
        }

        /*
         |-----------------------------------------
         | CITY FILTER
         |-----------------------------------------
         */

        if ($selectedCity !== '') {
            $query->whereRaw(
                'TRIM(city) = ?',
                [$selectedCity]
            );
        }

        /*
         |-----------------------------------------
         | PAGINATION
         |-----------------------------------------
         */

        $leads = $query
            ->with([
                'assignedUser:id,name',
                'leadCategory:id,name',
            ])
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        /*
         | If requested page exceeds last page,
         | redirect to the last valid page.
         */

        if (
            $leads->currentPage() >
            $leads->lastPage()
        ) {
            return redirect()->route(
                'simple-leads.index',
                array_merge(
                    $request->only([
                        'search',
                        'category_id',
                        'employee',
                        'call_status',
                        'sale_status',
                        'state',
                        'city',
                    ]),
                    [
                        'per_page' => $perPage,
                        'page' => $leads->lastPage(),
                    ]
                )
            );
        }

        /*
         |-----------------------------------------
         | EMPLOYEES
         |-----------------------------------------
         */

        $employees = User::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->where(User::leadWorkFilter('normal'))
            ->orderBy('name')
            ->get(['id', 'name']);

        /*
         |-----------------------------------------
         | CATEGORIES
         |-----------------------------------------
         */

        $categories = Category::query()
            ->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)
                    ->orWhereNull('company_id');
            })
            ->when(!$canManageCompanyLeads, fn ($q) => $q->whereIn(
                'id', (clone $visibleLeads)->whereNotNull('category_id')->select('category_id')
            ))
            ->orderBy('name')
            ->get(['id', 'name']);

        /*
         |-----------------------------------------
         | CALL STATUSES
         |-----------------------------------------
         */

        $statuses = (clone $visibleLeads)
            ->whereNotNull('call_status')
            ->where('call_status', '!=', '')
            ->distinct()
            ->orderBy('call_status')
            ->pluck('call_status');

        /*
         |-----------------------------------------
         | STATES
         | Only states existing in company leads.
         |-----------------------------------------
         */

        $states = (clone $visibleLeads)
            ->whereNotNull('state')
            ->whereRaw("TRIM(state) != ''")
            ->selectRaw('TRIM(state) AS state_name')
            ->distinct()
            ->orderBy('state_name')
            ->pluck('state_name');

        /*
         |-----------------------------------------
         | CITIES WITH STATE MAPPING
         |
         | No new API required.
         | Only company-specific lead data.
         |-----------------------------------------
         */

        $cityRows = (clone $visibleLeads)
            ->whereNotNull('city')
            ->whereRaw("TRIM(city) != ''")
            ->selectRaw('TRIM(city) AS city_name')
            ->selectRaw(
                "COALESCE(TRIM(state), '') AS state_name"
            )
            ->distinct()
            ->orderBy('state_name')
            ->orderBy('city_name')
            ->get();

        /*
         |-----------------------------------------
         | VIEW
         |-----------------------------------------
         */

        return view(
            'calling-crm.simple-leads',
            compact(
                'leads',
                'canManageCompanyLeads',
                'employees',
                'categories',
                'statuses',
                'states',
                'cityRows',
                'selectedState',
                'selectedCity',
                'perPage'
            )
        );
    }

    /*
     |=============================================
     | UPLOAD LEADS
     | Existing import flow preserved.
     |=============================================
     */

    public function upload(Request $request)
    {
        $companyId = $this->companyId($request);

        $validated = $request->validate([
            'file' => [
                'required',
                'file',
                'mimes:csv,txt,xlsx,xls',
                'max:10240',
            ],
            'duplicate_action' => ['sometimes', 'required', Rule::in(['skip', 'update'])],
            'category_id' => [
                'required',
                'integer',
                Rule::exists('categories', 'id')
                    ->where(function ($q) use ($companyId) {
                        $q->where(
                            'company_id',
                            $companyId
                        )->orWhereNull('company_id');
                    }),
            ],
        ]);

        $sourceId = LeadSource::query()
            ->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)
                    ->orWhereNull('company_id');
            })
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id');

        $statusId = LeadStatus::query()
            ->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)
                    ->orWhereNull('company_id');
            })
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->value('id');

        if (!$sourceId || !$statusId) {
            return back()->with(
                'error',
                'Upload se pehle CRM Settings mein active Lead Source aur Lead Status banayein.'
            );
        }

        $import = new LeadsImport(
            companyId: $companyId,
            importedBy: (int) $request->user()->id,
            defaultSourceId: (int) $sourceId,
            defaultStatusId: (int) $statusId,
            defaultCategoryId: (int) $validated['category_id'],
            duplicateAction: $validated['duplicate_action'] ?? 'skip',
            preserveNotInterestedStatus: true,
            updateContactDetailsOnly: true,
        );

        Excel::import(
            $import,
            $request->file('file')
        );

        /*
         | Existing Smart Lead Distribution
         | remains unchanged.
         */

        
        $result = $import->result();

        return redirect()
            ->route('simple-leads.index')
            ->with(
                'success',
                "Uploaded: {$result['imported']}, Updated: {$result['updated']}, Duplicate skipped: {$result['duplicates']}, Failed: {$result['failed']}."
            )
            ->with(
                'import_errors',
                $result['errors']
            );
    }

    /*
     |=============================================
     | ASSIGN LEADS
     |=============================================
     */

    // public function assign(Request $request)
    // {
    //     $companyId = $this->companyId($request);

    //     $validated = $request->validate([
    //         'lead_ids' => [
    //             'required',
    //             'array',
    //             'min:1',
    //             'max:1000',
    //         ],
    //         'lead_ids.*' => [
    //             'required',
    //             'integer',
    //             'distinct',
    //             Rule::exists('leads', 'id')
    //                 ->where('company_id', $companyId)
    //                 ->whereNull('deleted_at'),
    //         ],
    //         'assigned_to' => [
    //             'required',
    //             'integer',
    //             Rule::exists('users', 'id')
    //                 ->where('company_id', $companyId)
    //                 ->where('is_active', true)
    //                 ->where(User::leadWorkFilter('normal')),
    //         ],
    //     ]);

    //     $count = DB::transaction(
    //         function () use (
    //             $validated,
    //             $companyId,
    //             $request
    //         ) {
    //             $leads = Lead::query()
    //                 ->where('company_id', $companyId)
    //                 ->whereIn(
    //                     'id',
    //                     $validated['lead_ids']
    //                 )
    //                 ->orderBy('id')
    //                 ->lockForUpdate()
    //                 ->get();

    //             foreach ($leads as $lead) {
    //                 $previousUserId = $lead->assigned_to;

    //                 $callStatus = str_replace(
    //                     [' ', '-'],
    //                     '_',
    //                     DistributionValue::text($lead->call_status)
    //                 );

    //                 $lead->assigned_to = $validated['assigned_to'];

    //                 if ($callStatus !== 'not_interested') {
    //                     $lead->call_status = 'pending';
    //                 }

    //                 $lead->save();

    //                 LeadAssignment::create([
    //                     'company_id' => $companyId,
    //                     'lead_id' => $lead->id,
    //                     'previous_user_id' =>
    //                         $previousUserId,
    //                     'new_user_id' =>
    //                         $validated['assigned_to'],
    //                     'assigned_by' =>
    //                         $request->user()->id,
    //                     'reason' =>
    //                         'Assigned from Simple Leads.',
    //                     'assigned_at' => now(),
    //                 ]);
    //             }

    //             return $leads->count();
    //         }
    //     );

    //     return back()->with(
    //         'success',
    //         "{$count} leads assigned."
    //     );
    // }


    public function assign(Request $request)
    {
        $user = $request->user();

        $companyId = (int) $user->company_id;

        abort_unless(
            $companyId > 0,
            403,
            'Please select a company workspace first.'
        );

        $isAdmin = $user->hasAnyRole([
            'super_admin',
            'admin',
        ]);

        $validated = $request->validate([
            'lead_ids' => [
                'required',
                'array',
                'min:1',
                'max:1000',
            ],

            'lead_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('leads', 'id')
                    ->where('company_id', $companyId)
                    ->whereNull('deleted_at'),
            ],

            'assigned_to' => [
                'required',
                'integer',
                Rule::exists('users', 'id')
                    ->where('company_id', $companyId)
                    ->where('is_active', true)
                    ->where(User::leadWorkFilter('normal')),
            ],
        ]);

        $count = DB::transaction(function () use (
            $validated,
            $companyId,
            $user,
            $isAdmin
        ) {

            $leads = Lead::query()
                ->where('company_id', $companyId)
                ->whereIn('id', $validated['lead_ids'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Verify that every requested lead was retrieved.
            abort_unless(
                $leads->count() === count($validated['lead_ids']),
                422,
                'Some selected leads are unavailable.'
            );

            // Non-admin users can assign only their own leads.
            if (!$isAdmin) {

                $ownsAllLeads = $leads->every(
                    fn ($lead) =>
                        (int) $lead->assigned_to === (int) $user->id
                );

                abort_unless(
                    $ownsAllLeads,
                    403,
                    'You can only assign your own leads.'
                );
            }

            foreach ($leads as $lead) {

                $previousUserId = $lead->assigned_to;

                $callStatus = str_replace(
                    [' ', '-'],
                    '_',
                    DistributionValue::text($lead->call_status)
                );

                $lead->assigned_to = $validated['assigned_to'];

                if ($callStatus !== 'not_interested') {
                    $lead->call_status = 'pending';
                }

                $lead->save();

                LeadAssignment::create([
                    'company_id' => $companyId,
                    'lead_id' => $lead->id,
                    'previous_user_id' => $previousUserId,
                    'new_user_id' => $validated['assigned_to'],
                    'assigned_by' => $user->id,
                    'reason' => 'Assigned from Simple Leads.',
                    'assigned_at' => now(),
                ]);
            }

            return $leads->count();
        });

        return back()->with(
            'success',
            "{$count} leads assigned successfully."
        );
    }


    /*
     |=============================================
     | DELETE LEADS (SOFT DELETE)
     |=============================================
     */

    public function delete(Request $request)
    {
        $companyId = $this->companyId($request);

        $validated = $request->validate([
            'lead_ids' => [
                'required',
                'array',
                'min:1',
                'max:1000',
            ],
            'lead_ids.*' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('leads', 'id')
                    ->where('company_id', $companyId)
                    ->whereNull('deleted_at'),
            ],
        ]);

        $count = DB::transaction(
            function () use ($companyId, $validated) {
                $leads = Lead::query()
                    ->where('company_id', $companyId)
                    ->whereIn(
                        'id',
                        $validated['lead_ids']
                    )
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($leads as $lead) {
                    $lead->delete();
                }

                return $leads->count();
            }
        );

        return back()->with(
            'success',
            "{$count} leads Recycle Bin mein move kar di gayi."
        );
    }

    public function markSaleByCsv(Request $request)
    {
        // Existing Simple Leads guard checks the admin role and company workspace.
        $companyId = $this->companyId($request);

        $validated = $request->validate([
            'sale_csv' => ['required', 'file', 'mimes:csv,txt', 'extensions:csv', 'max:2048'],
            'sale_csv_action' => ['required', 'in:preview,mark'],
        ]);

        $shouldMark = $validated['sale_csv_action'] === 'mark';
        $file = $validated['sale_csv'];
        $stream = fopen($file->getPathname(), 'rb');

        if ($stream === false) {
            throw ValidationException::withMessages([
                'sale_csv' => 'CSV file read nahi ho paayi.',
            ]);
        }

        $numbers = [];
        $invalidRows = 0;

        try {
            // Excel may add a UTF-8 BOM before the first CSV header.
            if (fread($stream, 3) !== "\xEF\xBB\xBF") {
                rewind($stream);
            }

            $headers = fgetcsv($stream, 0, ',', '"', '') ?: [];
            $headers = array_map(
                static fn ($header) => strtolower(trim((string) $header)),
                $headers
            );

            $mobileColumn = array_search('mobile', $headers, true);

            if ($mobileColumn === false) {
                throw ValidationException::withMessages([
                    'sale_csv' => 'CSV ki first row mein mobile naam ka column chahiye.',
                ]);
            }

            while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }

                $raw = trim((string) ($row[$mobileColumn] ?? ''));
                $number = preg_match('/^\+?[0-9(). \t-]+$/D', $raw)
                    ? DistributionValue::phone($raw)
                    : null;

                if ($number === null) {
                    $invalidRows++;
                    continue;
                }

                $numbers[$number] = true;
            }

            if (!feof($stream)) {
                throw ValidationException::withMessages([
                    'sale_csv' => 'CSV poori read nahi ho paayi. File dobara upload karein.',
                ]);
            }
        } finally {
            fclose($stream);
        }

        if ($numbers === []) {
            throw ValidationException::withMessages([
                'sale_csv' => 'CSV mein koi valid Indian mobile number nahi mila.',
            ]);
        }

        // Follow the same status priority as the existing Mark as Sale button.
        $saleStatus = LeadStatus::query()
            ->where('is_converted', true)
            ->where('is_active', true)
            ->where(function ($query) use ($companyId) {
                $query->where('company_id', $companyId)->orWhereNull('company_id');
            })
            ->orderByRaw('CASE WHEN company_id = ? THEN 0 ELSE 1 END', [$companyId])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();

        if (!$saleStatus) {
            throw ValidationException::withMessages([
                'sale_csv' => 'Pehle company ke Lead Statuses mein ek active Converted status enable karein.',
            ]);
        }

        $eligibleLeads = Lead::query()
            ->where('company_id', $companyId)
            ->whereNotNull('mobile')
            ->whereDoesntHave('status', static function ($query) {
                $query->where('is_converted', true);
            });

        $matchesCsv = static function (Lead $lead) use ($numbers): bool {
            $number = DistributionValue::phone($lead->mobile);

            return $number !== null && isset($numbers[$number]);
        };

        $process = static function () use ($eligibleLeads, $matchesCsv, $shouldMark, $saleStatus): int {
            $count = 0;

            (clone $eligibleLeads)
                ->select(['id', 'mobile'])
                ->chunkById(500, function ($leads) use (
                    $eligibleLeads, $matchesCsv, $shouldMark, $saleStatus, &$count
                ) {
                    $ids = $leads->filter($matchesCsv)->modelKeys();

                    if (!$shouldMark || $ids === []) {
                        $count += count($ids);
                        return;
                    }

                    $lockedLeads = (clone $eligibleLeads)
                        ->whereKey($ids)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    foreach ($lockedLeads as $lead) {
                        if ($matchesCsv($lead) && $lead->update([
                            'lead_status_id' => $saleStatus->id,
                            'call_status' => 'marked_as_sale',
                            'sale_marked_on' => now('Asia/Kolkata')->toDateString(),
                        ])) {
                            $count++;
                        }
                    }
                });

            return $count;
        };

        $count = $shouldMark ? DB::transaction($process, 3) : $process();

        $message = $shouldMark
            ? "{$count} normal leads sale mark hui."
            : "Preview mein {$count} normal leads sale mark karne ke liye eligible mili.";

        $uniqueCount = count($numbers);

        return back()->with(
            'success',
            "{$message} CSV mein {$uniqueCount} unique valid numbers aur {$invalidRows} invalid rows."
        );
    }

}
