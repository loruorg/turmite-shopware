<?php

declare(strict_types=1);

namespace Turmite\ShopwarePayment\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Turmite\ShopwarePayment\Amount;

final class AmountTest extends TestCase
{
    public function testText(): void
    {
        self::assertSame('49.9', Amount::text(49.90));
        self::assertSame('1200', Amount::text(1200.0));
        self::assertSame('0.05', Amount::text(0.05));
        self::assertSame('1.234', Amount::text(1.234));
        self::assertSame('0.3', Amount::text(0.1 + 0.2));
    }
}
