<?php

namespace App\Http\Controllers\Api\V1;

/**
 * Backwards-compatible /posts interaction endpoints.
 *
 * The interaction contract (like, comments, repost) is identical for Posts and
 * Postcards, so this controller simply reuses the canonical implementation.
 */
class PostInteractionController extends PostcardInteractionController
{
}
