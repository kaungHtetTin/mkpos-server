<?php

namespace App\Http\Controllers\Office;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BusinessStorefrontController extends Controller
{
    public function __invoke(Request $request, int $businessId): array
    {
        $data = $request->validate(['storefront_enabled' => ['required', 'boolean']]);

        return DB::transaction(function () use ($businessId, $data) {
            $query = DB::table('storefront_settings')->where('business_id', $businessId);
            abort_unless((clone $query)->lockForUpdate()->first(), 404, 'This business has not set up its storefront.');
            (clone $query)->update(['storefront_enabled' => $data['storefront_enabled'], 'updated_at' => now()]);
            $storefront = (array) $query->first(['slug', 'display_name', 'storefront_enabled', 'marketplace_enabled', 'marketplace_suspended', 'marketplace_suspension_reason']);
            foreach (['storefront_enabled', 'marketplace_enabled', 'marketplace_suspended'] as $field) {
                $storefront[$field] = (bool) $storefront[$field];
            }

            return ['ok' => true, 'storefront' => $storefront];
        });
    }
}
