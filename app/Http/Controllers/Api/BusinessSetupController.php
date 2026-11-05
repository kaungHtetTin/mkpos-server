<?php

namespace App\Http\Controllers\Api;

use App\Services\AccessService;
use App\Services\BusinessProfile;
use App\Services\ProductWriter;
use App\Support\BusinessLogo;
use App\Tenancy\TenantContext;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BusinessSetupController extends ApiController
{
    public const KEY = 'business_setup_v1';

    private function progress(): ?array
    {
        $value = DB::table('settings')->where('key', self::KEY)->value('value');
        return $value ? json_decode($value, true) : null;
    }

    public function show(Request $request): array
    {
        $id = app(TenantContext::class)->requireId();
        $business = DB::table('businesses')->where('id', $id)->first();
        $stored = DB::table('settings')->whereIn('key', ['shop_name', 'shop_address', 'shop_phone', 'currency', 'payment_methods', BusinessLogo::SETTING_KEY])->pluck('value', 'key');
        return [
            'progress' => $this->progress(),
            'receipt_logo_data_url' => BusinessLogo::dataUrl((string) ($stored[BusinessLogo::SETTING_KEY] ?? '')),
            'business' => array_intersect_key((array) $business, array_flip(['id', 'name', 'slug', 'status', 'timezone', 'currency'])),
            'basics' => ['name' => $business->name, 'address' => $stored['shop_address'] ?? '', 'phone' => $stored['shop_phone'] ?? '', 'currency' => $stored['currency'] ?? $business->currency, 'timezone' => $business->timezone ?: 'Asia/Yangon'],
            'payment_methods' => array_values(array_filter(array_map('trim', explode(',', $stored['payment_methods'] ?? 'Cash')))),
            'product_count' => DB::table('products')->where('is_active', true)->count(),
            'can_products' => in_array('products', app(AccessService::class)->permissions($request->user('web')), true),
            'can_sell' => in_array('sell', app(AccessService::class)->permissions($request->user('web')), true),
            'currency_locked' => DB::table('sales')->exists() || DB::table('purchases')->exists(),
            'timezones' => DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),
        ];
    }

    public function update(Request $request): array
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['start', 'basics', 'payments', 'finish'])],
            'name' => ['required_if:action,basics', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
            'phone' => ['nullable', 'string', 'max:50'],
            'currency' => ['required_if:action,basics', 'string', 'max:20'],
            'timezone' => ['required_if:action,basics', 'string', Rule::in(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC))],
            'payment_methods' => ['required_if:action,payments', 'array', 'min:1', 'max:20'],
            'payment_methods.*' => ['required', 'string', 'max:50', 'not_regex:/,/'],
            'product_choice' => ['sometimes', Rule::in(['add', 'import', 'later'])],
        ]);
        DB::transaction(function () use ($data) {
            $id = app(TenantContext::class)->requireId();
            $business = DB::table('businesses')->where('id', $id)->lockForUpdate()->first();
            $progress = $this->progress();
            if ($data['action'] === 'start') {
                $progress = $progress ?? ['version' => 1, 'step' => 1, 'status' => 'pending'];
                if ($progress['status'] === 'complete') $progress['step'] = 4;
            } else {
                abort_unless($progress, 409, 'Start business setup before saving a slide.');
                if ($data['action'] === 'basics') {
                    if ($data['currency'] !== $business->currency && (DB::table('sales')->exists() || DB::table('purchases')->exists())) {
                        throw ValidationException::withMessages(['currency' => 'Currency cannot change after sales or purchases have been recorded.']);
                    }
                    $profile = ['shop_name' => $data['name'], 'currency' => $data['currency']];
                    if (array_key_exists('address', $data)) $profile['shop_address'] = $data['address'];
                    if (array_key_exists('phone', $data)) $profile['shop_phone'] = $data['phone'];
                    app(BusinessProfile::class)->update($id, $profile);
                    DB::table('businesses')->where('id', $id)->update(['timezone' => $data['timezone'], 'updated_at' => now()]);
                    $progress['step'] = max(2, $progress['step']);
                } elseif ($data['action'] === 'payments') {
                    abort_if($progress['step'] < 2, 409, 'Save business basics first.');
                    $methods = array_values(array_unique(array_filter(array_map('trim', $data['payment_methods']))));
                    if (! in_array('Cash', $methods, true)) throw ValidationException::withMessages(['payment_methods' => 'Keep Cash enabled as the default payment method.']);
                    DB::table('settings')->updateOrInsert(['key' => 'payment_methods'], ['value' => implode(',', $methods)]);
                    $progress['step'] = max(3, $progress['step']);
                } else {
                    abort_if($progress['step'] < 3, 409, 'Save business basics and payments first.');
                    $progress = array_merge($progress, ['step' => 4, 'status' => 'complete', 'completed_at' => now()->toIso8601String(), 'product_choice' => $data['product_choice'] ?? 'later']);
                }
            }
            DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($progress)]);
        });
        return $this->show($request);
    }

    public function product(Request $request): array
    {
        $writer = app(ProductWriter::class);
        $data = $writer->validate($request);
        DB::transaction(function () use ($request, $writer, $data) {
            DB::table('businesses')->where('id', app(TenantContext::class)->requireId())->lockForUpdate()->first();
            $progress = $this->progress();
            abort_unless($progress && $progress['step'] >= 3, 409, 'Save business basics and payments first.');
            // Retrying a successful slide must not create the first product twice.
            if (empty($progress['product_id'])) $progress['product_id'] = $writer->create($data, (int) $request->user('web')->id);
            $progress['product_choice'] = 'add';
            DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($progress)]);
        });
        return $this->show($request);
    }
}
