# msgpack.php

[![Quality Assurance](https://github.com/rybakit/msgpack.php/workflows/QA/badge.svg)](https://github.com/rybakit/msgpack.php/actions?query=workflow%3AQA)
[![Code Coverage](https://scrutinizer-ci.com/g/rybakit/msgpack.php/badges/coverage.png?b=master)](https://scrutinizer-ci.com/g/rybakit/msgpack.php/?branch=master)
[![Mentioned in Awesome PHP](https://awesome.re/mentioned-badge.svg)](https://github.com/ziadoz/awesome-php#data-structure-and-storage)

A pure PHP implementation of the [MessagePack](https://msgpack.org/) serialization format.


## Features

 * Fully compliant with the latest [MessagePack specification](https://github.com/msgpack/msgpack/blob/master/spec.md)
 * Supports [streaming unpacking](#unpacking)
 * Supports [handling unsigned 64-bit integers](#unpacking-modes)
 * Supports [object serialization](#objectextension)
 * [Fully tested](https://github.com/rybakit/msgpack.php/actions?query=workflow%3AQA)
 * [Relatively fast](#performance)


## Table of contents

 * [Installation](#installation)
 * [Usage](#usage)
   * [Packing](#packing)
   * [Unpacking](#unpacking)
 * [Custom types](#custom-types)
   * [Type transformers](#type-transformers)
     * [CanBePackedTransformer](#canbepackedtransformer)
     * [Other transformers](#other-transformers)
   * [Extensions](#extensions)
     * [Timestamp](#timestamp)
     * [ObjectExtension](#objectextension)
 * [Exceptions](#exceptions)
 * [Tests](#tests)
   * [Fuzzing](#fuzzing)
   * [Performance](#performance)
 * [License](#license)


## Installation

This library requires PHP 8.2 or newer on a 64-bit platform. Install it with [Composer](https://getcomposer.org):

```sh
composer require rybakit/msgpack
```


## Usage

### Packing

To pack values, create a `Packer` and call `pack()`:

```php
$packer = new Packer();
$packed = $packer->pack($value);
```

For a one-off call, you can use the static `MessagePack::pack()` method instead:

```php
$packed = MessagePack::pack($value);
```

A bare `new Packer()` has no extensions or transformers registered, while `MessagePack::pack()` uses the built-in
[`TimestampExtension`](#timestamp) and [`CanBePackedTransformer`](#canbepackedtransformer). If you want to configure a
packer while keeping those defaults, start with `MessagePack::packer()`:

```php
$packer = MessagePack::packer()->extendWith($myExtension);
```

The packer chooses a MessagePack type based on the PHP value. Since PHP arrays can represent both MessagePack arrays and
maps, the default behavior depends on their keys: sequential keys (`0`, `1`, `2`, and so on) produce an array, while
other keys produce a map:

```php
$mpArr1 = $packer->pack([1, 2]);               // MP array [1, 2]
$mpArr2 = $packer->pack([0 => 1, 1 => 2]);     // MP array [1, 2]
$mpMap1 = $packer->pack([0 => 1, 2 => 3]);     // MP map {0: 1, 2: 3}
$mpMap2 = $packer->pack([1 => 2, 2 => 3]);     // MP map {1: 2, 2: 3}
$mpMap3 = $packer->pack(['a' => 1, 'b' => 2]); // MP map {a: 1, b: 2}
```

To encode a sequential PHP array as a MessagePack map, call `packMap()`:

```php
$mpMap = $packer->packMap([1, 2]); // {0: 1, 1: 2}
```

For more control, `Packer` also provides methods for packing specific MessagePack types:

```php
$packer->packNil();           // MP nil
$packer->packBool(true);      // MP bool
$packer->packInt(42);         // MP int
$packer->packFloat(M_PI);     // MP float (32 or 64)
$packer->packFloat32(M_PI);   // MP float 32
$packer->packFloat64(M_PI);   // MP float 64
$packer->packStr('foo');      // MP str
$packer->packBin("\x80");     // MP bin
$packer->packArray([1, 2]);   // MP array
$packer->packMap(['a' => 1]); // MP map
$packer->packExt(1, "\xaa");  // MP ext
```

> *For packing custom values, see [Custom types](#custom-types).*


#### Packing modes

Use `Packer` or the `MessagePack` helpers to choose how strings, arrays, and floats are encoded. The defaults are shown
in bold:

| Mode                          | Description                                                  |
| ----------------------------- | ------------------------------------------------------------ |
| **`StringMode::ForceString`** | Packs PHP strings as MessagePack UTF-8 strings               |
| `StringMode::ForceBinary`     | Packs PHP strings as MessagePack binary data                 |
| `StringMode::Detect`          | Detects MessagePack str/bin type automatically               |
|                               |                                                              |
| `ArrayMode::ForceArray`       | Packs PHP arrays as MessagePack arrays                       |
| `ArrayMode::ForceMap`         | Packs PHP arrays as MessagePack maps                         |
| **`ArrayMode::Detect`**       | Detects MessagePack array/map type automatically             |
|                               |                                                              |
| `FloatMode::Float32`          | Packs PHP floats as 32-bit MessagePack floats                |
| **`FloatMode::Float64`**      | Packs PHP floats as 64-bit MessagePack floats                |

> *The `Detect` modes inspect strings and arrays to choose their MessagePack types, which can add overhead for large
> values. When you know the type in advance, choose a fixed mode. To specify a type for one value, wrap it in `Map` or
> `Bin`. The `MessagePack` helpers handle these wrappers automatically. With a bare `new Packer()`, register
> [`CanBePackedTransformer`](#canbepackedtransformer).*

For example, this packer detects whether strings should use MessagePack `str` or `bin` types and encodes floats as
32-bit values:

```php
// detect str/bin type and pack PHP 64-bit floats (doubles) as MP 32-bit floats
$packer = new Packer(
    stringMode: StringMode::Detect,
    floatMode: FloatMode::Float32,
);
```


### Unpacking

`Unpacker` stores packed bytes in an internal buffer and tracks the current read position, called the offset. To replace
the buffer and read its first value, create an `Unpacker` and call `unpackFrom($packed)`:

```php
$unpacker = new Unpacker();
$value = $unpacker->unpackFrom($packed);
```

Each call to `unpack()` reads the next value from the current offset. To replace the buffer and leave the offset at the
beginning without unpacking a value, call `reset($packed)`.

For a single value, you can skip managing an `Unpacker` and call `MessagePack::unpack()` instead:

```php
$value = MessagePack::unpack($packed);
```

The `MessagePack::unpacker()` helper returns an unpacker with [`TimestampExtension`](#timestamp) already registered.
You can add [other extensions](#extensions) with `extendWith()`.

By default, the unpacker allows up to 128 nested arrays or maps. If your data needs a different limit, pass another
maximum depth to `unpack()` or `unpackFrom()`:

```php
$value = $unpacker->unpack(256); // unpack from the current offset
$value = $unpacker->unpackFrom($packed, 256); // replace the buffer and unpack from its beginning
```

When data arrives in chunks, append each chunk and call `unpackAvailable()`. The method returns all complete messages
and leaves any incomplete trailing message in the buffer for the next chunk. Malformed data and other unpacking failures
still throw exceptions:

```php
while ($chunk = ...) {
    $unpacker->append($chunk);
    foreach ($unpacker->unpackAvailable() as $message) {
        // Handle the message.
    }
}
```

Use `seek()` to move to a specific position in the buffer, or `skip()` to advance from the current position:

```php
$unpacker->seek(42); // set position equal to 42 bytes
$unpacker->seek(-8); // set position to 8 bytes before the end of the buffer
$unpacker->skip(10); // advance 10 bytes from the current position
```

To check how much unread data remains, use `getRemainingCount()` or `hasRemaining()`. When you no longer need bytes that
have already been read, call `release()` to remove them from the buffer:

```php
$unreadBytesCount = $unpacker->getRemainingCount();
$hasUnreadBytes = $unpacker->hasRemaining();
$releasedBytesCount = $unpacker->release();
```

To read raw packed bytes from the current position, use `read()`:

```php
$packedData = $unpacker->read(2); // read 2 bytes
```

Alongside `unpack()`, `Unpacker` provides methods for reading specific MessagePack types:

```php
$unpacker->unpackNil();   // PHP null
$unpacker->unpackBool();  // PHP bool
$unpacker->unpackInt();   // PHP int
$unpacker->unpackFloat(); // PHP float
$unpacker->unpackStr();   // PHP UTF-8 string
$unpacker->unpackBin();   // PHP binary string
$unpacker->unpackArray(); // PHP sequential array
$unpacker->unpackMap();   // PHP associative array
$unpacker->unpackExt();   // PHP MessagePack\Type\Ext object
```


#### Unpacking modes

To choose how integers outside PHP's `int` range are returned, set `BigIntMode` when creating an `Unpacker` or calling
`MessagePack::unpacker()` or `MessagePack::unpack()`. The default is shown in bold:

| Mode                       | Description                                                              |
| -------------------------- | ------------------------------------------------------------------------ |
| **`BigIntMode::AsString`** | Returns large integers as strings <sup>[1]</sup>                         |
| `BigIntMode::AsGmp`        | Returns large integers as `GMP` objects <sup>[2]</sup>                   |
| `BigIntMode::AsDecimal`    | Returns large integers as `Decimal\Decimal` objects <sup>[3]</sup>       |

> *1. MessagePack supports unsigned 64-bit integers, but values above PHP's maximum do not fit PHP's signed `int` type.*
>
> *2. Make sure the [GMP](https://www.php.net/manual/en/book.gmp.php) extension is enabled.*
>
> *3. Make sure the [Decimal](https://php-decimal.github.io/) extension is enabled.*


For example, the same unsigned 64-bit value can be returned as a string, `GMP` object, or `Decimal\Decimal` object,
depending on the selected mode:

```php
$packedUint64 = "\xcf"."\xff\xff\xff\xff"."\xff\xff\xff\xff";

$unpacker = new Unpacker($packedUint64);
var_dump($unpacker->unpack()); // string(20) "18446744073709551615"

$unpacker = new Unpacker($packedUint64, bigIntMode: BigIntMode::AsGmp);
var_dump($unpacker->unpack()); // object(GMP) {...}

$unpacker = new Unpacker($packedUint64, bigIntMode: BigIntMode::AsDecimal);
var_dump($unpacker->unpack()); // object(Decimal\Decimal) {...}
```


### Custom types

In addition to the [basic MessagePack types](https://github.com/msgpack/msgpack/blob/master/spec.md#type-system), the
library can serialize and deserialize other PHP values. Use a type transformer when the value should be packed as a
basic MessagePack type, or an extension when it needs a custom MessagePack extension type.

#### Type transformers

A type transformer lets a `Packer` serialize values that need custom handling. Each transformer implements
[CanPack](src/CanPack.php) and must be registered with the packer. Transformers handle packing only.

##### CanBePackedTransformer

`CanBePackedTransformer` calls the `pack()` method on objects that implement the
[CanBePacked](src/CanBePacked.php) interface, allowing them to serialize themselves as basic MessagePack types. The
built-in `Map`, `Bin`, and `Ext` types use this interface, and your classes can implement it too. The `MessagePack`
helpers register this transformer automatically. If you instantiate `Packer` directly, add it yourself:

```php
$packer = new Packer(transformers: [new CanBePackedTransformer()]);

$packedMap = $packer->pack(new Map([1, 2, 3]));
```

When you register multiple transformers, the packer checks them in registration order.

##### Other transformers

To handle built-in or third-party classes you cannot modify, or values such as resources, use a separate transformer.
The library includes `StreamTransformer` for streams and `TraversableTransformer` for traversable values, and you can
write your own for other value types.

```php
$packer = new Packer(transformers: [new StreamTransformer()]);

$packedBin = $packer->pack(fopen('/path/to/file', 'r+'));
```

For `Traversable` values, choose whether to encode them as a MessagePack array or map. `toArray()` packs the values as
an array, while `toMap()` preserves their keys and values in a map:

```php
$packer = new Packer(transformers: [TraversableTransformer::toMap()]);
$packedMap = $packer->pack(new ArrayIterator(['a' => 1, 'b' => 2]));
```

#### Extensions

Unlike type transformers, extensions handle both *packing* and *unpacking* by encoding values as
[MessagePack extension types](https://github.com/msgpack/msgpack/blob/master/spec.md#extension-types).

To use an extension, implement the [Extension](src/Extension.php) interface and register it with both the packer and
unpacker.

[`Timestamp`](#timestamp) is the only predefined extension type in the specification. You can define
application-specific types by choosing a unique ID from `0` to `127`. The library also provides
[`ObjectExtension`](#objectextension) for PHP objects and enums.

> *For more extension examples, browse the [examples/MessagePack](examples/MessagePack) directory. This
> [article](https://dev.to/tarantool/advanced-messagepack-capabilities-4735) shows how extension types can be useful.*

##### Timestamp

The [predefined Timestamp extension type](https://github.com/msgpack/msgpack/blob/master/spec.md#timestamp-extension-type)
is handled by `TimestampExtension`. A `Timestamp` stores a number of seconds and an optional adjustment in nanoseconds.
Register the extension with both packer and unpacker to round-trip a timestamp:

```php
$timestampExtension = new TimestampExtension();

$packer = (new Packer())->extendWith($timestampExtension);
$unpacker = (new Unpacker())->extendWith($timestampExtension);

$packedTimestamp = $packer->pack(Timestamp::now());
$timestamp = $unpacker->unpackFrom($packedTimestamp);

$seconds = $timestamp->getSeconds();
$nanoseconds = $timestamp->getNanoseconds();
```

The `MessagePack` helpers register `TimestampExtension` automatically, so you can also use them directly:

```php
$packedTimestamp = MessagePack::pack(Timestamp::now());
$timestamp = MessagePack::unpack($packedTimestamp);
```

##### ObjectExtension

`ObjectExtension` is an application-specific extension for PHP objects and enums. Give it a unique extension ID and
pass the classes or enums it may unpack as the second argument:

```php
$objectExtension = new ObjectExtension(1, [MyDto::class]);

$packer = (new Packer())->extendWith($objectExtension);
$unpacker = (new Unpacker())->extendWith($objectExtension);

$packed = $packer->pack(new MyDto('Alice'));
$dto = $unpacker->unpackFrom($packed);
```

When packing, `ObjectExtension` uses `__serialize()` if the class defines it and otherwise packs public properties.
When unpacking, it calls `__unserialize()` if available and otherwise assigns public properties. Constructors are not
called.

By default, only `stdClass` can be unpacked. Add any other expected classes or enums to the allowlist. You can use
`ObjectExtension::allowAll()` to permit every class, but only with trusted payloads because it can enable PHP object
injection.

Because `ObjectExtension` can handle many objects, register it after more specific extensions or transformers so they
can process their values first. Starting with `MessagePack::packer()` and adding it with `extendWith()` preserves the
built-in registration order.

> *See [examples/object.php](examples/object.php) for a runnable example.*


## Exceptions

Packing failures raise `PackingFailedException`, while unpacking failures raise `UnpackingFailedException`. If the
buffer does not contain a complete value, the unpacker raises `InsufficientDataException`.

## Tests

From the repository root, install the development dependencies and run the test suite with:

```sh
composer install
vendor/bin/phpunit
```

If you prefer Docker, build the test image first:

```sh
./dockerfile.sh | docker build -t msgpack -
```

This builds an image named `msgpack` with PHP 8.4. To use a different PHP image, set `PHP_IMAGE` when building:

```sh
PHP_IMAGE='php:8.3-cli' ./dockerfile.sh | docker build -t msgpack -
```

> *For a list of available PHP images, see the [official PHP image page on Docker Hub](https://hub.docker.com/_/php).*

Once the image is built, run the unit tests with:

```sh
docker run --rm -v $PWD:/msgpack -w /msgpack msgpack
```


### Fuzzing

The repository includes a [PHP-Fuzzer](https://github.com/nikic/PHP-Fuzzer) target for checking how the unpacker handles
malformed data. Run it with:

```sh
php-fuzzer fuzz tests/fuzz_unpacker.php
```


### Performance

To benchmark the packer and unpacker, run:

```sh
php -n -dzend_extension=opcache.so \
-dpcre.jit=1 -dopcache.enable=1 -dopcache.enable_cli=1 \
tests/bench.php
```

<details>
<summary><strong>Example output</strong></summary>

```
Filter: MessagePack\Tests\Perf\Filter\ListFilter
Rounds: 3
Iterations: 100000

=======================================
Test/Target            Packer  Unpacker
---------------------------------------
nil .................. 0.0030... 0.0139
false ................ 0.0037... 0.0144
true ................. 0.0040... 0.0137
7-bit uint #1 ........ 0.0052... 0.0120
7-bit uint #2 ........ 0.0059... 0.0114
7-bit uint #3 ........ 0.0061... 0.0119
5-bit sint #1 ........ 0.0067... 0.0126
5-bit sint #2 ........ 0.0064... 0.0132
5-bit sint #3 ........ 0.0066... 0.0135
8-bit uint #1 ........ 0.0078... 0.0200
8-bit uint #2 ........ 0.0077... 0.0212
8-bit uint #3 ........ 0.0086... 0.0203
16-bit uint #1 ....... 0.0111... 0.0271
16-bit uint #2 ....... 0.0115... 0.0260
16-bit uint #3 ....... 0.0103... 0.0273
32-bit uint #1 ....... 0.0116... 0.0326
32-bit uint #2 ....... 0.0118... 0.0332
32-bit uint #3 ....... 0.0127... 0.0325
64-bit uint #1 ....... 0.0140... 0.0277
64-bit uint #2 ....... 0.0134... 0.0294
64-bit uint #3 ....... 0.0134... 0.0281
8-bit int #1 ......... 0.0086... 0.0241
8-bit int #2 ......... 0.0089... 0.0225
8-bit int #3 ......... 0.0085... 0.0229
16-bit int #1 ........ 0.0118... 0.0280
16-bit int #2 ........ 0.0121... 0.0270
16-bit int #3 ........ 0.0109... 0.0274
32-bit int #1 ........ 0.0128... 0.0346
32-bit int #2 ........ 0.0118... 0.0339
32-bit int #3 ........ 0.0135... 0.0368
64-bit int #1 ........ 0.0138... 0.0276
64-bit int #2 ........ 0.0132... 0.0286
64-bit int #3 ........ 0.0137... 0.0274
64-bit int #4 ........ 0.0180... 0.0285
64-bit float #1 ...... 0.0134... 0.0284
64-bit float #2 ...... 0.0125... 0.0275
64-bit float #3 ...... 0.0126... 0.0283
fix string #1 ........ 0.0035... 0.0133
fix string #2 ........ 0.0094... 0.0216
fix string #3 ........ 0.0094... 0.0222
fix string #4 ........ 0.0091... 0.0241
8-bit string #1 ...... 0.0122... 0.0301
8-bit string #2 ...... 0.0118... 0.0304
8-bit string #3 ...... 0.0119... 0.0315
16-bit string #1 ..... 0.0150... 0.0388
16-bit string #2 ..... 0.1545... 0.1665
32-bit string ........ 0.1570... 0.1756
wide char string #1 .. 0.0091... 0.0236
wide char string #2 .. 0.0122... 0.0313
8-bit binary #1 ...... 0.0100... 0.0302
8-bit binary #2 ...... 0.0123... 0.0324
8-bit binary #3 ...... 0.0126... 0.0327
16-bit binary ........ 0.0168... 0.0372
32-bit binary ........ 0.1588... 0.1754
fix array #1 ......... 0.0042... 0.0131
fix array #2 ......... 0.0294... 0.0367
fix array #3 ......... 0.0412... 0.0472
16-bit array #1 ...... 0.1378... 0.1596
16-bit array #2 ........... S........ S
32-bit array .............. S........ S
complex array ........ 0.1865... 0.2283
fix map #1 ........... 0.0725... 0.1048
fix map #2 ........... 0.0319... 0.0405
fix map #3 ........... 0.0356... 0.0665
fix map #4 ........... 0.0465... 0.0497
16-bit map #1 ........ 0.2540... 0.3028
16-bit map #2 ............. S........ S
32-bit map ................ S........ S
complex map .......... 0.2372... 0.2710
fixext 1 ............. 0.0283... 0.0358
fixext 2 ............. 0.0291... 0.0371
fixext 4 ............. 0.0302... 0.0355
fixext 8 ............. 0.0288... 0.0384
fixext 16 ............ 0.0293... 0.0359
8-bit ext ............ 0.0302... 0.0439
16-bit ext ........... 0.0334... 0.0499
32-bit ext ........... 0.1845... 0.1888
32-bit timestamp #1 .. 0.0337... 0.0547
32-bit timestamp #2 .. 0.0335... 0.0560
64-bit timestamp #1 .. 0.0371... 0.0575
64-bit timestamp #2 .. 0.0374... 0.0542
64-bit timestamp #3 .. 0.0356... 0.0533
96-bit timestamp #1 .. 0.0362... 0.0699
96-bit timestamp #2 .. 0.0381... 0.0701
96-bit timestamp #3 .. 0.0367... 0.0687
=======================================
Total                  2.7618    4.0820
Skipped                     4         4
Failed                      0         0
Ignored                     0         0
```
</details>

To run the same benchmark with JIT enabled, use:

```sh
php -n -dzend_extension=opcache.so \
-dpcre.jit=1 -dopcache.jit_buffer_size=64M -dopcache.jit=tracing -dopcache.enable=1 -dopcache.enable_cli=1 \
tests/bench.php
```

<details>
<summary><strong>Example output</strong></summary>

```
Filter: MessagePack\Tests\Perf\Filter\ListFilter
Rounds: 3
Iterations: 100000

=======================================
Test/Target            Packer  Unpacker
---------------------------------------
nil .................. 0.0005... 0.0054
false ................ 0.0004... 0.0059
true ................. 0.0004... 0.0059
7-bit uint #1 ........ 0.0010... 0.0047
7-bit uint #2 ........ 0.0010... 0.0046
7-bit uint #3 ........ 0.0010... 0.0046
5-bit sint #1 ........ 0.0025... 0.0046
5-bit sint #2 ........ 0.0023... 0.0046
5-bit sint #3 ........ 0.0024... 0.0045
8-bit uint #1 ........ 0.0043... 0.0081
8-bit uint #2 ........ 0.0043... 0.0079
8-bit uint #3 ........ 0.0041... 0.0080
16-bit uint #1 ....... 0.0064... 0.0095
16-bit uint #2 ....... 0.0064... 0.0091
16-bit uint #3 ....... 0.0064... 0.0094
32-bit uint #1 ....... 0.0085... 0.0114
32-bit uint #2 ....... 0.0077... 0.0122
32-bit uint #3 ....... 0.0077... 0.0120
64-bit uint #1 ....... 0.0085... 0.0159
64-bit uint #2 ....... 0.0086... 0.0157
64-bit uint #3 ....... 0.0086... 0.0158
8-bit int #1 ......... 0.0042... 0.0080
8-bit int #2 ......... 0.0042... 0.0080
8-bit int #3 ......... 0.0042... 0.0081
16-bit int #1 ........ 0.0065... 0.0095
16-bit int #2 ........ 0.0065... 0.0090
16-bit int #3 ........ 0.0056... 0.0085
32-bit int #1 ........ 0.0067... 0.0107
32-bit int #2 ........ 0.0066... 0.0106
32-bit int #3 ........ 0.0063... 0.0104
64-bit int #1 ........ 0.0072... 0.0162
64-bit int #2 ........ 0.0073... 0.0174
64-bit int #3 ........ 0.0072... 0.0164
64-bit int #4 ........ 0.0077... 0.0161
64-bit float #1 ...... 0.0053... 0.0135
64-bit float #2 ...... 0.0053... 0.0135
64-bit float #3 ...... 0.0052... 0.0135
fix string #1 ....... -0.0002... 0.0044
fix string #2 ........ 0.0035... 0.0067
fix string #3 ........ 0.0035... 0.0077
fix string #4 ........ 0.0033... 0.0078
8-bit string #1 ...... 0.0059... 0.0110
8-bit string #2 ...... 0.0063... 0.0121
8-bit string #3 ...... 0.0064... 0.0124
16-bit string #1 ..... 0.0099... 0.0146
16-bit string #2 ..... 0.1522... 0.1474
32-bit string ........ 0.1511... 0.1483
wide char string #1 .. 0.0039... 0.0084
wide char string #2 .. 0.0073... 0.0123
8-bit binary #1 ...... 0.0040... 0.0112
8-bit binary #2 ...... 0.0075... 0.0123
8-bit binary #3 ...... 0.0077... 0.0129
16-bit binary ........ 0.0096... 0.0145
32-bit binary ........ 0.1535... 0.1479
fix array #1 ......... 0.0008... 0.0061
fix array #2 ......... 0.0121... 0.0165
fix array #3 ......... 0.0193... 0.0222
16-bit array #1 ...... 0.0607... 0.0479
16-bit array #2 ........... S........ S
32-bit array .............. S........ S
complex array ........ 0.0749... 0.0824
fix map #1 ........... 0.0329... 0.0431
fix map #2 ........... 0.0161... 0.0189
fix map #3 ........... 0.0205... 0.0262
fix map #4 ........... 0.0252... 0.0205
16-bit map #1 ........ 0.1016... 0.0927
16-bit map #2 ............. S........ S
32-bit map ................ S........ S
complex map .......... 0.1096... 0.1030
fixext 1 ............. 0.0157... 0.0161
fixext 2 ............. 0.0175... 0.0183
fixext 4 ............. 0.0156... 0.0185
fixext 8 ............. 0.0163... 0.0184
fixext 16 ............ 0.0164... 0.0182
8-bit ext ............ 0.0158... 0.0207
16-bit ext ........... 0.0203... 0.0219
32-bit ext ........... 0.1614... 0.1539
32-bit timestamp #1 .. 0.0195... 0.0249
32-bit timestamp #2 .. 0.0188... 0.0260
64-bit timestamp #1 .. 0.0207... 0.0281
64-bit timestamp #2 .. 0.0212... 0.0291
64-bit timestamp #3 .. 0.0207... 0.0295
96-bit timestamp #1 .. 0.0222... 0.0358
96-bit timestamp #2 .. 0.0228... 0.0353
96-bit timestamp #3 .. 0.0210... 0.0319
=======================================
Total                  1.6432    1.9674
Skipped                     4         4
Failed                      0         0
Ignored                     0         0
```
</details>

Use the following environment variables to adjust the benchmark defaults:

| Name                | Default                                                                     |
|---------------------|-----------------------------------------------------------------------------|
| MP_BENCH_TARGETS    | `pure_p,pure_u`, *see the [list](tests/bench.php#L83) of available targets* |
| MP_BENCH_ITERATIONS | `100_000`                                                                   |
| MP_BENCH_DURATION   | *not set*                                                                   |
| MP_BENCH_ROUNDS     | `3`                                                                         |
| MP_BENCH_TESTS      | `-@slow`, *see the [list](tests/DataProvider.php) of available tests*       |

For example, these settings run one million iterations for five rounds and let you select tests by name, group, or
regular expression:

```sh
export MP_BENCH_TARGETS=pure_p
export MP_BENCH_ITERATIONS=1000000
export MP_BENCH_ROUNDS=5
# a comma separated list of test names
export MP_BENCH_TESTS='complex array, complex map'
# or a group name
# export MP_BENCH_TESTS='-@slow' // @pecl_comp
# or a regexp
# export MP_BENCH_TESTS='/complex (array|map)/'
```

If you have the PHP msgpack extension installed, you can optionally include it in the benchmark with:

```sh
MP_BENCH_TARGETS=pure_p,pure_u,pecl_p,pecl_u \
php -n -dextension=msgpack.so -dzend_extension=opcache.so \
-dpcre.jit=1 -dopcache.enable=1 -dopcache.enable_cli=1 \
tests/bench.php
```

<details>
<summary><strong>Example output</strong></summary>

```
Filter: MessagePack\Tests\Perf\Filter\ListFilter
Rounds: 3
Iterations: 100000

=====================================================================
Test/Target            Packer  Unpacker  msgpack_pack  msgpack_unpack
---------------------------------------------------------------------
nil .................. 0.0031... 0.0141 ...... 0.0055 ........ 0.0064
false ................ 0.0039... 0.0154 ...... 0.0056 ........ 0.0053
true ................. 0.0038... 0.0139 ...... 0.0056 ........ 0.0044
7-bit uint #1 ........ 0.0061... 0.0110 ...... 0.0059 ........ 0.0046
7-bit uint #2 ........ 0.0065... 0.0119 ...... 0.0042 ........ 0.0029
7-bit uint #3 ........ 0.0054... 0.0117 ...... 0.0045 ........ 0.0025
5-bit sint #1 ........ 0.0047... 0.0103 ...... 0.0038 ........ 0.0022
5-bit sint #2 ........ 0.0048... 0.0117 ...... 0.0038 ........ 0.0022
5-bit sint #3 ........ 0.0046... 0.0102 ...... 0.0038 ........ 0.0023
8-bit uint #1 ........ 0.0063... 0.0174 ...... 0.0039 ........ 0.0031
8-bit uint #2 ........ 0.0063... 0.0167 ...... 0.0040 ........ 0.0029
8-bit uint #3 ........ 0.0063... 0.0168 ...... 0.0039 ........ 0.0030
16-bit uint #1 ....... 0.0092... 0.0222 ...... 0.0049 ........ 0.0030
16-bit uint #2 ....... 0.0096... 0.0227 ...... 0.0042 ........ 0.0046
16-bit uint #3 ....... 0.0123... 0.0274 ...... 0.0059 ........ 0.0051
32-bit uint #1 ....... 0.0136... 0.0331 ...... 0.0060 ........ 0.0048
32-bit uint #2 ....... 0.0130... 0.0336 ...... 0.0070 ........ 0.0048
32-bit uint #3 ....... 0.0127... 0.0329 ...... 0.0051 ........ 0.0048
64-bit uint #1 ....... 0.0126... 0.0268 ...... 0.0055 ........ 0.0049
64-bit uint #2 ....... 0.0135... 0.0281 ...... 0.0052 ........ 0.0046
64-bit uint #3 ....... 0.0131... 0.0274 ...... 0.0069 ........ 0.0044
8-bit int #1 ......... 0.0077... 0.0236 ...... 0.0058 ........ 0.0044
8-bit int #2 ......... 0.0087... 0.0244 ...... 0.0058 ........ 0.0048
8-bit int #3 ......... 0.0084... 0.0241 ...... 0.0055 ........ 0.0049
16-bit int #1 ........ 0.0112... 0.0271 ...... 0.0048 ........ 0.0045
16-bit int #2 ........ 0.0124... 0.0292 ...... 0.0057 ........ 0.0049
16-bit int #3 ........ 0.0118... 0.0270 ...... 0.0058 ........ 0.0050
32-bit int #1 ........ 0.0137... 0.0366 ...... 0.0058 ........ 0.0051
32-bit int #2 ........ 0.0133... 0.0366 ...... 0.0056 ........ 0.0049
32-bit int #3 ........ 0.0129... 0.0350 ...... 0.0052 ........ 0.0048
64-bit int #1 ........ 0.0145... 0.0254 ...... 0.0034 ........ 0.0025
64-bit int #2 ........ 0.0097... 0.0214 ...... 0.0034 ........ 0.0025
64-bit int #3 ........ 0.0096... 0.0287 ...... 0.0059 ........ 0.0050
64-bit int #4 ........ 0.0143... 0.0277 ...... 0.0059 ........ 0.0046
64-bit float #1 ...... 0.0134... 0.0281 ...... 0.0057 ........ 0.0052
64-bit float #2 ...... 0.0141... 0.0281 ...... 0.0057 ........ 0.0050
64-bit float #3 ...... 0.0144... 0.0282 ...... 0.0057 ........ 0.0050
fix string #1 ........ 0.0036... 0.0143 ...... 0.0066 ........ 0.0053
fix string #2 ........ 0.0107... 0.0222 ...... 0.0065 ........ 0.0068
fix string #3 ........ 0.0116... 0.0245 ...... 0.0063 ........ 0.0069
fix string #4 ........ 0.0105... 0.0253 ...... 0.0083 ........ 0.0077
8-bit string #1 ...... 0.0126... 0.0318 ...... 0.0075 ........ 0.0088
8-bit string #2 ...... 0.0121... 0.0295 ...... 0.0076 ........ 0.0086
8-bit string #3 ...... 0.0125... 0.0293 ...... 0.0130 ........ 0.0093
16-bit string #1 ..... 0.0159... 0.0368 ...... 0.0117 ........ 0.0086
16-bit string #2 ..... 0.1547... 0.1686 ...... 0.1516 ........ 0.1373
32-bit string ........ 0.1558... 0.1729 ...... 0.1511 ........ 0.1396
wide char string #1 .. 0.0098... 0.0237 ...... 0.0066 ........ 0.0065
wide char string #2 .. 0.0128... 0.0291 ...... 0.0061 ........ 0.0082
8-bit binary #1 ........... I........ I ........... F ............. I
8-bit binary #2 ........... I........ I ........... F ............. I
8-bit binary #3 ........... I........ I ........... F ............. I
16-bit binary ............. I........ I ........... F ............. I
32-bit binary ............. I........ I ........... F ............. I
fix array #1 ......... 0.0040... 0.0129 ...... 0.0120 ........ 0.0058
fix array #2 ......... 0.0279... 0.0390 ...... 0.0143 ........ 0.0165
fix array #3 ......... 0.0415... 0.0463 ...... 0.0162 ........ 0.0187
16-bit array #1 ...... 0.1349... 0.1628 ...... 0.0334 ........ 0.0341
16-bit array #2 ........... S........ S ........... S ............. S
32-bit array .............. S........ S ........... S ............. S
complex array ............. I........ I ........... F ............. F
fix map #1 ................ I........ I ........... F ............. I
fix map #2 ........... 0.0345... 0.0391 ...... 0.0143 ........ 0.0168
fix map #3 ................ I........ I ........... F ............. I
fix map #4 ........... 0.0459... 0.0473 ...... 0.0151 ........ 0.0163
16-bit map #1 ........ 0.2518... 0.2962 ...... 0.0400 ........ 0.0490
16-bit map #2 ............. S........ S ........... S ............. S
32-bit map ................ S........ S ........... S ............. S
complex map .......... 0.2380... 0.2682 ...... 0.0545 ........ 0.0579
fixext 1 .................. I........ I ........... F ............. F
fixext 2 .................. I........ I ........... F ............. F
fixext 4 .................. I........ I ........... F ............. F
fixext 8 .................. I........ I ........... F ............. F
fixext 16 ................. I........ I ........... F ............. F
8-bit ext ................. I........ I ........... F ............. F
16-bit ext ................ I........ I ........... F ............. F
32-bit ext ................ I........ I ........... F ............. F
32-bit timestamp #1 ....... I........ I ........... F ............. F
32-bit timestamp #2 ....... I........ I ........... F ............. F
64-bit timestamp #1 ....... I........ I ........... F ............. F
64-bit timestamp #2 ....... I........ I ........... F ............. F
64-bit timestamp #3 ....... I........ I ........... F ............. F
96-bit timestamp #1 ....... I........ I ........... F ............. F
96-bit timestamp #2 ....... I........ I ........... F ............. F
96-bit timestamp #3 ....... I........ I ........... F ............. F
=====================================================================
Total                  1.5625    2.3866        0.7735          0.7243
Skipped                     4         4             4               4
Failed                      0         0            24              17
Ignored                    24        24             0               7
```
</details>


To run this comparison with JIT enabled, use:

```sh
MP_BENCH_TARGETS=pure_p,pure_u,pecl_p,pecl_u \
php -n -dextension=msgpack.so -dzend_extension=opcache.so \
-dpcre.jit=1 -dopcache.jit_buffer_size=64M -dopcache.jit=tracing -dopcache.enable=1 -dopcache.enable_cli=1 \
tests/bench.php
```

<details>
<summary><strong>Example output</strong></summary>

```
Filter: MessagePack\Tests\Perf\Filter\ListFilter
Rounds: 3
Iterations: 100000

=====================================================================
Test/Target            Packer  Unpacker  msgpack_pack  msgpack_unpack
---------------------------------------------------------------------
nil .................. 0.0001... 0.0052 ...... 0.0053 ........ 0.0042
false ................ 0.0007... 0.0060 ...... 0.0057 ........ 0.0043
true ................. 0.0008... 0.0060 ...... 0.0056 ........ 0.0041
7-bit uint #1 ........ 0.0031... 0.0046 ...... 0.0062 ........ 0.0041
7-bit uint #2 ........ 0.0021... 0.0043 ...... 0.0062 ........ 0.0041
7-bit uint #3 ........ 0.0022... 0.0044 ...... 0.0061 ........ 0.0040
5-bit sint #1 ........ 0.0030... 0.0048 ...... 0.0062 ........ 0.0040
5-bit sint #2 ........ 0.0032... 0.0046 ...... 0.0062 ........ 0.0040
5-bit sint #3 ........ 0.0031... 0.0046 ...... 0.0062 ........ 0.0040
8-bit uint #1 ........ 0.0054... 0.0079 ...... 0.0062 ........ 0.0050
8-bit uint #2 ........ 0.0051... 0.0079 ...... 0.0064 ........ 0.0044
8-bit uint #3 ........ 0.0051... 0.0082 ...... 0.0062 ........ 0.0044
16-bit uint #1 ....... 0.0077... 0.0094 ...... 0.0065 ........ 0.0045
16-bit uint #2 ....... 0.0077... 0.0094 ...... 0.0063 ........ 0.0045
16-bit uint #3 ....... 0.0077... 0.0095 ...... 0.0064 ........ 0.0047
32-bit uint #1 ....... 0.0088... 0.0119 ...... 0.0063 ........ 0.0043
32-bit uint #2 ....... 0.0089... 0.0117 ...... 0.0062 ........ 0.0039
32-bit uint #3 ....... 0.0089... 0.0118 ...... 0.0063 ........ 0.0044
64-bit uint #1 ....... 0.0097... 0.0155 ...... 0.0063 ........ 0.0045
64-bit uint #2 ....... 0.0095... 0.0153 ...... 0.0061 ........ 0.0045
64-bit uint #3 ....... 0.0096... 0.0156 ...... 0.0063 ........ 0.0047
8-bit int #1 ......... 0.0053... 0.0083 ...... 0.0062 ........ 0.0044
8-bit int #2 ......... 0.0052... 0.0080 ...... 0.0062 ........ 0.0044
8-bit int #3 ......... 0.0052... 0.0080 ...... 0.0062 ........ 0.0043
16-bit int #1 ........ 0.0089... 0.0097 ...... 0.0069 ........ 0.0046
16-bit int #2 ........ 0.0075... 0.0093 ...... 0.0063 ........ 0.0043
16-bit int #3 ........ 0.0075... 0.0094 ...... 0.0062 ........ 0.0046
32-bit int #1 ........ 0.0086... 0.0122 ...... 0.0063 ........ 0.0044
32-bit int #2 ........ 0.0087... 0.0120 ...... 0.0066 ........ 0.0046
32-bit int #3 ........ 0.0086... 0.0121 ...... 0.0060 ........ 0.0044
64-bit int #1 ........ 0.0096... 0.0149 ...... 0.0060 ........ 0.0045
64-bit int #2 ........ 0.0096... 0.0157 ...... 0.0062 ........ 0.0044
64-bit int #3 ........ 0.0096... 0.0160 ...... 0.0063 ........ 0.0046
64-bit int #4 ........ 0.0097... 0.0157 ...... 0.0061 ........ 0.0044
64-bit float #1 ...... 0.0079... 0.0153 ...... 0.0056 ........ 0.0044
64-bit float #2 ...... 0.0079... 0.0152 ...... 0.0057 ........ 0.0045
64-bit float #3 ...... 0.0079... 0.0155 ...... 0.0057 ........ 0.0044
fix string #1 ........ 0.0010... 0.0045 ...... 0.0071 ........ 0.0044
fix string #2 ........ 0.0048... 0.0075 ...... 0.0070 ........ 0.0060
fix string #3 ........ 0.0048... 0.0086 ...... 0.0068 ........ 0.0060
fix string #4 ........ 0.0050... 0.0088 ...... 0.0070 ........ 0.0059
8-bit string #1 ...... 0.0081... 0.0129 ...... 0.0069 ........ 0.0062
8-bit string #2 ...... 0.0086... 0.0128 ...... 0.0069 ........ 0.0065
8-bit string #3 ...... 0.0086... 0.0126 ...... 0.0115 ........ 0.0065
16-bit string #1 ..... 0.0105... 0.0137 ...... 0.0128 ........ 0.0068
16-bit string #2 ..... 0.1510... 0.1486 ...... 0.1526 ........ 0.1391
32-bit string ........ 0.1517... 0.1475 ...... 0.1504 ........ 0.1370
wide char string #1 .. 0.0044... 0.0085 ...... 0.0067 ........ 0.0057
wide char string #2 .. 0.0081... 0.0125 ...... 0.0069 ........ 0.0063
8-bit binary #1 ........... I........ I ........... F ............. I
8-bit binary #2 ........... I........ I ........... F ............. I
8-bit binary #3 ........... I........ I ........... F ............. I
16-bit binary ............. I........ I ........... F ............. I
32-bit binary ............. I........ I ........... F ............. I
fix array #1 ......... 0.0014... 0.0059 ...... 0.0132 ........ 0.0055
fix array #2 ......... 0.0146... 0.0156 ...... 0.0155 ........ 0.0148
fix array #3 ......... 0.0211... 0.0229 ...... 0.0179 ........ 0.0180
16-bit array #1 ...... 0.0673... 0.0498 ...... 0.0343 ........ 0.0388
16-bit array #2 ........... S........ S ........... S ............. S
32-bit array .............. S........ S ........... S ............. S
complex array ............. I........ I ........... F ............. F
fix map #1 ................ I........ I ........... F ............. I
fix map #2 ........... 0.0148... 0.0180 ...... 0.0156 ........ 0.0179
fix map #3 ................ I........ I ........... F ............. I
fix map #4 ........... 0.0252... 0.0201 ...... 0.0214 ........ 0.0167
16-bit map #1 ........ 0.1027... 0.0836 ...... 0.0388 ........ 0.0510
16-bit map #2 ............. S........ S ........... S ............. S
32-bit map ................ S........ S ........... S ............. S
complex map .......... 0.1104... 0.1010 ...... 0.0556 ........ 0.0602
fixext 1 .................. I........ I ........... F ............. F
fixext 2 .................. I........ I ........... F ............. F
fixext 4 .................. I........ I ........... F ............. F
fixext 8 .................. I........ I ........... F ............. F
fixext 16 ................. I........ I ........... F ............. F
8-bit ext ................. I........ I ........... F ............. F
16-bit ext ................ I........ I ........... F ............. F
32-bit ext ................ I........ I ........... F ............. F
32-bit timestamp #1 ....... I........ I ........... F ............. F
32-bit timestamp #2 ....... I........ I ........... F ............. F
64-bit timestamp #1 ....... I........ I ........... F ............. F
64-bit timestamp #2 ....... I........ I ........... F ............. F
64-bit timestamp #3 ....... I........ I ........... F ............. F
96-bit timestamp #1 ....... I........ I ........... F ............. F
96-bit timestamp #2 ....... I........ I ........... F ............. F
96-bit timestamp #3 ....... I........ I ........... F ............. F
=====================================================================
Total                  0.9642    1.0909        0.8224          0.7213
Skipped                     4         4             4               4
Failed                      0         0            24              17
Ignored                    24        24             0               7
```
</details>

> *These example results use msgpack extension v2.1.2, which does not support **ext**, **bin**, or UTF-8 **str** types.*


## License

The library is released under the MIT License. See the [LICENSE](LICENSE) file for details.
