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
use MessagePack\CanPack;
use MessagePack\Exception\PackingFailedException;
use MessagePack\Extension\TimestampExtension;
use MessagePack\FloatMode;
use MessagePack\Packer;
use MessagePack\StringMode;
use MessagePack\Type\Bin;
use MessagePack\Type\Ext;
use MessagePack\TypeTransformer\CanBePackedTransformer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PackerTest extends TestCase
{
    private Packer $packer;

    protected function setUp() : void
    {
        $this->packer = new Packer(
            stringMode: StringMode::Detect,
            transformers: [new TimestampExtension(), new CanBePackedTransformer()]
        );
    }

    /**
     * @dataProvider \MessagePack\Tests\DataProvider::provideData
     */
    public function testPack($raw, string $packed) : void
    {
        self::assertSame($packed, $this->packer->pack($raw));
    }

    /**
     * @dataProvider provideUnsupportedTypeData
     */
    public function testPackThrowsExceptionOnUnsupportedType($value, string $type) : void
    {
        $this->expectException(PackingFailedException::class);
        $this->expectExceptionMessage(
            "Unsupported type \"$type\", maybe you forgot to register the type transformer or extension?"
        );

        $this->packer->pack($value);
    }

    public static function provideUnsupportedTypeData() : array
    {
        return [
            [tmpfile(), 'resource'],
            [new \stdClass(), 'stdClass'],
        ];
    }

    #[DataProvider('provideModesData')]
    public function testConstructorSetsModes(array $modes, $raw, string $packed) : void
    {
        self::assertSame($packed, (new Packer(...$modes))->pack($raw));
    }

    public static function provideModesData() : array
    {
        return [
            [[], "\x80", "\xa1\x80"],
            [[], 'a', "\xa1\x61"],
            [[], 2.5, "\xcb\x40\x04\x00\x00\x00\x00\x00\x00"],
            [[], [1 => 2], "\x81\x01\x02"],
            [[], [0 => 1], "\x91\x01"],
            [['stringMode' => StringMode::Detect], "\x80", "\xc4\x01\x80"],
            [['stringMode' => StringMode::Detect], 'a', "\xa1\x61"],
            [['stringMode' => StringMode::ForceString], "\x80", "\xa1\x80"],
            [['stringMode' => StringMode::ForceBinary], 'a', "\xc4\x01\x61"],
            [['floatMode' => FloatMode::Float64], 0.0, "\xcb\x00\x00\x00\x00\x00\x00\x00\x00"],
            [[], 0.0, "\xcb\x00\x00\x00\x00\x00\x00\x00\x00"],
            [['arrayMode' => ArrayMode::Detect], [1 => 2], "\x81\x01\x02"],
            [['arrayMode' => ArrayMode::Detect], [0 => 1], "\x91\x01"],
            [[], [1 => 2], "\x81\x01\x02"],
            [[], [0 => 1], "\x91\x01"],
            [['arrayMode' => ArrayMode::ForceArray], [1 => 2], "\x91\x02"],
            [['arrayMode' => ArrayMode::ForceMap], [0 => 1], "\x81\x00\x01"],
            [['floatMode' => FloatMode::Float32], 2.5, "\xca\x40\x20\x00\x00"],
            [['stringMode' => StringMode::ForceString, 'arrayMode' => ArrayMode::ForceArray], [1 => "\x80"], "\x91\xa1\x80"],
            [['stringMode' => StringMode::ForceString, 'arrayMode' => ArrayMode::ForceMap], [0 => "\x80"], "\x81\x00\xa1\x80"],
            [['stringMode' => StringMode::ForceBinary, 'arrayMode' => ArrayMode::ForceArray], [1 => 'a'], "\x91\xc4\x01\x61"],
            [['stringMode' => StringMode::ForceBinary, 'arrayMode' => ArrayMode::ForceMap], [0 => 'a'], "\x81\x00\xc4\x01\x61"],
        ];
    }

    public function testConstructorSetsTransformers() : void
    {
        $obj = new \stdClass();
        $packed = 'packed';

        $transformer = $this->createMock(CanPack::class);
        $transformer->expects(self::once())->method('pack')
            ->with(self::isInstanceOf(Packer::class), $obj)
            ->willReturn($packed);

        $packer = new Packer(transformers: [$transformer]);

        self::assertSame($packed, $packer->pack($obj));
    }

    public function testPackCustomType() : void
    {
        $obj1 = new \stdClass();
        $obj2 = new \ArrayObject();

        $packed1 = 'packed1';
        $packed2 = 'packed2';

        $transformer1 = $this->createMock(CanPack::class);
        $transformer1->expects(self::atMost(2))->method('pack')
            ->with(
                self::isInstanceOf(Packer::class),
                self::logicalOr(self::identicalTo($obj1), self::identicalTo($obj2))
            )
            ->willReturnCallback(static function ($packer, $value) use ($obj1, $packed1) {
                return $value === $obj1 ? $packed1 : null;
            });

        $transformer2 = $this->createMock(CanPack::class);
        $transformer2->expects(self::atMost(2))->method('pack')
            ->with(
                self::isInstanceOf(Packer::class),
                self::logicalOr(self::identicalTo($obj1), self::identicalTo($obj2))
            )
            ->willReturnCallback(static function ($packer, $value) use ($obj2, $packed2) {
                return $value === $obj2 ? $packed2 : null;
            });

        $packer = $this->packer->extendWith($transformer1, $transformer2);

        self::assertSame($packed1, $packer->pack($obj1));
        self::assertSame($packed2, $packer->pack($obj2));
    }

    public function testPackThrowsExceptionOnUnsupportedCustomType() : void
    {
        $obj = new \stdClass();

        $transformer = $this->createMock(CanPack::class);
        $transformer->expects(self::once())->method('pack')
            ->with(self::isInstanceOf(Packer::class), $obj)
            ->willReturn(null);

        $packer = $this->packer->extendWith($transformer);

        $this->expectException(PackingFailedException::class);
        $this->expectExceptionMessage(
            'Unsupported type "stdClass", maybe you forgot to register the type transformer or extension?'
        );

        $packer->pack($obj);
    }

    public function testPackThrowsExceptionOnCanBePackedValueWithoutTransformer() : void
    {
        $this->expectException(PackingFailedException::class);
        $this->expectExceptionMessage(\sprintf(
            'Unsupported type "%s", maybe you forgot to register the type transformer or extension?',
            Bin::class,
        ));

        (new Packer())->pack(new Bin('abc'));
    }

    /**
     * @dataProvider \MessagePack\Tests\DataProvider::provideNilData
     */
    public function testPackNil($raw, string $packed) : void
    {
        self::assertSame($packed, $this->packer->packNil());
    }

    /**
     * @dataProvider \MessagePack\Tests\DataProvider::provideBoolData()
     */
    public function testPackBool($raw, string $packed) : void
    {
        self::assertSame($packed, $this->packer->packBool($raw));
    }

    /**
     * @dataProvider \MessagePack\Tests\DataProvider::provideIntData
     */
    public function testPackInt(int $raw, string $packed) : void
    {
        self::assertSame($packed, $this->packer->packInt($raw));
    }

    /**
     * @dataProvider \MessagePack\Tests\DataProvider::provideFloat32Data
     */
    public function testPackFloat32(float $raw, string $packed) : void
    {
        self::assertSame($packed, $this->packer->packFloat32($raw));
    }

    /**
     * @dataProvider \MessagePack\Tests\DataProvider::provideFloat64Data
     */
    public function testPackFloat64(float $raw, string $packed) : void
    {
        self::assertSame($packed, $this->packer->packFloat64($raw));
    }

    /**
     * @dataProvider \MessagePack\Tests\DataProvider::provideFloat64Data
     */
    public function testPackFloat(float $raw, string $packed) : void
    {
        self::assertSame($packed, $this->packer->packFloat($raw));
    }

    /**
     * @dataProvider \MessagePack\Tests\DataProvider::provideStrData
     */
    public function testPackStr(string $raw, string $packed) : void
    {
        self::assertSame($packed, $this->packer->packStr($raw));
    }

    /**
     * @dataProvider \MessagePack\Tests\DataProvider::provideBinData
     */
    public function testPackBin(string $raw, string $packed) : void
    {
        self::assertSame($packed, $this->packer->packBin($raw));
    }

    /**
     * @dataProvider \MessagePack\Tests\DataProvider::provideArrayData
     */
    public function testPackArray(array $raw, string $packed) : void
    {
        self::assertEquals($packed, $this->packer->packArray($raw));
    }

    /**
     * @dataProvider \MessagePack\Tests\DataProvider::provideMapData
     */
    public function testPackMap(array $raw, string $packed) : void
    {
        self::assertEquals($packed, $this->packer->packMap($raw));
    }

    /**
     * @dataProvider \MessagePack\Tests\DataProvider::provideExtData
     */
    public function testPackExt(Ext $raw, string $packed) : void
    {
        self::assertEquals($packed, $this->packer->packExt($raw->type, $raw->data));
    }

    public function testPackExtAllowsPackingZeroLengthExtData() : void
    {
        self::assertEquals("\xc7\x00\x01", $this->packer->packExt(1, ''));
    }

    public function testPackAllowsPackingZeroLengthExtData() : void
    {
        self::assertEquals("\xc7\x00\x01", $this->packer->pack(new Ext(1, '')));
    }
}
