<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RecordOperation
{
    private static function key(Request $request, string $uuid): array
    {
        $user = $request->user('web');

        return ['business_id' => $user->business_id, 'user_id' => $user->id, 'request_id' => $uuid];
    }

    public function handle(Request $request, Closure $next)
    {
        $uuid = $request->input('operation_uuid');
        if ($uuid === null) {
            return $next($request);
        }
        abort_unless(is_string($uuid) && Str::isUuid($uuid), 422, 'Invalid operation ID.');
        $key = self::key($request, $uuid);
        $operation = $request->method().' '.$request->path();

        // Reserve and confirm inside the same transaction as the business write.
        return DB::transaction(function () use ($key, $operation, $request, $next) {
            try {
                DB::table('operation_receipts')->insert($key + ['operation' => $operation]);
            } catch (UniqueConstraintViolationException $e) {
                return response()->json(['message' => 'Already submitted. Check status.', 'code' => 'operation_exists'], 409);
            }
            $response = $next($request);
            if (! $response->isSuccessful()) {
                DB::table('operation_receipts')->where($key)->delete();
                return $response;
            }
            $id = json_decode($response->getContent(), true)['id'] ?? null;
            abort_unless(is_numeric($id) && $id > 0, 500, 'Missing operation result.');
            DB::table('operation_receipts')->where($key)->update(['record_id' => $id]);

            return $response;
        });
    }

    public function status(Request $request, string $uuid): array
    {
        $row = DB::table('operation_receipts')->where(self::key($request, $uuid))->first();

        return ['confirmed' => $row !== null && $row->record_id !== null, 'id' => $row?->record_id, 'operation' => $row?->operation];
    }
}
