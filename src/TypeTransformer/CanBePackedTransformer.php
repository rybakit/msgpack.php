<?php

/**
 * This file is part of the rybakit/msgpack.php package.
 *
 * (c) Eugene Leonovich <gen.work@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MessagePack\TypeTransformer;

use MessagePack\CanBePacked;
use MessagePack\CanPack;
use MessagePack\Packer;

/**
 * Packs values that implement CanBePacked (including the built-in Bin, Map
 * and Ext types) by delegating to their own pack() method.
 *
 * Like every transformer, it is consulted in registration order. Register it
 * before catch-all extensions (e.g. ObjectExtension), which would otherwise
 * pack these values themselves.
 */
final class CanBePackedTransformer implements CanPack
{
    /**
     * @param mixed $value
     */
    #[\Override]
    public function pack(Packer $packer, $value) : ?string
    {
        return $value instanceof CanBePacked ? $value->pack($packer) : null;
    }
}
