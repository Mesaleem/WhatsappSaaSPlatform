<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;

/**
 * 2026-12-05 fix — production serves the API from a subfolder (https://sahilmoney.in/WebHubs). public/index.php
 * strips that prefix from REQUEST_URI so the routes match, which also made Laravel think the site root is
 * https://sahilmoney.in. Every url() then dropped "/WebHubs": uploaded post/ad media pointed at a 404 (broken
 * preview, and Meta error 324 because Meta could not fetch the image), and so did the webhook URLs shown in
 * the admin settings and the education fee-receipt / announcement links.
 *
 * index.php records the prefix it stripped in $_SERVER[SERVER_KEY]; this puts it back on the generated root.
 * Routing is unchanged. Nothing happens when the key is absent (local dev, console, tests).
 */
final class SubfolderUrlRoot
{
    public const SERVER_KEY = 'WAPHUB_URL_PREFIX';

    public static function apply(UrlGenerator $url, Request $request, mixed $prefix): void
    {
        if (! is_string($prefix) || ! preg_match('#^/[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#', $prefix)) {
            return;
        }

        $url->forceRootUrl($request->getSchemeAndHttpHost().$prefix);
    }
}
