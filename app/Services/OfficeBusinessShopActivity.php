<?php

namespace App\Services;

use App\Support\AppTime;
use Illuminate\Support\Facades\DB;

class OfficeBusinessShopActivity
{
    public function snapshot(int $businessId, int $days = 30, int $page = 1, int $perPage = 10): array
    {
        abort_unless(DB::table('businesses')->where('id', $businessId)->exists(), 404, 'Business not found.');
        $to = now();
        $from = $to->copy()->subDays($days);
        $orders = DB::table('ecommerce_orders')->where('business_id', $businessId);
        $periodOrders = (clone $orders)->whereBetween('created_at', [$from, $to]);
        $statuses = (clone $periodOrders)->select('status')->selectRaw('COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $total = (int) $statuses->sum();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $messages = DB::table('shop_chat_messages as message')
            ->join('shop_chat_threads as thread', 'thread.id', '=', 'message.thread_id')->where('thread.business_id', $businessId);
        $messageCounts = (clone $messages)->whereBetween('message.created_at', [$from, $to])->select('message.sender')
            ->selectRaw('COUNT(*) as total')->groupBy('message.sender')->pluck('total', 'message.sender');
        $reviews = DB::table('shop_reviews')->where('business_id', $businessId);
        $reviewSummary = (clone $reviews)->whereBetween('created_at', [$from, $to])->selectRaw('COUNT(*) as total, AVG(rating) as rating')->first();
        $reports = DB::table('shop_reports')->where('business_id', $businessId);
        $publications = DB::table('ecommerce_product_settings as publication')
            ->join('products as product', function ($join) {
                $join->on('product.id', '=', 'publication.product_id')->on('product.business_id', '=', 'publication.business_id');
            })->where('publication.business_id', $businessId);
        $storefront = DB::table('storefront_settings')->where('business_id', $businessId)->first();

        return [
            'business_id' => $businessId, 'days' => $days,
            'period' => ['from' => AppTime::iso($from), 'to' => AppTime::iso($to)], 'as_of' => AppTime::iso($to),
            'period_summary' => [
                'orders' => $total, 'completed' => (int) ($statuses['completed'] ?? 0),
                'cancelled' => (int) ($statuses['cancelled'] ?? 0), 'expired' => (int) ($statuses['expired'] ?? 0),
                'customer_messages' => (int) ($messageCounts['customer'] ?? 0), 'shop_replies' => (int) ($messageCounts['owner'] ?? 0),
                'reviews' => (int) $reviewSummary->total,
                'average_rating' => $reviewSummary->rating === null ? null : round((float) $reviewSummary->rating, 1),
                'reports' => (clone $reports)->whereBetween('created_at', [$from, $to])->count(),
            ],
            // These are current totals across all dates, independent of the selected activity window.
            'current' => [
                'published_products' => (clone $publications)->where('publication.published', true)->count(),
                'published_with_stock' => (clone $publications)->where('publication.published', true)->where('product.stock', '>', 0)->count(),
                'open_orders' => (clone $orders)->whereIn('status', ['pending', 'accepted', 'packing', 'ready_for_pickup', 'dispatched', 'return_pending'])->count(),
                'payment_review' => (clone $orders)->where('payment_status', 'proof_submitted')->count(),
                'refund_pending' => (clone $orders)->where('payment_status', 'refund_pending')->count(),
                'unresolved_reports' => (clone $reports)->whereIn('status', ['open', 'in_review'])->count(),
                'accepting_orders' => (bool) ($storefront->accepting_orders ?? false),
            ],
            'latest' => [
                'order_at' => AppTime::iso((clone $orders)->max('created_at')),
                'customer_message_at' => AppTime::iso((clone $messages)->where('message.sender', 'customer')->max('message.created_at')),
                'shop_reply_at' => AppTime::iso((clone $messages)->where('message.sender', 'owner')->max('message.created_at')),
                'review_at' => AppTime::iso((clone $reviews)->max('created_at')),
                'report_at' => AppTime::iso((clone $reports)->max('created_at')),
                'catalog_update_at' => AppTime::iso((clone $publications)->max('publication.updated_at')),
                'storefront_update_at' => AppTime::iso($storefront->updated_at ?? null),
            ],
            'orders' => [
                'items' => (clone $periodOrders)->orderByDesc('created_at')->orderByDesc('id')->offset(($page - 1) * $perPage)->limit($perPage)
                    ->get(['id', 'reference', 'status', 'payment_status', 'total', 'currency', 'created_at'])
                    ->map(function ($order) { $order->created_at = AppTime::iso($order->created_at); return $order; })->all(),
                'total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $lastPage,
            ],
        ];
    }
}
