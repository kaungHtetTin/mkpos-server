<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AiConversationAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MobileSafetyController extends Controller
{
    public function deletion(Request $request): array
    {
        return $this->queue($request, 'Account deletion request', 'Verify identity and ownership before deleting the account and associated data. Confirm the outcome with the registered account holder.');
    }

    public function assistant(Request $request, string $conversation, int $message): array
    {
        app(AiConversationAccess::class)->find($request->user('web'), $conversation);
        $reply = DB::table('ai_messages')->where('conversation_id', $conversation)
            ->where('id', $message)->where('role', 'assistant')->first();
        abort_unless($reply, 404);

        return $this->queue($request, "Reported AI reply #$message", $reply->body);
    }

    public function chat(Request $request, string $uuid, int $id): array
    {
        $message = DB::table('shop_chat_messages as m')->join('shop_chat_threads as t', 't.id', '=', 'm.thread_id')
            ->where('t.business_id', $request->user('web')->business_id)->where('t.uuid', $uuid)
            ->where('m.id', $id)->first(['m.body', 'm.sender']);
        abort_unless($message, 404);

        return $this->queue($request, "Reported shop chat #$id", "Thread $uuid, sender ".$message->sender."\n".$message->body);
    }

    public function review(Request $request, int $id): array
    {
        $review = DB::table('shop_reviews')->where('business_id', $request->user('web')->business_id)->where('id', $id)->first();
        abort_unless($review, 404);

        return $this->queue($request, "Reported shop review #$id", $review->comment ?? $review->body ?? "Review #$id");
    }

    // Use the existing Office support queue. Never accept a business ID, actor,
    // report body or arbitrary contact information from a client.
    private function queue(Request $request, string $title, ?string $text): array
    {
        $actor = $request->user('web');
        return DB::transaction(function () use ($actor, $title, $text) {
            $user = DB::table('users')->where('id', $actor->id)->where('business_id', $actor->business_id)
                ->where('is_active', true)->lockForUpdate()->first();
            abort_unless($user, 403);
            $identity = ['user_id' => $user->id, 'business_id' => $user->business_id, 'source' => 'mobile_safety', 'title' => $title];
            $id = DB::table('error_reports')->where($identity)->whereIn('status', ['open', 'in_review'])->value('id');
            if (! $id) {
                $id = DB::table('error_reports')->insertGetId($identity + [
                    'app' => 'business_mobile', 'priority' => 'high', 'status' => 'open',
                    'description' => mb_substr(trim((string) $text) ?: $title, 0, 4000),
                    'screenshots' => '[]', 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
            }

            return ['id' => $id];
        });
    }
}
