<?php

/**
 * This file is part of the rybakit/msgpack.php package.
 *
 * (c) Eugene Leonovich <gen.work@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MessagePack;

use MessagePack\Exception\PackingFailedException;
use MessagePack\Exception\UnpackingFailedException;
use MessagePack\Extension\TimestampExtension;
use MessagePack\TypeTransformer\CanBePackedTransformer;

final class MessagePack
{
    /** @var Extension[]|null */
    private static $extensions;

    /** @var CanPack[]|null */
    private static $packTransformers;

    private static ?Packer $defaultPacker = null;

    /**
     * @codeCoverageIgnore
     *
     * @psalm-suppress UnusedConstructor
     */
    private function __construct()
    {
    }

    /**
     * Creates a packer with the built-in extensions and transformers registered
     * (TimestampExtension and CanBePackedTransformer). Extensions added with
     * extendWith() are consulted after the built-in ones.
     */
    public static function packer(
        StringMode $stringMode = StringMode::ForceString,
        ArrayMode $arrayMode = ArrayMode::Detect,
        FloatMode $floatMode = FloatMode::Float64,
    ) : Packer {
        return new Packer(
            stringMode: $stringMode,
            arrayMode: $arrayMode,
            floatMode: $floatMode,
            transformers: self::getBuiltInPackTransformers(),
        );
    }

    /**
     * Creates an unpacker with the built-in extensions registered (TimestampExtension).
     */
    public static function unpacker(string $data = '', BigIntMode $bigIntMode = BigIntMode::AsString) : Unpacker
    {
        return new Unpacker($data, bigIntMode: $bigIntMode, extensions: self::getBuiltInExtensions());
    }

    /**
     * @param mixed $value
     *
     * @throws PackingFailedException
     */
    public static function pack(
        $value,
        StringMode $stringMode = StringMode::ForceString,
        ArrayMode $arrayMode = ArrayMode::Detect,
        FloatMode $floatMode = FloatMode::Float64,
    ) : string {
        if (1 === \func_num_args()) {
            self::$defaultPacker ??= new Packer(transformers: self::getBuiltInPackTransformers());

            return self::$defaultPacker->pack($value);
        }

        return self::packer($stringMode, $arrayMode, $floatMode)->pack($value);
    }

    /**
     * @throws UnpackingFailedException
     *
     * @return mixed
     */
    public static function unpack(string $data, BigIntMode $bigIntMode = BigIntMode::AsString)
    {
        return self::unpacker($data, $bigIntMode)->unpack();
    }

    private static function getBuiltInExtensions() : array
    {
        return self::$extensions ?? self::$extensions = [
            new TimestampExtension(),
        ];
    }

    /**
     * The built-in extensions, which are transformers too, followed by
     * CanBePackedTransformer. They are stateless, so they are shared between packers.
     *
     * @return CanPack[]
     */
    private static function getBuiltInPackTransformers() : array
    {
        return self::$packTransformers ?? self::$packTransformers = [
            ...self::getBuiltInExtensions(),
            new CanBePackedTransformer(),
        ];
    }
}
