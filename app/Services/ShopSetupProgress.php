<?php

namespace App\Services;

class ShopSetupProgress
{
    public static function normalize(?array $progress): ?array
    {
        if (!$progress) return null;
        $step = (int) ($progress['step'] ?? 1);
        if (($progress['version'] ?? 1) < 2 && $step >= 3) $step++;
        return ['status' => $progress['status'], 'step' => max(1, min(7, $step)), 'version' => 2];
    }
}
