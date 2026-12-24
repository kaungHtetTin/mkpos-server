<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class CustomerAccountDeletion
{
    public static function key(int $id): string
    {
        return hash_hmac('sha256', 'shop-customer-delete:'.$id, config('app.key'));
    }

    /** Only called after the customer and their one-time code are locked and verified. */
    public function erase(\stdClass $customer): void
    {
        abort_unless(DB::transactionLevel() > 0, 403);
        $id = (int) $customer->id;
        $files = [];
        if (preg_match('#^platform-customer-avatars/[a-f0-9-]+\.jpg$#D', $customer->avatar_path ?? '')) {
            $files[] = $customer->avatar_path;
        }
        $threads = DB::table('shop_chat_threads')->where('platform_customer_id', $id)
            ->orderBy('id')->lockForUpdate()->pluck('business_id', 'id');
        if ($threads->isNotEmpty()) {
            $runs = DB::table('sales_ai_runs')->whereIn('thread_id', $threads->keys());
            abort_if((clone $runs)->where('status', 'processing')->lockForUpdate()->first(), 409,
                'A shop is preparing a reply. Try again when it finishes.');
            foreach (DB::table('shop_chat_messages')->whereIn('thread_id', $threads->keys())
                ->whereNotNull('image_path')->get(['thread_id', 'image_path']) as $message) {
                $business = (int) $threads[$message->thread_id];
                if (preg_match("#^shop-chat-images/$business/[a-f0-9-]+\.webp$#D", $message->image_path)) {
                    $files[] = $message->image_path;
                }
            }
            DB::table('sales_telegram_outbox')->whereIn('thread_id', $threads->keys())->delete();
            DB::table('sales_telegram_conversations')->whereIn('thread_id', $threads->keys())->delete();
            $runs->delete();
        }
        foreach (['mcp_support_tokens', 'mcp_support_actions', 'mcp_support_evidence'] as $table) {
            DB::table($table)->where('actor_type', 'customer')->where('actor_id', $id)->delete();
        }
        DB::table('password_reset_otps')->whereIn('key', [
            self::key($id), hash_hmac('sha256', 'customer:'.strtolower(trim($customer->email)), config('app.key')),
        ])->delete();
        DB::table('user_activity_days')->where('audience', 'customers')->where('user_id', $id)->delete();
        DB::table('shop_customer_controls')->where('customer_key', 'account:'.$id)->where('blocked', false)->delete();

        // FK cascades remove all customer tokens, addresses, favorites, alerts,
        // chat, reviews and Telegram links. Orders keep the merchant's snapshot
        // and SET NULL on the customer link. Never delete a POS customer by email.
        abort_unless(DB::table('platform_customers')->where('id', $id)->delete() === 1, 409);
        DB::afterCommit(function () use ($files) {
            foreach (array_unique($files) as $path) {
                try {
                    if (Storage::disk('local')->delete($path)) continue;
                } catch (Throwable) {
                    // The account is already deleted. Log the file for a retry.
                }
                Log::warning('Customer file cleanup failed', ['path' => $path]);
            }
        });
    }
}
