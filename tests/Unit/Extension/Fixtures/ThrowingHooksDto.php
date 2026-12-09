<?php

/**
 * This file is part of the rybakit/msgpack.php package.
 *
 * (c) Eugene Leonovich <gen.work@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MessagePack\Tests\Unit\Extension\Fixtures;

class ThrowingHooksDto
{
    public function __serialize() : array
    {
        throw new \LogicException('boom from __serialize');
    }

    public function __unserialize(array $data) : void
    {
        throw new \LogicException('boom from __unserialize');
    }
}
