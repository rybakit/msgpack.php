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

use MessagePack\Exception\InvalidOptionException;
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
     *
     * @param PackOptions|int|null $options
     *
     * @throws InvalidOptionException
     */
    public static function packer($options = null) : Packer
    {
        return new Packer($options, self::getBuiltInPackTransformers());
    }

    /**
     * Creates an unpacker with the built-in extensions registered (TimestampExtension).
     *
     * @param UnpackOptions|int|null $options
     *
     * @throws InvalidOptionException
     */
    public static function unpacker(string $data = '', $options = null) : BufferUnpacker
    {
        return new BufferUnpacker($data, $options, self::getBuiltInExtensions());
    }

    /**
     * @param mixed $value
     * @param PackOptions|int|null $options
     *
     * @throws InvalidOptionException
     * @throws PackingFailedException
     */
    public static function pack($value, $options = null) : string
    {
        if (null === $options) {
            self::$defaultPacker ??= new Packer(null, self::getBuiltInPackTransformers());

            return self::$defaultPacker->pack($value);
        }

        return (new Packer($options, self::getBuiltInPackTransformers()))->pack($value);
    }

    /**
     * @param UnpackOptions|int|null $options
     *
     * @throws InvalidOptionException
     * @throws UnpackingFailedException
     *
     * @return mixed
     */
    public static function unpack(string $data, $options = null)
    {
        return (new BufferUnpacker($data, $options, self::getBuiltInExtensions()))->unpack();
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
