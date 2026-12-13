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

use MessagePack\Exception\InsufficientDataException;

final class InsufficientDataUnserializeDto
{
    public function __unserialize(array $data) : void
    {
        throw new InsufficientDataException('Thrown by __unserialize');
    }
}
