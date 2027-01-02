<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Throwable;

class RecycleBinController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Allowed Roles
    |--------------------------------------------------------------------------
    */

    private array $allowedRoles = [
        'super_admin',
        'admin',
    ];


    /*
    |--------------------------------------------------------------------------
    | Searchable Columns
    |--------------------------------------------------------------------------
    */

    private array $searchableColumns = [
        'name',
        'company_name',
        'business_name',
        'title',
        'code',
        'mobile',
        'phone',
        'email',
        'city',
        'category',
        'remarks',
    ];


    /*
    |--------------------------------------------------------------------------
    | Columns shown in table
    |--------------------------------------------------------------------------
    */

    private array $displayColumns = [
        'id',
        'name',
        'company_name',
        'business_name',
        'title',
        'code',
        'mobile',
        'phone',
        'email',
        'city',
        'category',
        'company_id',
        'created_at',
        'deleted_at',
    ];


    /*
    |--------------------------------------------------------------------------
    | Recycle Bin Page
    |--------------------------------------------------------------------------
    */

    public function index(
        Request $request
    ): View {

        $this->ensureAccess($request);

        /*
        |--------------------------------------------------------------------------
        | Get all Soft Delete tables
        |--------------------------------------------------------------------------
        */

        $tables = $this->softDeleteTables(
            $request
        );


        /*
        |--------------------------------------------------------------------------
        | Selected Table
        |--------------------------------------------------------------------------
        */

        $selectedTable = (string) $request->input(
            'table',
            ''
        );


        if (
            $selectedTable === ''
            ||
            !in_array(
                $selectedTable,
                $tables,
                true
            )
        ) {

            $selectedTable =
                $tables[0] ?? '';
        }


        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        */

        $search = trim(
            (string) $request->input(
                'search',
                ''
            )
        );


        /*
        |--------------------------------------------------------------------------
        | Per Page
        |--------------------------------------------------------------------------
        */

        $perPage = (int) $request->input(
            'per_page',
            25
        );

        if (
            !in_array(
                $perPage,
                [
                    25,
                    50,
                    100,
                    250,
                    500,
                    1000,
                    2000,

                ],
                true
            )
        ) {

            $perPage = 25;
        }


        /*
        |--------------------------------------------------------------------------
        | Count Deleted Records Per Table
        |--------------------------------------------------------------------------
        */

        if ($selectedTable === 'renewal_leads' && $perPage > 500) {
            $perPage = 500;
        }

        $tableStats = [];

        foreach ($tables as $table) {

            $query = $this->deletedRecordQuery($request, $table);

            $tableStats[$table] =
                (int) $query->count();
        }


        /*
        |--------------------------------------------------------------------------
        | Empty Pagination
        |--------------------------------------------------------------------------
        */

        $records =
            new LengthAwarePaginator(
                [],
                0,
                $perPage,
                1,
                [
                    'path' =>
                        $request->url(),

                    'query' =>
                        $request->query(),
                ]
            );


        $columns = [];


        /*
        |--------------------------------------------------------------------------
        | Selected Table Query
        |--------------------------------------------------------------------------
        */

        if ($selectedTable !== '') {

            $columns =
                $this->availableDisplayColumns(
                    $selectedTable
                );


            $query = $this->deletedRecordQuery($request, $selectedTable);

            if ($selectedTable === 'renewal_leads') {
                $query->select('renewal_leads.*', 'local_deleted_at as deleted_at');
            }


            /*
            |--------------------------------------------------------------------------
            | Company Security
            |--------------------------------------------------------------------------
            */

            // Company scope is already applied by deletedRecordQuery().


            /*
            |--------------------------------------------------------------------------
            | Search
            |--------------------------------------------------------------------------
            */

            if ($search !== '') {

                $searchColumns =
                    $this->availableSearchColumns(
                        $selectedTable
                    );


                if (!empty($searchColumns)) {

                    $query->where(
                        function (
                            $searchQuery
                        ) use (
                            $searchColumns,
                            $search
                        ) {

                            foreach (
                                $searchColumns
                                as
                                $column
                            ) {

                                $searchQuery
                                    ->orWhere(
                                        $column,
                                        'like',
                                        '%' .
                                        $search .
                                        '%'
                                    );
                            }
                        }
                    );
                }
            }


            /*
            |--------------------------------------------------------------------------
            | Pagination
            |--------------------------------------------------------------------------
            */

            $query
                ->orderByDesc($this->deletedColumn($selectedTable));


            if (
                Schema::hasColumn(
                    $selectedTable,
                    'id'
                )
            ) {

                $query->orderByDesc(
                    'id'
                );
            }


            $records =
                $query
                    ->paginate(
                        $perPage
                    )
                    ->withQueryString();
        }


        /*
        |--------------------------------------------------------------------------
        | Total Deleted Records
        |--------------------------------------------------------------------------
        */

        $totalDeleted =
            array_sum(
                $tableStats
            );


        /*
        |--------------------------------------------------------------------------
        | View
        |--------------------------------------------------------------------------
        */

        return view(
            'recycle-bin.index',
            [
                'tables' =>
                    $tables,

                'selectedTable' =>
                    $selectedTable,

                'tableStats' =>
                    $tableStats,

                'records' =>
                    $records,

                'columns' =>
                    $columns,

                'search' =>
                    $search,

                'perPage' =>
                    $perPage,

                'totalDeleted' =>
                    $totalDeleted,
            ]
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Restore Single Record
    |--------------------------------------------------------------------------
    */

    public function restore(
        Request $request,
        string $table,
        int $id
    ): RedirectResponse {

        $this->ensureAccess(
            $request
        );


        $this->ensureValidTable(
            $request,
            $table
        );

        if ($table === 'renewal_leads') {
            return $this->renewalRecycleAction($request, [$id], 'restore', false);
        }


        /*
        |--------------------------------------------------------------------------
        | Check Record
        |--------------------------------------------------------------------------
        */

        $record =
            $this->deletedRecordQuery(
                $request,
                $table
            )
            ->where(
                'id',
                $id
            )
            ->first();


        abort_if(
            !$record,
            404,
            'Deleted record not found.'
        );


        try {

            DB::transaction(
                function () use (
                    $table,
                    $id
                ) {

                    $updateData = [
                        'deleted_at' => null,
                    ];


                    /*
                    |--------------------------------------------------------------------------
                    | updated_at if column exists
                    |--------------------------------------------------------------------------
                    */

                    if (
                        Schema::hasColumn(
                            $table,
                            'updated_at'
                        )
                    ) {

                        $updateData[
                            'updated_at'
                        ] = now();
                    }


                    DB::table($table)
                        ->where(
                            'id',
                            $id
                        )
                        ->whereNotNull(
                            'deleted_at'
                        )
                        ->update(
                            $updateData
                        );
                }
            );

        } catch (Throwable $e) {

            report($e);


            return back()->with(
                'error',
                'Restore failed: ' .
                $e->getMessage()
            );
        }


        return back()->with(
            'success',
            'Record restored successfully.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Force Delete Single Record
    |--------------------------------------------------------------------------
    */

    public function forceDelete(
        Request $request,
        string $table,
        int $id
    ): RedirectResponse {

        $this->ensureAccess(
            $request
        );


        $this->ensureValidTable(
            $request,
            $table
        );

        if ($table === 'renewal_leads') {
            return $this->renewalRecycleAction($request, [$id], 'force_delete', false);
        }


        /*
        |--------------------------------------------------------------------------
        | Check Deleted Record
        |--------------------------------------------------------------------------
        */

        $record =
            $this->deletedRecordQuery(
                $request,
                $table
            )
            ->where(
                'id',
                $id
            )
            ->first();


        abort_if(
            !$record,
            404,
            'Deleted record not found.'
        );


        try {

            DB::transaction(
                function () use (
                    $table,
                    $id
                ) {

                    /*
                    |--------------------------------------------------------------------------
                    | REAL DATABASE DELETE
                    |--------------------------------------------------------------------------
                    */

                    DB::table($table)
                        ->where(
                            'id',
                            $id
                        )
                        ->whereNotNull(
                            'deleted_at'
                        )
                        ->delete();
                }
            );

        } catch (Throwable $e) {

            report($e);


            return back()->with(
                'error',
                'Permanent delete failed. Record kisi dusre table se linked ho sakta hai. Error: '
                .
                $e->getMessage()
            );
        }


        return back()->with(
            'success',
            'Record permanently deleted from database.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Bulk Restore / Bulk Force Delete
    |--------------------------------------------------------------------------
    */

    public function bulkAction(
        Request $request
    ): RedirectResponse {

        $this->ensureAccess(
            $request
        );


        /*
        |--------------------------------------------------------------------------
        | Validation
        |--------------------------------------------------------------------------
        */

        $validated =
            $request->validate(
                [
                    'table' => [
                        'required',
                        'string',
                    ],

                    'action' => [
                        'required',

                        Rule::in(
                            [
                                'restore',
                                'force_delete',
                            ]
                        ),
                    ],

                    'ids' => [
                        'required',
                        'array',
                        'min:1',
                    ],

                    'ids.*' => [
                        'required',
                        'integer',
                    ],
                ]
            );


        $table =
            (string) $validated['table'];


        /*
        |--------------------------------------------------------------------------
        | Validate Table
        |--------------------------------------------------------------------------
        */

        $this->ensureValidTable(
            $request,
            $table
        );

        if ($table === 'renewal_leads') {
            $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['required', 'integer', 'min:1']]);
            return $this->renewalRecycleAction(
                $request,
                $validated['ids'],
                $validated['action'],
                true
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Selected IDs
        |--------------------------------------------------------------------------
        */

        $ids =
            collect(
                $validated['ids']
            )
            ->map(
                fn ($id) =>
                    (int) $id
            )
            ->unique()
            ->values()
            ->all();


        /*
        |--------------------------------------------------------------------------
        | Only allow accessible deleted IDs
        |--------------------------------------------------------------------------
        */

        $allowedIds =
            $this->deletedRecordQuery(
                $request,
                $table
            )
            ->whereIn(
                'id',
                $ids
            )
            ->pluck(
                'id'
            )
            ->map(
                fn ($id) =>
                    (int) $id
            )
            ->values()
            ->all();


        if (empty($allowedIds)) {

            return back()->with(
                'error',
                'No valid deleted records selected.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Bulk Action
        |--------------------------------------------------------------------------
        */

        try {

            DB::transaction(
                function () use (
                    $validated,
                    $table,
                    $allowedIds
                ) {

                    /*
                    |--------------------------------------------------------------------------
                    | RESTORE
                    |--------------------------------------------------------------------------
                    */

                    if (
                        $validated['action']
                        ===
                        'restore'
                    ) {

                        $updateData = [
                            'deleted_at' =>
                                null,
                        ];


                        if (
                            Schema::hasColumn(
                                $table,
                                'updated_at'
                            )
                        ) {

                            $updateData[
                                'updated_at'
                            ] = now();
                        }


                        DB::table($table)
                            ->whereIn(
                                'id',
                                $allowedIds
                            )
                            ->whereNotNull(
                                'deleted_at'
                            )
                            ->update(
                                $updateData
                            );


                        return;
                    }


                    /*
                    |--------------------------------------------------------------------------
                    | FORCE DELETE
                    |--------------------------------------------------------------------------
                    */

                    DB::table($table)
                        ->whereIn(
                            'id',
                            $allowedIds
                        )
                        ->whereNotNull(
                            'deleted_at'
                        )
                        ->delete();
                }
            );

        } catch (Throwable $e) {

            report($e);


            return back()->with(
                'error',
                'Bulk action failed: '
                .
                $e->getMessage()
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Success
        |--------------------------------------------------------------------------
        */

        $count =
            count(
                $allowedIds
            );


        return back()->with(
            'success',

            $validated['action']
            ===
            'restore'

                ? "{$count} record(s) restored successfully."

                : "{$count} record(s) permanently deleted."
        );
    }


    private function deletedColumn(string $table): string
    {
        return $table === 'renewal_leads' ? 'local_deleted_at' : 'deleted_at';
    }

    private function renewalCompanyId(Request $request): int
    {
        return $this->isSuperAdmin($request)
            ? (int) config('postimage_renewals.company_id')
            : (int) $request->user()->company_id;
    }

    /**
     * Recycle Bin operations for locally deleted Renewal CRM leads.
     * Source-only archived leads are never eligible for these actions.
     */
    private function renewalRecycleAction(
        Request $request,
        array $ids,
        string $action,
        bool $bulk
    ): RedirectResponse {
        abort_unless(in_array($action, ['restore', 'force_delete'], true), 422);

        $permission = $action === 'restore'
            ? ($bulk ? 'recycle-bin.bulk-restore' : 'recycle-bin.restore')
            : ($bulk ? 'recycle-bin.bulk-force-delete' : 'recycle-bin.force-delete');

        abort_unless(
            $request->user()->is_active && $request->user()->can('recycle-bin.view')
                && $request->user()->can($permission),
            403
        );

        // Fail safely until the deployment migration has been applied.
        abort_unless(
            Schema::hasTable('renewal_lead_permanent_deletions')
                && Schema::hasColumn('renewal_leads', 'upstream_archived_at'),
            503,
            'Run php artisan migrate --force before restoring or permanently deleting renewal leads.'
        );

        $ids = array_values(array_unique(array_map('intval', $ids)));

        try {
            $count = DB::transaction(function () use ($request, $ids, $action): int {
                $query = $this->deletedRecordQuery($request, 'renewal_leads');
                $leads = $query->whereIn('id', $ids)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $now = now();

                foreach ($leads as $lead) {
                    if ($action === 'restore') {
                        // Non-frozen leads return to Pending and unassigned.
                        // Frozen leads stay frozen until explicitly unfrozen.
                        DB::table('renewal_leads')
                            ->where('id', $lead->id)
                            ->whereNotNull('local_deleted_at')
                            ->update([
                                'local_deleted_at' => null,
                                'source_archived_at' => $lead->upstream_archived_at,
                                'call_status' => $lead->is_renewed
                                    ? $lead->call_status
                                    : ($lead->frozen_at === null ? 'pending' : 'frozen'),
                                'assigned_to' => null,
                                'assigned_by' => null,
                                'assigned_at' => null,
                                'release_at' => null,
                                'demo_activity_at' => null,
                                'updated_at' => $now,
                            ]);

                        continue;
                    }

                    // Write a minimal identity marker in the same transaction.
                    // Future Postimage snapshots must not recreate this lead.
                    DB::table('renewal_lead_permanent_deletions')->upsert([
                        [
                            'company_id' => $lead->company_id,
                            'postimage_user_id' => $lead->postimage_user_id,
                            'permanently_deleted_at' => $now,
                        ],
                    ], ['company_id', 'postimage_user_id'], ['permanently_deleted_at']);

                    // Keep call records and recordings; the existing FK is nullable.
                    DB::table('renewal_call_histories')
                        ->where('renewal_lead_id', $lead->id)
                        ->update(['renewal_lead_id' => null]);

                    // Packages, reminders and refusal rows use cascade-on-delete.
                    DB::table('renewal_leads')
                        ->where('id', $lead->id)
                        ->whereNotNull('local_deleted_at')
                        ->delete();
                }

                return $leads->count();
            }, 3);
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', 'Renewal recycle action failed. No changes were committed.');
        }

        if ($count === 0) {
            return back()->with('error', 'No eligible deleted renewal leads were found.');
        }

        $message = $action === 'restore'
            ? "{$count} renewal lead(s) restored. Frozen leads remain frozen."
            : "{$count} renewal lead(s) permanently deleted. Call history retained.";

        $skipped = count($ids) - $count;
        if ($skipped > 0) {
            $message .= " {$skipped} selection(s) skipped.";
        }

        return back()->with('success', $message);
    }


    /*
    |--------------------------------------------------------------------------
    | Find All Soft Delete Tables
    |--------------------------------------------------------------------------
    |
    | Jis table me deleted_at column hoga,
    | wo automatically Recycle Bin me show hoga.
    |
    */

    private function softDeleteTables(
        Request $request
    ): array {

        $databaseName =
            DB::connection()
                ->getDatabaseName();


        $cacheKey =
            'recycle_bin_soft_delete_tables_'
            .
            $databaseName;


        $tables =
            Cache::remember(
                $cacheKey,
                now()->addMinutes(10),

                function () use (
                    $databaseName
                ) {

                    $rows =
                        DB::select(
                            '
                            SELECT TABLE_NAME

                            FROM INFORMATION_SCHEMA.COLUMNS

                            WHERE TABLE_SCHEMA = ?

                            AND COLUMN_NAME = ?

                            ORDER BY TABLE_NAME
                            ',
                            [
                                $databaseName,
                                'deleted_at',
                            ]
                        );


                    return collect($rows)
                        ->map(
                            function ($row) {

                                return (string) (
                                    $row->TABLE_NAME
                                    ??
                                    $row->table_name
                                    ??
                                    ''
                                );
                            }
                        )
                        ->filter()
                        ->values()
                        ->all();
                }
            );


        /*
        |--------------------------------------------------------------------------
        | Admin Security
        |--------------------------------------------------------------------------
        |
        | Admin ko sirf wahi tables dikhenge
        | jisme company_id column available ho.
        |
        | Super Admin sab dekh sakta hai.
        |
        */

        if (
            !$this->isSuperAdmin(
                $request
            )
        ) {

            $tables =
                array_values(
                    array_filter(
                        $tables,

                        function (
                            string $table
                        ) {

                            return
                                $table !==
                                'companies'
                                &&
                                Schema::hasColumn(
                                    $table,
                                    'company_id'
                                );
                        }
                    )
                );
        }


        $tables = array_values(array_diff($tables, ['renewal_leads']));

        if (
            $request->user()->is_active
            && $request->user()->can('recycle-bin.view')
            && $this->renewalCompanyId($request) > 0
            && Schema::hasTable('renewal_leads')
            && Schema::hasColumn('renewal_leads', 'local_deleted_at')
        ) {
            $tables[] = 'renewal_leads';
        }

        return $tables;
    }


    /*
    |--------------------------------------------------------------------------
    | Deleted Record Query
    |--------------------------------------------------------------------------
    */

    private function deletedRecordQuery(
        Request $request,
        string $table
    ) {

        $query = DB::table($table)
            ->whereNotNull($this->deletedColumn($table));


        $this->applyCompanyScope(
            $request,
            $table,
            $query
        );


        return $query;
    }


    /*
    |--------------------------------------------------------------------------
    | Company Scope
    |--------------------------------------------------------------------------
    */

    private function applyCompanyScope(
        Request $request,
        string $table,
        $query
    ): void {

        if ($table === 'renewal_leads') {
            $companyId = $this->renewalCompanyId($request);
            abort_if($companyId < 1, 403, 'Renewal company is not configured.');
            $query->where('renewal_leads.company_id', $companyId);
            return;
        }

        /*
        |--------------------------------------------------------------------------
        | Super Admin
        |--------------------------------------------------------------------------
        */

        if (
            $this->isSuperAdmin(
                $request
            )
        ) {

            return;
        }


        /*
        |--------------------------------------------------------------------------
        | Admin
        |--------------------------------------------------------------------------
        */

        if (
            Schema::hasColumn(
                $table,
                'company_id'
            )
        ) {

            $query->where(
                $table .
                '.company_id',

                (int)
                $request
                    ->user()
                    ->company_id
            );


            return;
        }


        /*
        |--------------------------------------------------------------------------
        | Safety
        |--------------------------------------------------------------------------
        |
        | Table company scoped nahi hai to normal admin
        | ko access nahi dena.
        |
        */

        $query->whereRaw(
            '1 = 0'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Available Search Columns
    |--------------------------------------------------------------------------
    */

    private function availableSearchColumns(
        string $table
    ): array {

        if ($table === 'renewal_leads') {
            return ['name', 'business_name', 'phone', 'phone1', 'change_number', 'email', 'city'];
        }

        return array_values(
            array_filter(
                $this->searchableColumns,

                fn ($column) =>
                    Schema::hasColumn(
                        $table,
                        $column
                    )
            )
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Available Display Columns
    |--------------------------------------------------------------------------
    */

    private function availableDisplayColumns(
        string $table
    ): array {

        if ($table === 'renewal_leads') {
            return ['id', 'name', 'business_name', 'phone', 'phone1', 'city', 'call_status', 'frozen_at', 'deleted_at'];
        }

        $columns =
            array_values(
                array_filter(
                    $this->displayColumns,

                    fn ($column) =>
                        Schema::hasColumn(
                            $table,
                            $column
                        )
                )
            );


        /*
        |--------------------------------------------------------------------------
        | ID
        |--------------------------------------------------------------------------
        */

        if (
            Schema::hasColumn(
                $table,
                'id'
            )
            &&
            !in_array(
                'id',
                $columns,
                true
            )
        ) {

            array_unshift(
                $columns,
                'id'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Deleted At
        |--------------------------------------------------------------------------
        */

        if (
            Schema::hasColumn(
                $table,
                'deleted_at'
            )
            &&
            !in_array(
                'deleted_at',
                $columns,
                true
            )
        ) {

            $columns[] =
                'deleted_at';
        }


        return $columns;
    }


    /*
    |--------------------------------------------------------------------------
    | Validate Table
    |--------------------------------------------------------------------------
    */

    private function ensureValidTable(
        Request $request,
        string $table
    ): void {

        /*
        |--------------------------------------------------------------------------
        | Must be allowed Soft Delete table
        |--------------------------------------------------------------------------
        */

        abort_unless(
            in_array(
                $table,
                $this->softDeleteTables(
                    $request
                ),
                true
            ),
            404,
            'Recycle table not found.'
        );


        /*
        |--------------------------------------------------------------------------
        | Check database table
        |--------------------------------------------------------------------------
        */

        abort_unless(
            Schema::hasTable(
                $table
            ),
            404,
            'Table not found.'
        );


        /*
        |--------------------------------------------------------------------------
        | Required Columns
        |--------------------------------------------------------------------------
        */

        abort_unless(
            Schema::hasColumn(
                $table,
                $this->deletedColumn($table)
            )
            &&
            Schema::hasColumn(
                $table,
                'id'
            ),
            404,
            'Invalid recycle table.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Access Permission
    |--------------------------------------------------------------------------
    */

    private function ensureAccess(
        Request $request
    ): void {

        abort_unless(
            $request->user()
            &&
            $request
                ->user()
                ->hasAnyRole(
                    $this->allowedRoles
                ),
            403,
            'You do not have permission to access Recycle Bin.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Super Admin Check
    |--------------------------------------------------------------------------
    */

    private function isSuperAdmin(
        Request $request
    ): bool {

        return
            $request
                ->user()
                ->hasRole(
                    'super_admin'
                );
    }
}