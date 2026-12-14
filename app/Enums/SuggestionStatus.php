<?php

namespace App\Enums;

/**
 * What happened to a product found in another store. Every checked link is kept, so it
 * is not fetched or suggested again.
 */
enum SuggestionStatus: string
{
    /** Waits for the user. */
    case Pending = 'pending';

    /** An exact match, added without a question. */
    case Added = 'added';

    case Accepted = 'accepted';

    case Rejected = 'rejected';

    /** Another product, never shown. */
    case Ignored = 'ignored';
}
