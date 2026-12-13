<?php

/**
 * This file is part of the rybakit/msgpack.php package.
 *
 * (c) Eugene Leonovich <gen.work@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MessagePack\Tests\Unit;

use MessagePack\ArrayMode;
use MessagePack\BigIntMode;
use MessagePack\CanPack;
use MessagePack\MessagePack;
use MessagePack\Packer;
use MessagePack\StringMode;
use MessagePack\Tests\DataProvider;
use MessagePack\Type\Bin;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class MessagePackTest extends TestCase
{
    public function testPack() : void
    {
        self::assertSame("\x91\x01", MessagePack::pack([0 => 1]));
    }

    public function testPackWithMode() : void
    {
        self::assertSame("\x81\x00\x01", MessagePack::pack([0 => 1], arrayMode: ArrayMode::ForceMap));
    }

    public function testUnpack() : void
    {
        self::assertSame('abc', MessagePack::unpack("\xa3\x61\x62\x63"));
    }

    #[RequiresPhpExtension('gmp')]
    public function testUnpackWithMode() : void
    {
        $packed = "\xcf"."\xff\xff\xff\xff"."\xff\xff\xff\xff";

        $unpacked = MessagePack::unpack($packed, bigIntMode: BigIntMode::AsGmp);

        self::assertInstanceOf(\GMP::class, $unpacked);
        self::assertSame('18446744073709551615', gmp_strval($unpacked));
    }

    public function testPackSupportsTimestamp() : void
    {
        [$timestamp, $packed] = current(DataProvider::provideExtTimestampData());

        self::assertSame($packed, MessagePack::pack($timestamp));
    }

    public function testPackSupportsCanBePackedTypes() : void
    {
        self::assertSame("\xc4\x01\x80", MessagePack::pack(new Bin("\x80")));
    }

    public function testPackAcceptsWhatUnpackReturns() : void
    {
        // An ext type nobody registered comes back as an Ext object
        $packed = "\xd4\x05\x80";

        self::assertSame($packed, MessagePack::pack(MessagePack::unpack($packed)));
    }

    public function testPackerWithMode() : void
    {
        self::assertSame("\xc4\x01a", MessagePack::packer(stringMode: StringMode::ForceBinary)->pack('a'));
    }

    public function testPackerSupportsBuiltInTypes() : void
    {
        [$timestamp, $packed] = current(DataProvider::provideExtTimestampData());
        $packer = MessagePack::packer();

        self::assertSame($packed, $packer->pack($timestamp));
        self::assertSame("\xc4\x01\x80", $packer->pack(new Bin("\x80")));
    }

    public function testPackerIsExtendable() : void
    {
        $transformer = new class implements CanPack {
            public function pack(Packer $packer, $value) : ?string
            {
                return $value instanceof \stdClass ? "\xc0" : null;
            }
        };

        $packer = MessagePack::packer()->extendWith($transformer);

        self::assertSame("\xc0", $packer->pack(new \stdClass()));
        // built-ins keep working next to the extension
        self::assertSame("\xc4\x01\x80", $packer->pack(new Bin("\x80")));
    }

    public function testUnpackerWithData() : void
    {
        self::assertSame('abc', MessagePack::unpacker("\xa3\x61\x62\x63")->unpack());
    }

    #[RequiresPhpExtension('gmp')]
    public function testUnpackerWithMode() : void
    {
        $packed = "\xcf"."\xff\xff\xff\xff"."\xff\xff\xff\xff";

        $unpacked = MessagePack::unpacker($packed, bigIntMode: BigIntMode::AsGmp)->unpack();

        self::assertInstanceOf(\GMP::class, $unpacked);
        self::assertSame('18446744073709551615', gmp_strval($unpacked));
    }

    public function testUnpackerSupportsTimestamp() : void
    {
        [$timestamp, $packed] = current(DataProvider::provideExtTimestampData());

        self::assertEquals($timestamp, MessagePack::unpacker($packed)->unpack());
    }

    public function testUnpackSupportsTimestamp() : void
    {
        [$timestamp, $packed] = current(DataProvider::provideExtTimestampData());

        self::assertEquals($timestamp, MessagePack::unpack($packed));
    }
}
