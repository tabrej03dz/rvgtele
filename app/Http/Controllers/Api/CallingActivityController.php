<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class CallingActivityController extends Controller
{
    public function callStarted(Request $request): Response
    {
        $data = $request->validate([
            'activity_at' => ['required', 'integer'],
        ]);

        $now = CarbonImmutable::now(config('app.timezone'));
        $at = CarbonImmutable::createFromTimestamp((int) $data['activity_at'], $now->timezone);

        abort_if(
            $at->lessThan($now->subMinutes(2)) || $at->getTimestamp() > $now->getTimestamp(),
            422,
            'activity_at must be a recent Unix timestamp in seconds.',
        );

        DB::transaction(function () use ($request, $at): void {
            $user = User::query()
                ->whereKey($request->user()->id)
                ->where('is_active', 1)
                ->whereNotNull('company_id')
                ->lockForUpdate()
                ->firstOrFail();

            DB::table('calling_activity_states')->insertOrIgnore(['user_id' => $user->id]);

            DB::table('calling_activity_states')
                ->where('user_id', $user->id)
                ->where(function ($query) use ($at) {
                    $query->whereNull('last_call_activity_at')
                        ->orWhere('last_call_activity_at', '<', $at);
                })
                ->update(['last_call_activity_at' => $at]);
        }, 3);

        return response()->noContent();
    }
}