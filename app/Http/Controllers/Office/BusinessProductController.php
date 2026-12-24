<?php

namespace App\Http\Controllers\Office;

use App\Http\Controllers\Controller;
use App\Services\OfficeBusinessProducts;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BusinessProductController extends Controller
{
    public function __invoke(Request $request, int $businessId, OfficeBusinessProducts $products): array
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'status' => ['sometimes', Rule::in(['all', 'active', 'inactive'])],
            'sort' => ['sometimes', Rule::in(['name_asc', 'name_desc', 'sales_desc', 'stock_desc', 'newest'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', Rule::in([10, 25, 50, 100])],
        ]);
        return $products->listing($businessId, $data);
    }
}
