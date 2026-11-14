<?php

namespace App\Http\Controllers\Office;

use App\Http\Controllers\Controller;
use App\Services\OfficeBusinessIndex;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ShopDistributionController extends Controller
{
    public function __invoke(Request $request): array
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'location' => ['sometimes', Rule::in(['all', 'located', 'missing'])],
            'shop' => ['sometimes', Rule::in(['all', 'enabled', 'disabled'])],
            'marketplace' => ['sometimes', Rule::in(['all', 'enabled', 'disabled', 'suspended'])],
            'orders' => ['sometimes', Rule::in(['all', 'open', 'closed'])],
            'access' => ['sometimes', Rule::in(['all', 'paid', 'unpaid', 'trial', 'expired', 'cancelled', 'scheduled', 'none'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $valid = 'l.latitude BETWEEN -90 AND 90 AND l.longitude BETWEEN -180 AND 180';
        $query = DB::table('businesses as b')
            ->leftJoin('storefront_settings as sf', 'sf.business_id', '=', 'b.id')
            ->leftJoinSub(app(OfficeBusinessIndex::class)->accessQuery(), 'billing', 'billing.id', '=', 'b.id')
            ->leftJoin('shop_owner_locations as l', 'l.business_id', '=', 'b.id');
        foreach (['shop_name' => 'sn', 'shop_address' => 'sa', 'shop_phone' => 'sp'] as $key => $alias) {
            $query->leftJoin('settings as '.$alias, fn ($join) => $join->on($alias.'.business_id', '=', 'b.id')->where($alias.'.key', $key));
        }
        if ($search = trim($data['q'] ?? '')) {
            $query->where(function ($filter) use ($search) {
                foreach (['b.name', 'sn.value', 'sa.value', 'sp.value'] as $column) {
                    $filter->orWhere($column, 'like', '%'.$search.'%');
                }
            });
        }
        $shopEnabled = 'COALESCE(sf.storefront_enabled, 0)';
        $marketplace = "CASE WHEN COALESCE(sf.marketplace_enabled, 0) = 0 THEN 'disabled' WHEN COALESCE(sf.marketplace_suspended, 0) = 1 THEN 'suspended' ELSE 'enabled' END";
        $ordersOpen = "($shopEnabled = 1 AND COALESCE(sf.accepting_orders, 0) = 1 AND (sf.closed_until IS NULL OR sf.closed_until <= ?))";
        $utcNow = now('UTC');
        if (($data['shop'] ?? 'all') !== 'all') {
            $query->whereRaw("$shopEnabled = ?", [$data['shop'] === 'enabled' ? 1 : 0]);
        }
        if (($data['marketplace'] ?? 'all') !== 'all') {
            $query->whereRaw("($marketplace) = ?", [$data['marketplace']]);
        }
        if (($data['orders'] ?? 'all') !== 'all') {
            $query->whereRaw(($data['orders'] === 'closed' ? 'NOT ' : '').$ordersOpen, [$utcNow]);
        }
        if (($data['access'] ?? 'all') !== 'all') {
            $query->where('billing.access_state', $data['access'] === 'unpaid' ? '<>' : '=', $data['access'] === 'unpaid' ? 'paid' : $data['access']);
        }
        $summaryRow = (clone $query)->selectRaw("COUNT(*) as total, COALESCE(SUM(CASE WHEN $valid THEN 1 ELSE 0 END), 0) as located")->first();
        $summary = ['total' => (int) $summaryRow->total, 'located' => (int) $summaryRow->located,
            'missing' => (int) $summaryRow->total - (int) $summaryRow->located];
        if (($data['location'] ?? 'all') === 'located') {
            $query->whereRaw($valid);
        } elseif (($data['location'] ?? 'all') === 'missing') {
            $query->whereRaw("CASE WHEN $valid THEN 0 ELSE 1 END = 1");
        }
        $total = (clone $query)->count();
        $perPage = (int) ($data['per_page'] ?? 25);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min((int) ($data['page'] ?? 1), $lastPage);
        $fields = ['b.id', 'b.name as business_name', 'b.status', 'sn.value as display_name', 'sa.value as address', 'sp.value as phone', 'l.accuracy', 'l.captured_at', 'billing.access_state'];
        $query->select($fields)->selectRaw("CASE WHEN $valid THEN l.latitude END as latitude, CASE WHEN $valid THEN l.longitude END as longitude")
            ->selectRaw("$shopEnabled as shop_enabled, ($marketplace) as marketplace_status, $ordersOpen as orders_open", [$utcNow]);
        $serialize = fn ($row) => [...(array) $row, 'id' => (int) $row->id,
            'shop_enabled' => (bool) $row->shop_enabled, 'orders_open' => (bool) $row->orders_open,
            'latitude' => $row->latitude === null ? null : (float) $row->latitude,
            'longitude' => $row->longitude === null ? null : (float) $row->longitude];
        $items = (clone $query)->orderBy('b.name')->orderBy('b.id')->offset(($page - 1) * $perPage)->limit($perPage)->get()->map($serialize)->all();
        // Keep the overview bounded. Every shop remains accessible through the paginated list.
        $mapLimit = 1000;
        $mapQuery = (clone $query)->whereRaw($valid);
        $mapTotal = (clone $mapQuery)->count();
        $points = $mapQuery->orderBy('b.id')->limit($mapLimit)->get()->map($serialize)->all();

        return compact('items', 'total', 'page', 'summary', 'points') + [
            'per_page' => $perPage, 'last_page' => $lastPage, 'map_total' => $mapTotal, 'map_limit' => $mapLimit,
        ];
    }
}
