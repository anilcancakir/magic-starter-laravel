<?php

namespace AnilcanCakir\MagicStarter\Support;

use GdImage;

/**
 * Stands in for PHP's bundled GD, which warns about a flaw it reads past. A system libgd writes that to stderr.
 *
 * Require it in a process of its own: PHP resolves the function once.
 */
function imagecreatefromstring(string $bytes): GdImage|false
{
    trigger_error('gd-png: libpng warning: iCCP: known incorrect sRGB profile', E_USER_WARNING);

    return \imagecreatefromstring($bytes);
}
