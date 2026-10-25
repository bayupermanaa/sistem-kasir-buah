<?php

namespace Tests\Unit;

use App\Support\MoneyInput;
use PHPUnit\Framework\TestCase;

class MoneyInputTest extends TestCase
{
    public function test_indonesian_price_formats_are_normalized_once(): void
    {
        $this->assertSame('7000', MoneyInput::normalize('7000'));
        $this->assertSame('7000', MoneyInput::normalize('7.000'));
        $this->assertSame('7000.50', MoneyInput::normalize('Rp 7.000,50'));
        $this->assertSame('7000.00', MoneyInput::normalize('7000.00'));
    }
}
