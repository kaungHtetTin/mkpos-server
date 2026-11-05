<?php

namespace App\Http\Controllers\Ecommerce;

use App\Http\Controllers\Controller;
use App\Services\ShopConfiguration;
use App\Services\ShopSetupProgress;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OwnerLocationController extends Controller
{
    private const SETUP_KEY = 'shop_setup_v1';
    public function __construct(private TenantContext $tenant) {}

    public function show(): array
    {
        $id = $this->tenant->requireId();
        $location = DB::table('shop_owner_locations')->where('business_id', $id)->first();
        $progress = DB::table('settings')->where('business_id', $id)->where('key', self::SETUP_KEY)->value('value');
        if ($location && (json_decode($progress ?: 'null', true)['status'] ?? null) !== 'pending' && !app(ShopConfiguration::class)->exists($id)) {
            // Eligibility depends on actual shop data, including shops with an older approved location.
            DB::table('settings')->updateOrInsert(['business_id' => $id, 'key' => self::SETUP_KEY], ['value' => json_encode(['status' => 'pending', 'step' => 1, 'version' => 2])]);
            $progress = DB::table('settings')->where('business_id', $id)->where('key', self::SETUP_KEY)->value('value');
        }
        return ['submitted' => $location !== null, 'setup' => ShopSetupProgress::normalize($progress ? json_decode($progress, true) : null), 'location' => $location ? [
            'latitude' => (float) $location->latitude, 'longitude' => (float) $location->longitude,
            'accuracy' => (float) $location->accuracy,
            'captured_at' => $location->captured_at ? \Carbon\CarbonImmutable::parse($location->captured_at, 'UTC')->toIso8601String() : null,
        ] : null];
    }

    public function store(Request $request): array
    {
        abort_unless($request->user('web')->role === 'owner', 403, 'Only the business owner can submit the shop location.');
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['required', 'numeric', 'min:0', 'max:100000000'],
        ]);
        DB::transaction(function () use ($request, $data) {
            $id = $this->tenant->requireId();
            DB::table('businesses')->where('id', $id)->lockForUpdate()->firstOrFail();
            DB::table('shop_owner_locations')->updateOrInsert(['business_id' => $id], $data + [
                'owner_id' => $request->user('web')->id, 'captured_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        return $this->show();
    }

    public function setup(Request $request): array
    {
        abort_unless($request->user('web')->role === 'owner', 403, 'Only the business owner can complete shop setup.');
        $data = $request->validate(['status' => ['required', 'in:pending,complete'], 'step' => ['required', 'integer', 'min:1', 'max:7'], 'version' => ['sometimes', 'integer', 'in:1,2']]);
        $data = ShopSetupProgress::normalize($data);
        return DB::transaction(function () use ($data) {
            $id = $this->tenant->requireId();
            DB::table('businesses')->where('id', $id)->lockForUpdate()->firstOrFail();
            $row = DB::table('settings')->where('business_id', $id)->where('key', self::SETUP_KEY)->first();
            abort_unless($row, 409, 'This shop does not require setup.');
            $progress = ShopSetupProgress::normalize(json_decode($row->value, true));
            // A delayed progress request must never reopen a completed wizard.
            if (($progress['status'] ?? null) !== 'complete') {
                $progress = ['status' => $data['status'], 'step' => $data['status'] === 'complete' ? 7 : $data['step'], 'version' => 2];
                DB::table('settings')->where('business_id', $id)->where('key', self::SETUP_KEY)->update(['value' => json_encode($progress)]);
            }
            return ['setup' => $progress];
        });
    }
}
