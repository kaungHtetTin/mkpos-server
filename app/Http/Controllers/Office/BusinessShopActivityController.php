<?php

namespace App\Http\Controllers\Office;

use App\Http\Controllers\Controller;
use App\Services\OfficeBusinessShopActivity;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BusinessShopActivityController extends Controller
{
    public function __invoke(Request $request, int $businessId, OfficeBusinessShopActivity $activity): array
    {
        $data = $request->validate([
            'days' => ['sometimes', 'integer', Rule::in([7, 30, 90])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', Rule::in([10, 25, 50, 100])],
        ]);
        return $activity->snapshot($businessId, (int) ($data['days'] ?? 30), (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 10));
    }
}
