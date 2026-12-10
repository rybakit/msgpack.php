<?php

/**
 * This file is part of the rybakit/msgpack.php package.
 *
 * (c) Eugene Leonovich <gen.work@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MessagePack\Extension;

use MessagePack\BufferUnpacker;
use MessagePack\Exception\InsufficientDataException;
use MessagePack\Exception\PackingFailedException;
use MessagePack\Exception\UnpackingFailedException;
use MessagePack\Extension;
use MessagePack\Packer;

/**
 * An extension that enables round-trip packing and unpacking of arbitrary
 * PHP objects using a msgpack ext type.
 *
 * On pack:
 *   - If the object defines __serialize(), its return value is used as data
 *   - Otherwise, get_object_vars() is used (public properties only)
 *   - The class name (empty string for stdClass) and data are stored together
 *     inside the ext payload
 *   - Objects nested inside objects are limited to 128 levels, so a cyclic
 *     reference throws a PackingFailedException instead of exhausting memory
 *
 * On unpack:
 *   - If the class defines __unserialize(), it is called with the stored data
 *   - Otherwise, properties are assigned directly
 *   - If the class is not in the allowed list, doesn't exist, or cannot be
 *     instantiated (abstract or internal final), an UnpackingFailedException
 *     is thrown
 *   - Unknown or non-public properties, and errors raised while assigning
 *     properties (type mismatches, ...), throw UnpackingFailedException
 *   - Exceptions thrown by user-defined __serialize()/__unserialize() hooks
 *     propagate unchanged
 *   - Objects nested inside objects are limited to 128 levels, the same limit
 *     BufferUnpacker applies to arrays and maps
 *
 * Security:
 *   By default, only stdClass is allowed when unpacking. Pass an explicit
 *   allowlist of class/enum names as the second constructor argument, or use
 *   ObjectExtension::allowAll() for trusted payloads only.
 *
 * Registration order:
 *   This extension accepts every object, so register it after more specific
 *   extensions (e.g. TimestampExtension), which are consulted in registration order.
 *
 * Usage:
 *   $ext = new ObjectExtension(2, [MyDto::class]);
 *   $packer = (new Packer())->extendWith($ext);
 *   $unpacker = (new BufferUnpacker())->extendWith($ext);
 *
 *   $packed = $packer->pack(new MyDto('Alice', 30));
 *   $result = $unpacker->reset($packed)->unpack();
 *   // $result instanceof MyDto
 */
final class ObjectExtension implements Extension
{
    /**
     * Maximum number of objects nested inside each other when packing.
     *
     * Stops cyclic references, and mirrors BufferUnpacker's default depth limit
     * so that every object nesting that can be packed can also be unpacked again.
     */
    private const MAX_DEPTH = 128;

    // Modes below PACK_PROPS never pack nested values, so they are not depth-limited
    private const PACK_UNSUPPORTED = 0;
    private const PACK_ENUM = 1;
    private const PACK_PROPS = 2;
    private const PACK_SERIALIZE = 3;
    private const PACK_STD = 4;

    private const KIND_STD = 0;
    private const KIND_ENUM = 1;
    private const KIND_CLASS = 2;

    /** @var array<string, int>|null */
    private ?array $allowedClasses;

    private int $packDepth = 0;

    /** @var array<string, self::PACK_*> */
    private array $packCache = [];

    /**
     * One entry per class name seen on the wire. An entry exists only after the
     * name has passed the allowlist check, so a cache hit means "allowed".
     * stdClass is pre-seeded under both of its wire names ('' and 'stdClass').
     *
     * Entry shapes:
     *   [KIND_STD]
     *   [KIND_ENUM, array<string, \UnitEnum>]                             cases by name
     *   [KIND_CLASS, \ReflectionClass, ?\Closure(object, array): void]    null hydrator = use __unserialize()
     *
     * @var array<string, array>
     */
    private array $unpackCache = [
        '' => [self::KIND_STD],
        'stdClass' => [self::KIND_STD],
    ];

    /**
     * @param list<class-string> $allowedClasses Allowed classes/enums (default [] = stdClass only)
     */
    public function __construct(
        private readonly int $type,
        array $allowedClasses = [],
    ) {
        if ($type < 0 || $type > 127) {
            throw new \InvalidArgumentException(\sprintf('Extension type must be between 0 and 127, %d given', $type));
        }

        $this->allowedClasses = \array_flip($allowedClasses);
    }

    /**
     * Allows all classes and enums during unpacking.
     * Never use with untrusted data.
     */
    public static function allowAll(int $type) : self
    {
        $ext = new self($type);
        $ext->allowedClasses = null;

        return $ext;
    }

    #[\Override]
    public function getType() : int
    {
        return $this->type;
    }

