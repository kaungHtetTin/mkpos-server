<?php

namespace App\Services;

use App\Support\AppTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OfficeBusinessProducts
{
    public function listing(int $businessId, array $filters): array
    {
        $business = DB::table('businesses')->where('id', $businessId)->first(['id', 'name', 'currency']);
        abort_unless($business, 404, 'Business not found.');
        $columns = Schema::getColumnListing('products');
        $summary = DB::table('products')->where('business_id', $businessId)
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END), 0) as active')->first();
        $sales = DB::table('sale_items as item')->join('sales as sale', function ($join) {
            $join->on('sale.id', '=', 'item.sale_id')->on('sale.business_id', '=', 'item.business_id');
        })->where('item.business_id', $businessId)->where('sale.business_id', $businessId)
            ->where('sale.status', 'completed')->whereNull('sale.voided_at')
            ->groupBy('item.product_id')->select('item.product_id')
            ->selectRaw('COUNT(DISTINCT sale.id) as all_time_sale_count, SUM(item.quantity) as all_time_quantity_sold, SUM(item.foc_quantity) as all_time_foc_quantity, MAX(sale.created_at) as last_sold_at');
        // Query builder deliberately includes inactive (soft-deleted) products.
        $query = DB::table('products as product')->where('product.business_id', $businessId)
            ->leftJoinSub($sales, 'sales_summary', 'sales_summary.product_id', '=', 'product.id');
        if ($search = trim((string) ($filters['q'] ?? ''))) {
            $query->where(function ($where) use ($search) {
                foreach (['name', 'sku', 'barcode', 'category'] as $column) $where->orWhere("product.$column", 'like', "%$search%");
                if (ctype_digit($search)) $where->orWhere('product.id', (int) $search);
            });
        }
        $status = $filters['status'] ?? 'all';
        if ($status !== 'all') $query->where('product.is_active', $status === 'active');
        $total = (clone $query)->count();
        $perPage = (int) ($filters['per_page'] ?? 25);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min((int) ($filters['page'] ?? 1), $lastPage);
        [$sort, $direction] = match ($filters['sort'] ?? 'name_asc') {
            'name_desc' => ['product.name', 'desc'],
            'sales_desc' => ['all_time_sale_count', 'desc'],
            'stock_desc' => ['product.stock', 'desc'],
            'newest' => ['product.created_at', 'desc'],
            default => ['product.name', 'asc'],
        };
        $items = $query->select('product.*')->selectRaw('COALESCE(sales_summary.all_time_sale_count, 0) as all_time_sale_count, COALESCE(sales_summary.all_time_quantity_sold, 0) as all_time_quantity_sold, COALESCE(sales_summary.all_time_foc_quantity, 0) as all_time_foc_quantity, sales_summary.last_sold_at')
            ->orderBy($sort, $direction)->orderBy('product.id')->offset(($page - 1) * $perPage)->limit($perPage)->get();
        $ids = $items->pluck('id');
        $prices = DB::table('product_prices')->where('business_id', $businessId)->whereIn('product_id', $ids)->orderBy('name')->get()->groupBy('product_id');
        $online = DB::table('ecommerce_product_settings')->where('business_id', $businessId)->whereIn('product_id', $ids)->get()->keyBy('product_id');
        $categories = Schema::hasTable('marketplace_product_categories')
            ? DB::table('marketplace_product_categories')->where('business_id', $businessId)->whereIn('product_id', $ids)->get()->keyBy('product_id') : collect();
        $items = $items->map(function ($row) use ($columns, $prices, $online, $categories) {
            $product = (array) $row;
            foreach ($columns as $column) if (str_ends_with($column, '_at')) $product[$column] = AppTime::iso($product[$column]);
            $product['is_active'] = (bool) $product['is_active'];
            $product['all_time_sale_count'] = (int) $product['all_time_sale_count'];
            $product['all_time_quantity_sold'] = (float) $product['all_time_quantity_sold'];
            $product['all_time_foc_quantity'] = (float) $product['all_time_foc_quantity'];
            $product['last_sold_at'] = AppTime::iso($product['last_sold_at']);
            $product['prices'] = ($prices[$row->id] ?? collect())->values()->all();
            $product['online_settings'] = $online[$row->id] ?? null;
            $product['marketplace_category_link'] = $categories[$row->id] ?? null;
            return $product;
        })->all();

        return ['business' => (array) $business, 'product_fields' => $columns, 'items' => $items,
            'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $lastPage,
            'summary' => ['total' => (int) $summary->total, 'active' => (int) $summary->active, 'inactive' => (int) $summary->total - (int) $summary->active],
            'sales_definition' => 'Distinct completed, non-voided sales containing this product, across all dates and POS/online channels. Units and free-of-charge units are in the product base unit.',
            'status_definition' => 'Inactive includes soft-deleted products. Deletion is recorded by is_active=false; a separate deletion timestamp is not stored.',
        ];
    }
}
