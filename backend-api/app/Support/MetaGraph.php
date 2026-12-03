<?php

namespace App\Support;

/**
 * The one Meta Graph / Marketing API version WapHub calls (2026-12-03).
 *
 * v18.0 and v19.0 expired in 2026: Meta silently ran those calls on the oldest live version, and the
 * Marketing API refuses an expired version on any endpoint that changed. v27.0 was released on
 * 2026-11-04. Change it here only; the frontend's Facebook SDK (utils/facebookSdk.ts) must match.
 */
final class MetaGraph
{
    public const VERSION = 'v27.0';

    public const BASE_URL = 'https://graph.facebook.com/'.self::VERSION;
}