    /**
     * @param mixed $value
     */
    #[\Override]
    public function pack(Packer $packer, $value) : ?string
    {
        if (!\is_object($value)) {
            return null;
        }

        $className = $value::class;
        $mode = $this->packCache[$className] ??= $this->resolvePackMode($value);

        if ($mode < self::PACK_PROPS) {
            if (self::PACK_ENUM === $mode) {
                /** @var \UnitEnum $value */
                return $packer->packExt($this->type,
                    $packer->packStr($className).$packer->packStr($value->name),
                );
            }

            throw PackingFailedException::unsupportedType($value);
        }

        if ($this->packDepth >= self::MAX_DEPTH) {
            throw PackingFailedException::maximumNestingDepthExceeded();
        }

        ++$this->packDepth;

        try {
            if (self::PACK_PROPS === $mode) {
                $data = \get_object_vars($value);
            } elseif (self::PACK_SERIALIZE === $mode) {
                $data = $value->__serialize();
            } else {
                $className = '';
                $data = \get_object_vars($value);
            }

            return $packer->packExt($this->type,
                $packer->packStr($className).$packer->packMap($data),
            );
        } finally {
            --$this->packDepth;
        }
    }

    /**
     * @return object
     */
    #[\Override]
    public function unpackExt(BufferUnpacker $unpacker, int $extLength, int $maxDepth)
    {
        $startRemaining = $unpacker->getRemainingCount();

        try {
            $className = $unpacker->unpackStr();
            $entry = $this->unpackCache[$className] ?? $this->resolveUnpackEntry($className);

            if (self::KIND_CLASS === $entry[0]) {
                [, $ref, $hydrator] = $entry;

                $data = $unpacker->unpackMap($maxDepth);
                $obj = $ref->newInstanceWithoutConstructor();

                if (null === $hydrator) {
                    $obj->__unserialize($data);
                    $result = $obj;
                } else {
                    try {
                        $hydrator($obj, $data);
                    } catch (\Error $e) {
                        throw new UnpackingFailedException(\sprintf('Unable to hydrate "%s": %s', $className, $e->getMessage()), 0, $e);
                    }
                    $result = $obj;
                }
            } elseif (self::KIND_STD === $entry[0]) {
                $result = (object) $unpacker->unpackMap($maxDepth);
            } else {
                $caseName = $unpacker->unpackStr();
                $result = $entry[1][$caseName] ??
                    throw new UnpackingFailedException(\sprintf('Enum case "%s::%s" does not exist', $className, $caseName));
            }
        } catch (InsufficientDataException $e) {
            throw new UnpackingFailedException('Malformed object extension payload: unexpected end of data', 0, $e);
        }

        $consumed = $startRemaining - $unpacker->getRemainingCount();
        if ($consumed !== $extLength) {
            throw new UnpackingFailedException(\sprintf('Malformed object extension payload: expected %d bytes, consumed %d', $extLength, $consumed));
        }

        return $result;
    }

    /**
     * Validates a class name seen on the wire for the first time and caches
     * everything needed to unpack it. Nothing is cached for rejected names.
     *
     * @return array
     */
    private function resolveUnpackEntry(string $className) : array
    {
        if (null !== $this->allowedClasses && !isset($this->allowedClasses[$className])) {
            throw new UnpackingFailedException(\sprintf('Class "%s" is not in the allowed classes list', $className));
        }

        if (\enum_exists($className)) {
            return $this->unpackCache[$className] = [
                self::KIND_ENUM,
                \array_column($className::cases(), null, 'name'),
            ];
        }

        if (!\class_exists($className)) {
            throw new UnpackingFailedException(\sprintf('Class "%s" does not exist', $className));
        }

        $ref = new \ReflectionClass($className);

        // newInstanceWithoutConstructor() cannot create these; reject them once, here,
        // instead of guarding every instantiation.
        if ($ref->isAbstract() || ($ref->isInternal() && $ref->isFinal())) {
            throw new UnpackingFailedException(\sprintf('Class "%s" cannot be instantiated', $className));
        }

        $hydrator = null;
        if (!\method_exists($className, '__unserialize')) {
            if ($ref->isSubclassOf(\stdClass::class)) {
                $fn = static function (object $obj, array $data) : void {
                    foreach ($data as $key => $val) {
                        $obj->{$key} = $val;
                    }
                };
            } else {
                $props = [];
                foreach ($ref->getProperties(\ReflectionProperty::IS_PUBLIC) as $prop) {
                    if (!$prop->isStatic()) {
                        $props[$prop->name] = true;
                    }
                }

                $fn = static function (object $obj, array $data) use ($className, $props) : void {
                    foreach ($data as $key => $val) {
                        if (!isset($props[$key])) {
                            throw new UnpackingFailedException(\sprintf('Property "%s::$%s" does not exist or is not public', $className, $key));
                        }
                        $obj->{$key} = $val;
                    }
                };
            }

            $hydrator = \Closure::bind($fn, null, $className);
        }

        return $this->unpackCache[$className] = [self::KIND_CLASS, $ref, $hydrator];
    }

    /**
     * @return self::PACK_*
     */
    private function resolvePackMode(object $value) : int
    {
        if ($value instanceof \UnitEnum) {
            return self::PACK_ENUM;
        }

        if (\stdClass::class === $value::class) {
            return self::PACK_STD;
        }

        if ($value instanceof \Closure || $value instanceof \Generator) {
            return self::PACK_UNSUPPORTED;
        }

        $ref = new \ReflectionClass($value);
        if ($ref->isAnonymous() || ($ref->isInternal() && $ref->isFinal())) {
            return self::PACK_UNSUPPORTED;
        }

        return \method_exists($value, '__serialize')
            ? self::PACK_SERIALIZE
            : self::PACK_PROPS;
    }
}
