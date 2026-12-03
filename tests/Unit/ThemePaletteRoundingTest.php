<?php

namespace Tests\Unit;

use App\Support\ThemePalette;
use PHPUnit\Framework\TestCase;

class ThemePaletteRoundingTest extends TestCase
{
    public function test_half_step_mixing_matches_the_customer_theme_runtime(): void
    {
        $this->assertSame('#565859', ThemePalette::mix('#0e1112', '#fdfdfd', .30));
        $this->assertSame('#0e1112', ThemePalette::mix('#0e1112', '#fdfdfd', 0));
        $this->assertSame('#fdfdfd', ThemePalette::mix('#0e1112', '#fdfdfd', 1));
    }
}
