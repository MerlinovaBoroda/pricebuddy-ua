<?php

namespace App\Enums;

/**
 * How well the name of a product in another store matches a tracked product.
 */
enum ListingMatch: string
{
    /** The same model code or the same name. */
    case Exact = 'exact';

    /** The name is longer or shorter, or a detail is missing on one side. */
    case Partial = 'partial';

    /** Another product, an accessory, or a used or demo item. */
    case Different = 'different';
}
