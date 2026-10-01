<?php

namespace Tests\Unit;

use App\Modules\Customers\Etl\PhoneKey;
use PHPUnit\Framework\TestCase;

/** P-55: nine digits or no key at all. */
class PhoneKeyTest extends TestCase
{
    public function test_takes_the_last_nine_digits_ignoring_formatting(): void
    {
        $this->assertSame('501112233', PhoneKey::of('+38 (050) 111-22-33'));
        $this->assertSame('501112233', PhoneKey::of('0501112233'));
        $this->assertSame('501112233', PhoneKey::of('380501112233'));
        $this->assertSame('123456789', PhoneKey::of('123456789'));
    }

    public function test_fewer_than_nine_digits_gives_no_key(): void
    {
        $this->assertNull(PhoneKey::of('12345678'));
        $this->assertNull(PhoneKey::of('tel. 111-22-33'));
        $this->assertNull(PhoneKey::of('---'));
        $this->assertNull(PhoneKey::of(''));
        $this->assertNull(PhoneKey::of(null));
    }
}
