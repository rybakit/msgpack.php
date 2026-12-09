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

use MessagePack\CanPack;
use MessagePack\MessagePack;
use MessagePack\Packer;
use MessagePack\PackOptions;
use MessagePack\Tests\DataProvider;
use MessagePack\Type\Bin;
use MessagePack\UnpackOptions;
use PHPUnit\Framework\TestCase;

final class MessagePackTest extends TestCase
{
    public function testPack() : void
    {
        self::assertSame("\x91\x01", MessagePack::pack([0 => 1]));
    }

    public function testPackWithOptions() : void
    {
        self::assertSame("\x81\x00\x01", MessagePack::pack([0 => 1], PackOptions::FORCE_MAP));
    }

    public function testUnpack() : void
    {
        self::assertSame('abc', MessagePack::unpack("\xa3\x61\x62\x63"));
    }

    public function testUnpackWithOptions() : void
    {
        $packed = "\xcf"."\xff\xff\xff\xff"."\xff\xff\xff\xff";
        $unpacked = '18446744073709551615';

        self::assertSame($unpacked, MessagePack::unpack($packed, UnpackOptions::BIGINT_AS_STR));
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

    public function testPackerWithOptions() : void
    {
        self::assertSame("\xc4\x01a", MessagePack::packer(PackOptions::FORCE_BIN)->pack('a'));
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

    public function testUnpackerWithOptions() : void
    {
        $packed = "\xcf"."\xff\xff\xff\xff"."\xff\xff\xff\xff";

        self::assertSame('18446744073709551615', MessagePack::unpacker($packed, UnpackOptions::BIGINT_AS_STR)->unpack());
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
