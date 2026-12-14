<?php

/**
 * This file is part of the rybakit/msgpack.php package.
 *
 * (c) Eugene Leonovich <gen.work@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MessagePack\Tests\Perf\Target;

use MessagePack\Extension\TimestampExtension;
use MessagePack\Tests\Perf\Test;
use MessagePack\Unpacker;

class UnpackerTarget implements Target
{
    private $name;
    private $unpacker;

    public function __construct(?string $name = null, ?Unpacker $unpacker = null)
    {
        $this->unpacker = $unpacker ?: new Unpacker('', extensions: [new TimestampExtension()]);
        $this->name = $name ?: get_class($this->unpacker);
    }

    public function getName() : string
    {
        return $this->name;
    }

    public function sanitize(Test $test) : void
    {
    }

    public function perform(Test $test) : void
    {
        $this->unpacker->reset($test->getPacked());
        $this->unpacker->unpack();
    }

    public function calibrate(Test $test) : void
    {
        $test->getPacked();
    }
}
