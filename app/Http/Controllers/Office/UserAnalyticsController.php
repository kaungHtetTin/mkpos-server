<?php

namespace App\Http\Controllers\Office;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserAnalyticsController extends Controller
{
    public function __invoke(Request $request): array
    {
        $input = $request->validate([
            'days' => ['sometimes', 'integer', Rule::in([7, 30, 90])],
            'audience' => ['sometimes', Rule::in(['business', 'customers'])],
        ]);
        $days = (int) ($input['days'] ?? 30);
        $audience = $input['audience'] ?? 'business';
        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $start = $today->subDays($days - 1);
        $end = $today->addDay();
        $previous = $start->subDays($days);
        $table = $audience === 'business' ? 'users' : 'platform_customers';
        $accounts = DB::table($table);
        // Group in the same timezone as SQL timestamps. Bound all trend queries.
        $registrations = (clone $accounts)->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')->groupByRaw('DATE(created_at)')->pluck('total', 'day');
        $activity = DB::table('user_activity_days')->where('audience', $audience);
        $daily = (clone $activity)->whereBetween('day', [$start->toDateString(), $today->toDateString()])
            ->selectRaw('day, COUNT(*) as total')->groupBy('day')->pluck('total', 'day');
        $unique = fn ($from, $to) => (clone $activity)->whereBetween('day', [$from->toDateString(), $to->toDateString()])->distinct()->count('user_id');
        $new = (int) $registrations->sum();
        $previousNew = (clone $accounts)->where('created_at', '>=', $previous)->where('created_at', '<', $start)->count();
        $active = $unique($start, $today);
        $previousActive = $unique($previous, $start->subDay());
        $rows = [];
        $cumulative = (clone $accounts)->where('created_at', '<', $start)->count();
        for ($i = 0; $i < $days; $i++) {
            $day = $start->addDays($i)->toDateString();
            $cumulative += (int) ($registrations[$day] ?? 0);
            $rows[] = ['day' => $day, 'registered' => (int) ($registrations[$day] ?? 0), 'active' => (int) ($daily[$day] ?? 0), 'total' => $cumulative];
        }
        $enabled = (clone $accounts)->where('is_active', true)->count();
        $total = (clone $accounts)->count();
        $dau = $unique($today, $today);
        $mau = $unique($today->subDays(29), $today);
        return [
            'audience' => $audience, 'days' => $days, 'timezone' => config('app.timezone'),
            'from' => $start->toDateString(), 'to' => $today->toDateString(),
            'tracking_since' => (clone $activity)->min('day'),
            'summary' => ['total' => $total, 'enabled' => $enabled, 'disabled' => $total - $enabled,
                'registered' => $new, 'previous_registered' => $previousNew,
                'active' => $active, 'previous_active' => $previousActive,
                'dau' => $dau, 'wau' => $unique($today->subDays(6), $today), 'mau' => $mau,
                'stickiness' => $mau ? round($dau / $mau * 100, 1) : null],
            'daily' => $rows,
        ];
    }
}
