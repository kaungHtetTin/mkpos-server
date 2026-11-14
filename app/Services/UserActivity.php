<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class UserActivity
{
    public function record(string $audience, int $id): void
    {
        $now = now();
        $key = 'analytics:day:'.$audience.':'.$id.':'.$now->toDateString();
        try {
            if (Cache::has($key)) return;
            DB::table('user_activity_days')->insertOrIgnore(['audience' => $audience, 'user_id' => $id, 'day' => $now->toDateString()]);
            Cache::put($key, true, $now->copy()->endOfDay());
        } catch (\Throwable $error) {
            // Analytics must never prevent normal use, including during rolling deployment.
            report($error);
        }
    }
}
