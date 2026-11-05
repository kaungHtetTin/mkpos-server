<?php

namespace Tests\Unit;

use App\Services\ShopSetupProgress;
use PHPUnit\Framework\TestCase;

class ShopSetupProgressTest extends TestCase
{
    public function test_saved_six_step_progress_maps_to_the_same_stage_in_the_seven_step_wizard(): void
    {
        foreach ([1 => 1, 2 => 2, 3 => 4, 4 => 5, 5 => 6, 6 => 7] as $old => $new) {
            $this->assertSame(['status' => 'pending', 'step' => $new, 'version' => 2], ShopSetupProgress::normalize(['status' => 'pending', 'step' => $old]));
        }
        $this->assertSame(['status' => 'complete', 'step' => 7, 'version' => 2], ShopSetupProgress::normalize(['status' => 'complete', 'step' => 6]));
    }

    public function test_new_delivery_step_is_not_shifted_and_missing_progress_remains_missing(): void
    {
        $this->assertNull(ShopSetupProgress::normalize(null));
        $this->assertSame(['status' => 'pending', 'step' => 3, 'version' => 2], ShopSetupProgress::normalize(['status' => 'pending', 'step' => 3, 'version' => 2]));
    }
}
