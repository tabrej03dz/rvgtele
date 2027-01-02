<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\RenewalLead;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PostImageRenewalSyncController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('postimage_renewals.token');
        $companyId = (int) config('postimage_renewals.company_id');

        abort_if(strlen($token) < 32 || $companyId < 1, 503,
            'Renewal sync is not configured.');

        abort_unless(hash_equals($token, (string) $request->bearerToken()), 401,
            'Invalid renewal sync token.');

        abort_unless(
            Company::whereKey($companyId)->where('is_active', true)->exists(),
            503,
            'Renewal sync company is unavailable.'
        );

        $data = $request->validate([
            'postimage_user_id' => ['required', 'integer', 'min:1'],
            'revision' => ['required', 'integer', 'min:1'],
            'archived' => ['required', 'boolean'],
        ]);

        if (! $data['archived']) {
            $data += $request->validate($this->snapshotRules());
        }

        $result = DB::transaction(function () use ($data, $companyId): array {
            $now = now();
            $identity = [
                'company_id' => $companyId,
                'postimage_user_id' => (int) $data['postimage_user_id'],
            ];

            // Fast path: an identity permanently removed by a CRM admin
            // must never be recreated by a later source snapshot.
            if (DB::table('renewal_lead_permanent_deletions')->where($identity)->exists()) {
                return ['renewal_lead_id' => null, 'result' => 'permanently_deleted'];
            }

            DB::table('renewal_leads')->upsert(
                [$identity + ['created_at' => $now, 'updated_at' => $now]],
                ['company_id', 'postimage_user_id'],
                ['postimage_user_id']
            );

            $lead = RenewalLead::where($identity)
                ->lockForUpdate()
                ->firstOrFail();

            // Recheck under the lead lock. If a concurrent permanent deletion
            // completed between the first check and the upsert, the inserted
            // placeholder must be removed before the transaction commits.
            $permanentDeletion = DB::table('renewal_lead_permanent_deletions')
                ->where($identity)
                ->lockForUpdate()
                ->first();

            if ($permanentDeletion !== null) {
                $lead->delete();

                return ['renewal_lead_id' => null, 'result' => 'permanently_deleted'];
            }

            if ((int) $data['revision'] <= $lead->source_revision) {
                return [
                    'renewal_lead_id' => $lead->id,
                    'result' => 'already_applied',
                ];
            }

            $lead->source_revision = (int) $data['revision'];

            if ($data['archived']) {
                $lead->upstream_archived_at ??= $now;
                $lead->source_archived_at = $lead->local_deleted_at ?? $lead->upstream_archived_at;
                $lead->save();

                return [
                    'renewal_lead_id' => $lead->id,
                    'result' => 'archived',
                ];
            }

            $lead->fill($data['customer']);
            // A manual CRM deletion must survive future upstream snapshots.
            // The local marker is not part of the upstream customer payload.
            $lead->upstream_archived_at = null;
            $lead->source_archived_at = $lead->local_deleted_at;
            $lead->save();

            $rows = [];

            foreach ($data['packages'] as $package) {
                $rows[] = $package + [
                    'renewal_lead_id' => $lead->id,
                    'source_removed_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($rows, 100) as $chunk) {
                DB::table('renewal_leads_packages')->upsert(
                    $chunk,
                    ['renewal_lead_id', 'postimage_user_package_id'],
                    [
                        'postimage_package_id', 'package_name', 'package_description',
                        'package_price', 'package_duration', 'start_date', 'expiry_date',
                        'package_status', 'selling_price', 'invoice_url',
                        'source_created_at', 'source_updated_at',
                        'source_package_deleted_at', 'source_removed_at', 'updated_at',
                    ]
                );
            }

            $packageIds = array_column($data['packages'], 'postimage_user_package_id');

            $lead->packages()
                ->whereNull('source_removed_at')
                ->whereIntegerNotInRaw('postimage_user_package_id', $packageIds)
                ->update(['source_removed_at' => $now]);

            return [
                'renewal_lead_id' => $lead->id,
                'result' => 'synced',
                'package_count' => count($packageIds),
            ];
        }, 3);

        return response()->json(['ok' => true] + $result);
    }

    private function snapshotRules(): array
    {
        $text = ['present', 'nullable', 'string', 'max:255'];
        $date = ['present', 'nullable', 'date_format:Y-m-d'];
        $timestamp = ['present', 'nullable', 'date_format:Y-m-d H:i:s'];

        $customerKeys = [
            'name', 'business_name', 'email', 'phone', 'phone1', 'change_number',
            'country', 'state', 'city', 'pin', 'address', 'gst_number',
            'start_date', 'end_date', 'customer_status',
        ];

        $packageKeys = [
            'postimage_user_package_id', 'postimage_package_id',
            'package_name', 'package_description', 'package_price', 'package_duration',
            'start_date', 'expiry_date', 'package_status', 'selling_price', 'invoice_url',
            'source_created_at', 'source_updated_at', 'source_package_deleted_at',
        ];

        return [
            'customer' => ['required', 'array:'.implode(',', $customerKeys)],
            'customer.name' => $text,
            'customer.business_name' => $text,
            'customer.email' => $text,
            'customer.phone' => $text,
            'customer.phone1' => $text,
            'customer.change_number' => $text,
            'customer.country' => $text,
            'customer.state' => $text,
            'customer.city' => $text,
            'customer.pin' => $text,
            'customer.address' => ['present', 'nullable', 'string'],
            'customer.gst_number' => $text,
            'customer.start_date' => $date,
            'customer.end_date' => $date,
            'customer.customer_status' => ['present', 'nullable', 'in:0,1,new,inactive'],

            'packages' => ['present', 'array', 'list'],
            'packages.*' => ['required', 'array:'.implode(',', $packageKeys)],
            'packages.*.postimage_user_package_id' => ['required', 'integer', 'min:1', 'distinct'],
            'packages.*.postimage_package_id' => ['required', 'integer', 'min:1'],
            'packages.*.package_name' => $text,
            'packages.*.package_description' => ['present', 'nullable', 'string'],
            'packages.*.package_price' => ['present', 'nullable', 'numeric', 'between:-999999.99,999999.99'],
            'packages.*.package_duration' => ['present', 'nullable', 'integer'],
            'packages.*.start_date' => ['required', 'date_format:Y-m-d'],
            'packages.*.expiry_date' => ['required', 'date_format:Y-m-d'],
            'packages.*.package_status' => ['present', 'nullable', 'in:0,1'],
            'packages.*.selling_price' => $text,
            'packages.*.invoice_url' => $text,
            'packages.*.source_created_at' => $timestamp,
            'packages.*.source_updated_at' => $timestamp,
            'packages.*.source_package_deleted_at' => $timestamp,
        ];
    }
}