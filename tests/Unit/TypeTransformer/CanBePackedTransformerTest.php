<?php

/**
 * This file is part of the rybakit/msgpack.php package.
 *
 * (c) Eugene Leonovich <gen.work@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MessagePack\Tests\Unit\TypeTransformer;

use MessagePack\CanBePacked;
use MessagePack\CanPack;
use MessagePack\Packer;
use MessagePack\Type\Bin;
use MessagePack\Type\Ext;
use MessagePack\Type\Map;
use MessagePack\TypeTransformer\CanBePackedTransformer;
use PHPUnit\Framework\TestCase;

final class CanBePackedTransformerTest extends TestCase
{
    public function testPackDelegatesToTheValue() : void
    {
        $packed = "\xc4\x03abc";
        $value = $this->createMock(CanBePacked::class);
        $value->expects(self::once())->method('pack')
            ->with(self::isInstanceOf(Packer::class))
            ->willReturn($packed);

        $packer = new Packer(transformers: [new CanBePackedTransformer()]);

        self::assertSame($packed, $packer->pack($value));
    }

    public function testPackBuiltInTypes() : void
    {
        $packer = new Packer(transformers: [new CanBePackedTransformer()]);

        self::assertSame("\xc4\x01\x80", $packer->pack(new Bin("\x80")));
        self::assertSame("\x81\x00\x01", $packer->pack(new Map([1])));
        self::assertSame("\xd4\x05\x80", $packer->pack(new Ext(5, "\x80")));
    }

    /**
     * @dataProvider provideOtherValues
     */
    public function testPackSkipsOtherValues(mixed $value) : void
    {
        self::assertNull((new CanBePackedTransformer())->pack(new Packer(), $value));
    }

    public static function provideOtherValues() : iterable
    {
        yield 'object' => [new \stdClass()];
        yield 'resource' => [\tmpfile()];
        yield 'string' => ['abc'];
        yield 'null' => [null];
    }

    public function testRegistrationOrderDecidesPrecedence() : void
    {
        $value = new Bin('abc');

        $catchAll = $this->createMock(CanPack::class);
        $catchAll->method('pack')->willReturn('catch-all');

        $before = new Packer(transformers: [new CanBePackedTransformer(), $catchAll]);
        $after = new Packer(transformers: [$catchAll, new CanBePackedTransformer()]);

        self::assertSame("\xc4\x03abc", $before->pack($value));
        self::assertSame('catch-all', $after->pack($value));
    }
}
