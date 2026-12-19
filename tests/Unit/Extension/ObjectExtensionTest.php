<?php

/**
 * This file is part of the rybakit/msgpack.php package.
 *
 * (c) Eugene Leonovich <gen.work@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MessagePack\Tests\Unit\Extension;

use MessagePack\CanBePacked;
use MessagePack\Exception\InsufficientDataException;
use MessagePack\Exception\PackingFailedException;
use MessagePack\Exception\UnpackingFailedException;
use MessagePack\Extension\ObjectExtension;
use MessagePack\Extension\TimestampExtension;
use MessagePack\MessagePack;
use MessagePack\Packer;
use MessagePack\Tests\Unit\Extension\Fixtures\AbstractDto;
use MessagePack\Tests\Unit\Extension\Fixtures\InsufficientDataUnserializeDto;
use MessagePack\Tests\Unit\Extension\Fixtures\InvalidSerializableDto;
use MessagePack\Tests\Unit\Extension\Fixtures\PrivateConstructorDto;
use MessagePack\Tests\Unit\Extension\Fixtures\PrivatePropsDto;
use MessagePack\Tests\Unit\Extension\Fixtures\ReadonlyAndUninitializedDto;
use MessagePack\Tests\Unit\Extension\Fixtures\ReadonlyChildDto;
use MessagePack\Tests\Unit\Extension\Fixtures\SerializableDto;
use MessagePack\Tests\Unit\Extension\Fixtures\SerializableStdClassSubclass;
use MessagePack\Tests\Unit\Extension\Fixtures\SimpleDto;
use MessagePack\Tests\Unit\Extension\Fixtures\StdClassSubclass;
use MessagePack\Tests\Unit\Extension\Fixtures\StringBackedEnum;
use MessagePack\Tests\Unit\Extension\Fixtures\ThrowingHooksDto;
use MessagePack\Tests\Unit\Extension\Fixtures\UnbackedEnum;
use MessagePack\Type\Bin;
use MessagePack\Type\Ext;
use MessagePack\Type\Map;
use MessagePack\Type\Timestamp;
use MessagePack\TypeTransformer\CanBePackedTransformer;
use MessagePack\Unpacker;
use PHPUnit\Framework\TestCase;

final class ObjectExtensionTest extends TestCase
{
    private const EXT_TYPE = 2;

    /** Maximum number of objects nested inside each other (see ObjectExtension::MAX_DEPTH). */
    private const MAX_OBJECT_DEPTH = 128;

    private ObjectExtension $ext;
    private Packer $packer;
    private Unpacker $unpacker;

    protected function setUp() : void
    {
        $this->ext = ObjectExtension::allowAll(self::EXT_TYPE);
        $this->packer = (new Packer())->extendWith($this->ext);
        $this->unpacker = (new Unpacker())->extendWith($this->ext);
    }

    public function testRoundTripStdClass() : void
    {
        $obj = (object) ['name' => 'Alice', 'age' => 30];

        $result = $this->packAndUnpack($obj);

        self::assertInstanceOf(\stdClass::class, $result);
        self::assertSame('Alice', $result->name);
        self::assertSame(30, $result->age);
    }

    public function testRoundTripEmptyStdClass() : void
    {
        $obj = new \stdClass();

        $result = $this->packAndUnpack($obj);

        self::assertInstanceOf(\stdClass::class, $result);
        self::assertNotSame($obj, $result);
        self::assertEquals($obj, $result);
    }

    public function testRoundTripStdClassSubclassUsesSerializeMethods() : void
    {
        $obj = new SerializableStdClassSubclass();
        $obj->value = 'Alice';

        $result = $this->packAndUnpack($obj);

        self::assertInstanceOf(SerializableStdClassSubclass::class, $result);
        self::assertSame('alice', $result->value);
    }

    public function testRoundTripStdClassSubclassWithoutSerializeMethods() : void
    {
        $obj = new StdClassSubclass();
        $obj->declared = 'value';
        $obj->dynamic = 42;

        $result = $this->packAndUnpack($obj);

        self::assertInstanceOf(StdClassSubclass::class, $result);
        self::assertSame('value', $result->declared);
        self::assertSame(42, $result->dynamic);
    }

    public function testRoundTripNestedStdClass() : void
    {
        $obj = (object) [
            'user' => (object) ['name' => 'Bob'],
            'scores' => [1, 2, 3],
        ];

        $result = $this->packAndUnpack($obj);

        self::assertInstanceOf(\stdClass::class, $result);
        self::assertInstanceOf(\stdClass::class, $result->user);
        self::assertSame('Bob', $result->user->name);
        self::assertSame([1, 2, 3], $result->scores);
    }

    public function testRoundTripSimpleDto() : void
    {
        $obj = new SimpleDto('Alice', 30);

        $result = $this->packAndUnpack($obj);

        self::assertInstanceOf(SimpleDto::class, $result);
        self::assertSame('Alice', $result->name);
        self::assertSame(30, $result->age);
    }

    public function testRoundTripDtoWithPrivateConstructor() : void
    {
        $result = $this->packAndUnpack(PrivateConstructorDto::create('factory value'));

        self::assertInstanceOf(PrivateConstructorDto::class, $result);
        self::assertSame('factory value', $result->value);
    }

    public function testRoundTripWithSerialize() : void
    {
        $obj = new SerializableDto('Alice', 30);

        $result = $this->packAndUnpack($obj);

        self::assertInstanceOf(SerializableDto::class, $result);
        self::assertSame('Alice', $result->name);
        self::assertSame(30, $result->age);
        // __unserialize rebuilds the computed field
        self::assertSame('Alice (30)', $result->computed);
    }

    public function testSerializeReturningNonArrayThrows() : void
    {
        // The TypeError comes from count() inside Packer::packMap(), not from the hook:
        // ObjectExtension does not validate the hook's return value (it would cost an extra
        // check per object). Exceptions thrown inside hooks propagate unchanged, see
        // testExceptionsFromSerializeHooksPropagate().
        $this->expectException(\TypeError::class);

        $this->packer->pack(new InvalidSerializableDto());
    }

    public function testExceptionsFromSerializeHooksPropagate() : void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('boom from __serialize');

        $this->packer->pack(new ThrowingHooksDto());
    }

    public function testExceptionsFromUnserializeHooksPropagate() : void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('boom from __unserialize');

        $this->unpacker->reset($this->rawObject(ThrowingHooksDto::class, []))->unpack();
    }

    public function testInsufficientDataExceptionFromUnserializeHookIsNotWrapped() : void
    {
        $this->expectException(InsufficientDataException::class);
        $this->expectExceptionMessage('Thrown by __unserialize');

        $this->unpacker->reset($this->rawObject(InsufficientDataUnserializeDto::class, []))->unpack();
    }

    public function testPublicPropsOnlyWithoutSerialize() : void
    {
        $obj = new PrivatePropsDto();

        $result = $this->packAndUnpack($obj);

        self::assertInstanceOf(PrivatePropsDto::class, $result);
        self::assertSame('public', $result->pub);
        // Protected/private are not captured by get_object_vars(),
        // so they keep their default values after reconstruction
        self::assertSame('protected', $result->getProt());
        self::assertSame('private', $result->getPriv());
    }

    public function testUnknownPropertyOnDtoThrowsWithoutDeprecation() : void
    {
        $packed = $this->rawObject(SimpleDto::class, [
            'name' => 'Alice',
            'age' => 30,
            'extra' => 'unexpected',
        ]);

        $deprecations = [];
        \set_error_handler(static function (int $severity, string $message) use (&$deprecations) : bool {
            $deprecations[] = $message;

            return true;
        }, \E_DEPRECATED);

        try {
            $this->unpacker->reset($packed)->unpack();
            self::fail('Expected UnpackingFailedException');
        } catch (UnpackingFailedException $e) {
            self::assertSame('Property "'.SimpleDto::class.'::$extra" does not exist or is not public', $e->getMessage());
            self::assertSame([], $deprecations);
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * @dataProvider provideNonPublicPropertyPayloads
     */
    public function testNonPublicPropertyInPayloadThrows(string $property, mixed $value) : void
    {
        $packed = $this->rawObject(PrivatePropsDto::class, [
            'pub' => 'changed',
            $property => $value,
        ]);

        $this->expectException(UnpackingFailedException::class);
        $this->expectExceptionMessage(\sprintf('Property "%s::$%s" does not exist or is not public', PrivatePropsDto::class, $property));

        $this->unpacker->reset($packed)->unpack();
    }

    public static function provideNonPublicPropertyPayloads() : iterable
    {
        yield 'protected' => ['prot', 'injected-prot'];
        yield 'private' => ['priv', 'injected-priv'];
        yield 'NUL-prefixed' => ["\0hidden", 1];
    }

    public function testRoundTripNestedDifferentClasses() : void
    {
        $inner = new SimpleDto('inner', 1);
        $outer = (object) ['child' => $inner, 'label' => 'outer'];

        $result = $this->packAndUnpack($outer);

        self::assertInstanceOf(\stdClass::class, $result);
        self::assertSame('outer', $result->label);
        self::assertInstanceOf(SimpleDto::class, $result->child);
        self::assertSame('inner', $result->child->name);
        self::assertSame(1, $result->child->age);
    }

    public function testRoundTripReadonlyAndUninitializedProperties() : void
    {
        $obj = new ReadonlyAndUninitializedDto(42);

        $result = $this->packAndUnpack($obj);

        self::assertInstanceOf(ReadonlyAndUninitializedDto::class, $result);
        self::assertSame(42, $result->id);
        self::assertFalse(isset($result->uninitialized));
    }

    public function testRoundTripReadonlyChildResetsInheritedPrivateState() : void
    {
        $obj = new ReadonlyChildDto(42);
        (new \ReflectionProperty(PrivatePropsDto::class, 'priv'))->setValue($obj, 'changed');

        $result = $this->packAndUnpack($obj);

        self::assertInstanceOf(ReadonlyChildDto::class, $result);
        // readonly property of the child is initialized via the class-scoped hydrator
        self::assertSame(42, $result->id);
        // inherited private state is not serialized, so it falls back to the default
        self::assertSame('private', $result->getPriv());
    }

    public function testAllowedClassesAllowAll() : void
    {
        $ext = ObjectExtension::allowAll(self::EXT_TYPE);
        $packer = (new Packer())->extendWith($ext);
        $unpacker = (new Unpacker())->extendWith($ext);

        $obj = new SimpleDto('test', 1);
        $packed = $packer->pack($obj);
        $result = $unpacker->reset($packed)->unpack();

        self::assertInstanceOf(SimpleDto::class, $result);
    }

    public function testDefaultDisallowsCustomClasses() : void
    {
        $packed = $this->packer->pack(new SimpleDto('test', 1));

        // Default ($allowedClasses = []) allows stdClass only
        $unpacker = (new Unpacker())->extendWith(new ObjectExtension(self::EXT_TYPE));

        $this->expectException(UnpackingFailedException::class);
        $this->expectExceptionMessage('is not in the allowed classes list');
        $unpacker->reset($packed)->unpack();
    }

    public function testAllowedClassesRestrictedThrows() : void
    {
        $packed = $this->packer->pack(new SimpleDto('test', 1));

        // Unpack with SimpleDto NOT in allowed list → throws
        $restrictedExt = new ObjectExtension(self::EXT_TYPE, [SerializableDto::class]);
        $unpacker = (new Unpacker())->extendWith($restrictedExt);

        $this->expectException(UnpackingFailedException::class);
        $this->expectExceptionMessage('is not in the allowed classes list');
        $unpacker->reset($packed)->unpack();
    }

    public function testAllowedClassesEmptyArrayThrows() : void
    {
        $packed = $this->packer->pack(new SimpleDto('test', 1));

        // [] = no classes allowed → throws
        $restrictedExt = new ObjectExtension(self::EXT_TYPE, []);
        $unpacker = (new Unpacker())->extendWith($restrictedExt);

        $this->expectException(UnpackingFailedException::class);
        $this->expectExceptionMessage('is not in the allowed classes list');
        $unpacker->reset($packed)->unpack();
    }

    public function testAllowedClassesPermitsListed() : void
    {
        $ext = new ObjectExtension(self::EXT_TYPE, [SimpleDto::class]);
        $packer = (new Packer())->extendWith($ext);
        $unpacker = (new Unpacker())->extendWith($ext);

        $obj = new SimpleDto('test', 42);
        $packed = $packer->pack($obj);
        $result = $unpacker->reset($packed)->unpack();

        self::assertInstanceOf(SimpleDto::class, $result);
        self::assertSame('test', $result->name);
        self::assertSame(42, $result->age);
    }

    public function testDeniedClassIsRejectedEveryTime() : void
    {
        $packed = $this->packer->pack(new SimpleDto('test', 1));
        $unpacker = (new Unpacker())->extendWith(new ObjectExtension(self::EXT_TYPE, [SerializableDto::class]));

        // A rejection must never be cached as an acceptance
        for ($i = 0; $i < 3; ++$i) {
            try {
                $unpacker->reset($packed)->unpack();
                self::fail('Expected UnpackingFailedException on attempt '.($i + 1));
            } catch (UnpackingFailedException $e) {
                self::assertStringContainsString('is not in the allowed classes list', $e->getMessage());
            }
        }
    }

    public function testStdClassAlwaysAllowed() : void
    {
        // Even with [] allowed, stdClass objects round-trip as stdClass
        $ext = new ObjectExtension(self::EXT_TYPE, []);
        $packer = (new Packer())->extendWith($ext);
        $unpacker = (new Unpacker())->extendWith($ext);

        $obj = (object) ['x' => 1];
        $packed = $packer->pack($obj);
        $result = $unpacker->reset($packed)->unpack();

        self::assertInstanceOf(\stdClass::class, $result);
        self::assertSame(1, $result->x);
    }

    public function testUnknownClassWithNoRestrictionThrows() : void
    {
        $packed = $this->rawObject('No\\Such\\Class', ['name' => 'ghost']);

        $this->expectException(UnpackingFailedException::class);
        $this->expectExceptionMessage('does not exist');
        $this->unpacker->reset($packed)->unpack();
    }

    public function testRepeatedRoundTripUsesCachedMetadata() : void
    {
        $items = [
            new SimpleDto('Alice', 30),
            new SimpleDto('Bob', 25),
            UnbackedEnum::Foo,
            UnbackedEnum::Baz,
        ];

        $result = $this->unpacker->reset($this->packer->pack($items))->unpack();

        self::assertCount(4, $result);
        self::assertEquals($items[0], $result[0]);
        self::assertEquals($items[1], $result[1]);
        self::assertSame(UnbackedEnum::Foo, $result[2]);
        self::assertSame(UnbackedEnum::Baz, $result[3]);
    }

    public function testSkipsNonObject() : void
    {
        $ext = new ObjectExtension(self::EXT_TYPE);
        $packer = new Packer();

        self::assertNull($ext->pack($packer, 'foobar'));
        self::assertNull($ext->pack($packer, 42));
        self::assertNull($ext->pack($packer, ['a' => 1]));
        self::assertNull($ext->pack($packer, null));
    }

    /**
     * @dataProvider provideCanBePackedValues
     */
    public function testCanBePackedValuesKeepTheirOwnFormatWhenTheirTransformerComesFirst(CanBePacked $value) : void
    {
        $expected = (new Packer(transformers: [new CanBePackedTransformer()]))->pack($value);
        $packer = (new Packer())->extendWith(new CanBePackedTransformer(), $this->ext);

        self::assertSame($expected, $packer->pack($value));
    }

    public function testExtendingTheBuiltInInstancesKeepsTheSafeOrder() : void
    {
        $packer = MessagePack::packer()->extendWith($this->ext);
        $unpacker = MessagePack::unpacker()->extendWith($this->ext);
        $timestamp = new Timestamp(1700000000, 0);

        // The built-ins come first and the catch-all is appended last
        self::assertSame("\xc4\x01\x80", $packer->pack(new Bin("\x80")));
        self::assertEquals($timestamp, $unpacker->reset($packer->pack($timestamp))->unpack());
        self::assertEquals(
            new SimpleDto('Alice', 30),
            $unpacker->reset($packer->pack(new SimpleDto('Alice', 30)))->unpack(),
        );
    }

    public function testCatchAllRegisteredBeforeCanBePackedTransformerSwallowsCanBePackedValues() : void
    {
        $value = new Bin("\x01\x02");
        $expected = (new Packer(transformers: [new CanBePackedTransformer()]))->pack($value);
        $packer = (new Packer())->extendWith($this->ext, new CanBePackedTransformer());

        // Documents the registration-order rule: ObjectExtension accepts every object,
        // so it has to come after CanBePackedTransformer
        self::assertNotSame($expected, $packer->pack($value));
    }

    public static function provideCanBePackedValues() : iterable
    {
        yield 'Bin' => [new Bin("\x01\x02")];
        yield 'Map' => [new Map([1 => 2])];
        yield 'Ext' => [new Ext(5, 'abc')];
        yield 'user-defined' => [new class implements CanBePacked {
            public function pack(Packer $packer) : string
            {
                return $packer->packNil();
            }
        }];
    }

    public function testSpecificExtensionsWinWhenRegisteredBeforeObjectExtension() : void
    {
        $timestamp = new Timestamp(1700000000, 0);

        $packer = (new Packer())->extendWith(new TimestampExtension(), $this->ext);
        $unpacker = (new Unpacker())->extendWith(new TimestampExtension(), $this->ext);

        $result = $unpacker->reset($packer->pack($timestamp))->unpack();

        self::assertEquals($timestamp, $result);
    }

    /**
     * @dataProvider provideUnsupportedObjects
     */
    public function testUnsupportedObjectsThrowOnPack(object $obj) : void
    {
        $this->expectException(PackingFailedException::class);
        $this->packer->pack($obj);
    }

    public static function provideUnsupportedObjects() : iterable
    {
        yield 'closure' => [static function () : void {}];
        yield 'generator' => [(static function () : \Generator { yield 1; })()];
        yield 'anonymous class' => [new class {
            public int $x = 1;
        }];
        yield 'internal final class' => [new \Attribute()];
    }

    /**
     * @dataProvider provideUninstantiableClasses
     */
    public function testUninstantiableClassesAreRejectedOnUnpack(string $className) : void
    {
        $this->expectException(UnpackingFailedException::class);
        $this->expectExceptionMessage('cannot be instantiated');

        $this->unpacker->reset($this->rawObject($className, []))->unpack();
    }

    public static function provideUninstantiableClasses() : iterable
    {
        yield 'abstract class' => [AbstractDto::class];
        yield 'internal final class' => [\Closure::class];
    }

    public function testHydrationErrorsAreReportedAsUnpackingFailures() : void
    {
        $packed = $this->rawObject(SimpleDto::class, ['name' => 'Alice', 'age' => 'not a number']);

        try {
            $this->unpacker->reset($packed)->unpack();
            self::fail('Expected UnpackingFailedException');
        } catch (UnpackingFailedException $e) {
            self::assertStringContainsString('Unable to hydrate "'.SimpleDto::class.'"', $e->getMessage());
            self::assertInstanceOf(\TypeError::class, $e->getPrevious());
        }
    }

    public function testNestingUpToTheLimitUnpacks() : void
    {
        $result = $this->unpacker->reset($this->nestedStdClasses(self::MAX_OBJECT_DEPTH - 1))->unpack();

        self::assertSame(self::MAX_OBJECT_DEPTH, self::chainLength($result));
    }

    public function testNestingBeyondTheLimitThrows() : void
    {
        $this->expectException(UnpackingFailedException::class);

        $this->unpacker->reset($this->nestedStdClasses(self::MAX_OBJECT_DEPTH))->unpack();
    }

    public function testInterleavedObjectAndArrayNestingBeyondLimitThrows() : void
    {
        // Outer stdClass (1) -> 127 nested 1-element arrays -> inner stdClass (129)
        $inner = $this->nestedStdClasses(0);
        $wrapped = \str_repeat("\x91", self::MAX_OBJECT_DEPTH - 1).$inner;
        $payload = $this->packer->packExt(
            self::EXT_TYPE,
            $this->packer->packStr('')."\x81".$this->packer->packStr('c').$wrapped,
        );

        $this->expectException(UnpackingFailedException::class);
        $this->expectExceptionMessage('Maximum nesting depth exceeded');

        $this->unpacker->reset($payload)->unpack();
    }

    public function testCustomMaxDepthAppliesInsideObjects() : void
    {
        $twoObjects = $this->nestedStdClasses(1);
        $threeObjects = $this->nestedStdClasses(2);

        self::assertSame(2, self::chainLength($this->unpacker->reset($twoObjects)->unpack(2)));

        $this->expectException(UnpackingFailedException::class);
        $this->expectExceptionMessage('Maximum nesting depth exceeded');

        $this->unpacker->reset($threeObjects)->unpack(2);
    }

    /**
     * @dataProvider provideMalformedExtLengthPayloads
     */
    public function testMalformedExtLengthThrows(string $payload) : void
    {
        $this->expectException(UnpackingFailedException::class);
        $this->expectExceptionMessage('Malformed object extension payload');

        $this->unpacker->reset($payload)->unpack();
    }

    public static function provideMalformedExtLengthPayloads() : iterable
    {
        // fixext 1 with empty class name only (missing map)
        yield 'truncated inside ext' => ["\xd4\x02\xa0"];
        // ext8 length 2 has a class name and map header; parser borrows the key then truncates.
        yield 'spills past extLength' => ["\xc7\x02\x02\xa0\x81\x01"];
    }

    public function testUnpackAvailableDoesNotSwallowTruncatedExtPayload() : void
    {
        $this->expectException(UnpackingFailedException::class);
        $this->expectExceptionMessage('Malformed object extension payload');

        $this->unpacker->reset("\xd4\x02\xa0")->unpackAvailable();
    }

    public function testDepthCounterIsResetAfterEveryKindOfFailure() : void
    {
        $failing = [
            'depth limit' => $this->nestedStdClasses(self::MAX_OBJECT_DEPTH),
            'hydration error' => $this->rawObject(SimpleDto::class, ['age' => 'not a number']),
            'unserialize hook' => $this->rawObject(ThrowingHooksDto::class, []),
            'unknown class' => $this->rawObject('No\\Such\\Class', []),
        ];

        foreach ($failing as $name => $payload) {
            $thrown = false;

            try {
                $this->unpacker->reset($payload)->unpack();
            } catch (\Throwable) {
                $thrown = true;
            }

            self::assertTrue($thrown, sprintf('"%s" payload was expected to fail', $name));

            // If the counter leaked, a payload at the maximum depth would now be rejected
            $result = $this->unpacker->reset($this->nestedStdClasses(self::MAX_OBJECT_DEPTH - 1))->unpack();
            self::assertSame(self::MAX_OBJECT_DEPTH, self::chainLength($result), sprintf('after "%s"', $name));
        }
    }

    public function testPackingNestingUpToTheLimitRoundTrips() : void
    {
        $result = $this->packAndUnpack(self::nestedObjects(self::MAX_OBJECT_DEPTH));

        self::assertSame(self::MAX_OBJECT_DEPTH, self::chainLength($result));
    }

    public function testPackingNestingBeyondTheLimitThrows() : void
    {
        $this->expectException(PackingFailedException::class);

        $this->packer->pack(self::nestedObjects(self::MAX_OBJECT_DEPTH + 1));
    }

    /**
     * @dataProvider provideCyclicGraphs
     */
    public function testCyclicReferencesThrowInsteadOfExhaustingMemory(object $graph) : void
    {
        $this->expectException(PackingFailedException::class);
        $this->expectExceptionMessage('cyclic reference');

        $this->packer->pack($graph);
    }

    public static function provideCyclicGraphs() : iterable
    {
        $self = new \stdClass();
        $self->self = $self;
        yield 'object referencing itself' => [$self];

        $first = new \stdClass();
        $second = new \stdClass();
        $first->next = $second;
        $second->next = $first;
        yield 'two objects referencing each other' => [$first];
    }

    public function testPackDepthCounterIsResetAfterEveryKindOfFailure() : void
    {
        $cyclic = new \stdClass();
        $cyclic->self = $cyclic;

        $failing = [
            'depth limit' => self::nestedObjects(self::MAX_OBJECT_DEPTH + 1),
            'cyclic reference' => $cyclic,
            'serialize hook' => new ThrowingHooksDto(),
            'unsupported nested value' => (object) ['callback' => static function () : void {}],
        ];

        foreach ($failing as $name => $value) {
            $thrown = false;

            try {
                $this->packer->pack($value);
            } catch (\Throwable) {
                $thrown = true;
            }

            self::assertTrue($thrown, sprintf('"%s" value was expected to fail', $name));

            // If the counter leaked, a chain at the maximum depth would now be rejected
            $packed = $this->packer->pack(self::nestedObjects(self::MAX_OBJECT_DEPTH));
            $result = $this->unpacker->reset($packed)->unpack();
            self::assertSame(self::MAX_OBJECT_DEPTH, self::chainLength($result), sprintf('after "%s"', $name));
        }
    }

    public function testRoundTripUnbackedEnum() : void
    {
        $result = $this->packAndUnpack(UnbackedEnum::Foo);

        self::assertSame(UnbackedEnum::Foo, $result);
    }

    public function testRoundTripBackedEnum() : void
    {
        self::assertSame(StringBackedEnum::Foo, $this->packAndUnpack(StringBackedEnum::Foo));
    }

    public function testRoundTripEnumNestedInObject() : void
    {
        $obj = (object) [
            'unbacked' => UnbackedEnum::Bar,
            'backed' => StringBackedEnum::Bar,
        ];

        $result = $this->packAndUnpack($obj);

        self::assertInstanceOf(\stdClass::class, $result);
        self::assertSame(UnbackedEnum::Bar, $result->unbacked);
        self::assertSame(StringBackedEnum::Bar, $result->backed);
    }

    public function testAllowedClassesRestrictsEnum() : void
    {
        $packed = $this->packer->pack(UnbackedEnum::Foo);

        $restrictedExt = new ObjectExtension(self::EXT_TYPE, [SimpleDto::class]);
        $unpacker = (new Unpacker())->extendWith($restrictedExt);

        $this->expectException(UnpackingFailedException::class);
        $this->expectExceptionMessage('is not in the allowed classes list');
        $unpacker->reset($packed)->unpack();
    }

    public function testAllowedClassesPermitsEnum() : void
    {
        $ext = new ObjectExtension(self::EXT_TYPE, [UnbackedEnum::class]);
        $packer = (new Packer())->extendWith($ext);
        $unpacker = (new Unpacker())->extendWith($ext);

        $packed = $packer->pack(UnbackedEnum::Baz);

        self::assertSame(UnbackedEnum::Baz, $unpacker->reset($packed)->unpack());
    }

    public function testUnknownEnumCaseThrows() : void
    {
        $packed = $this->rawEnum(UnbackedEnum::class, 'Qux');

        $this->expectException(UnpackingFailedException::class);
        $this->expectExceptionMessage('does not exist');
        $this->unpacker->reset($packed)->unpack();
    }

    public function testGetType() : void
    {
        self::assertSame(0, (new ObjectExtension(0))->getType());
        self::assertSame(2, (new ObjectExtension(2))->getType());
        self::assertSame(127, (new ObjectExtension(127))->getType());
    }

    /**
     * @dataProvider provideInvalidTypes
     */
    public function testInvalidTypeThrows(int $type) : void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ObjectExtension($type);
    }

    public static function provideInvalidTypes() : iterable
    {
        yield [-1];
        yield [128];
    }

    private function packAndUnpack(object $obj) : mixed
    {
        $packed = $this->packer->pack($obj);

        return $this->unpacker->reset($packed)->unpack();
    }

    /**
     * Builds an object payload by hand, bypassing ObjectExtension::pack().
     */
    private function rawObject(string $className, array $map) : string
    {
        return $this->packer->packExt(
            self::EXT_TYPE,
            $this->packer->packStr($className).$this->packer->packMap($map),
        );
    }

    /**
     * Builds an enum payload by hand, bypassing ObjectExtension::pack().
     */
    private function rawEnum(string $className, string $caseName) : string
    {
        return $this->packer->packExt(
            self::EXT_TYPE,
            $this->packer->packStr($className).$this->packer->packStr($caseName),
        );
    }

    /**
     * Builds {"c": {"c": ... {"c": {}} ...}} as stdClass ext payloads.
     * The result contains $wrappers + 1 nested objects.
     */
    private function nestedStdClasses(int $wrappers) : string
    {
        $payload = $this->packer->packExt(self::EXT_TYPE, $this->packer->packStr('')."\x80");
        $prefix = $this->packer->packStr('')."\x81".$this->packer->packStr('c');

        for ($i = 0; $i < $wrappers; ++$i) {
            $payload = $this->packer->packExt(self::EXT_TYPE, $prefix.$payload);
        }

        return $payload;
    }

    /**
     * Builds a chain of $count nested objects: {"c": {"c": ... {}}}.
     */
    private static function nestedObjects(int $count) : \stdClass
    {
        $obj = new \stdClass();

        for ($i = 1; $i < $count; ++$i) {
            $parent = new \stdClass();
            $parent->c = $obj;
            $obj = $parent;
        }

        return $obj;
    }

    private static function chainLength(\stdClass $obj) : int
    {
        $length = 1;

        while (isset($obj->c)) {
            $obj = $obj->c;
            ++$length;
        }

        return $length;
    }
}
