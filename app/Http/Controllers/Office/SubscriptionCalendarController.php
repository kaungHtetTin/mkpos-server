<?php

namespace App\Http\Controllers\Office;

use App\Http\Controllers\Controller;
use App\Services\OfficeBusinessIndex;
use App\Support\AppTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SubscriptionCalendarController extends Controller
{
    private function query(string $search)
    {
        $owners = DB::table('users')->where('role', 'owner')->groupBy('business_id')->select('business_id')->selectRaw('MIN(id) as owner_id');
        $query = DB::query()->fromSub(app(OfficeBusinessIndex::class)->accessQuery(), 'current_plan')
            ->join('businesses as b', 'b.id', '=', 'current_plan.id')
            ->leftJoinSub($owners, 'owners', 'owners.business_id', '=', 'b.id')
            ->leftJoin('users as owner', 'owner.id', '=', 'owners.owner_id');
        if ($search !== '') {
            $query->where(fn ($filter) => $filter->where('b.name', 'like', '%'.$search.'%')
                ->orWhere('owner.name', 'like', '%'.$search.'%')->orWhere('owner.email', 'like', '%'.$search.'%'));
        }

        return $query;
    }

    private function rules(): array
    {
        return ['q' => ['nullable', 'string', 'max:200'], 'kind' => ['sometimes', Rule::in(['all', 'trial', 'paid'])]];
    }

    public function index(Request $request): array
    {
        $data = $request->validate($this->rules() + ['month' => ['required', 'date_format:Y-m', 'after_or_equal:1900-01', 'before_or_equal:2100-12']]);
        $start = CarbonImmutable::createFromFormat('!Y-m', $data['month'], config('app.timezone'));
        $now = now();
        $query = $this->query(trim($data['q'] ?? ''));
        $counts = (clone $query)->select('current_plan.access_state')->selectRaw('COUNT(*) as total')
            ->groupBy('current_plan.access_state')->pluck('total', 'access_state');
        if (($data['kind'] ?? 'all') !== 'all') $query->where('current_plan.access_type', $data['kind']);
        $days = $query->where('current_plan.ends_at', '>=', $start)->where('current_plan.ends_at', '<', $start->addMonth())
            ->selectRaw('DATE(current_plan.ends_at) as day')
            ->selectRaw("SUM(CASE WHEN current_plan.access_type = 'trial' THEN 1 ELSE 0 END) as trial, SUM(CASE WHEN current_plan.access_type = 'paid' THEN 1 ELSE 0 END) as paid")
            ->groupByRaw('DATE(current_plan.ends_at)')->orderBy('day')->get()->map(fn ($row) => [
                'day' => $row->day, 'trial' => (int) $row->trial, 'paid' => (int) $row->paid, 'total' => (int) $row->trial + (int) $row->paid,
            ])->all();

        return ['month' => $data['month'], 'timezone' => config('app.timezone'), 'today' => $now->format('Y-m-d'),
            'server_now' => $now->copy()->utc()->toISOString(), 'days' => $days,
            'summary' => ['trial' => (int) ($counts['trial'] ?? 0), 'paid' => (int) ($counts['paid'] ?? 0), 'expired' => (int) ($counts['expired'] ?? 0)],
        ];
    }

    public function day(Request $request): array
    {
        $data = $request->validate($this->rules() + ['day' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
            'offset' => ['sometimes', 'integer', 'min:0'], 'limit' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $data['day'], config('app.timezone'));
        $query = $this->query(trim($data['q'] ?? ''))->where('current_plan.ends_at', '>=', $start)->where('current_plan.ends_at', '<', $start->addDay());
        if (($data['kind'] ?? 'all') !== 'all') $query->where('current_plan.access_type', $data['kind']);
        $total = (clone $query)->count();
        $limit = (int) ($data['limit'] ?? 25); $offset = (int) ($data['offset'] ?? 0);
        $items = $query->select('b.id', 'b.name', 'owner.name as owner_name', 'owner.email as owner_email', 'current_plan.plan_name', 'current_plan.access_type', 'current_plan.access_state', 'current_plan.ends_at')
            ->orderBy('current_plan.ends_at')->orderBy('b.id')->offset($offset)->limit($limit)->get()->map(fn ($row) => [
                ...(array) $row, 'id' => (int) $row->id, 'ends_at' => AppTime::iso($row->ends_at),
            ])->all();

        return ['items' => $items, 'total' => $total, 'offset' => $offset, 'limit' => $limit, 'has_more' => $offset + count($items) < $total];
    }
}
