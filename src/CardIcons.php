<?php

declare(strict_types=1);

namespace Anis\Partners;

/** Selects which card icons the logo addresses point to; presentation only. */
enum CardIcons: string
{
    /** Leaves the older PNG or JPEG images. */
    case Unspecified = 'Unspecified';
    /** Requests the new icons as SVG. */
    case Svg = 'Svg';
    /** Requests the new icons as PNG. */
    case Png = 'Png';
}
