<?php

/************************************************************************
 * STARISIAN TECHNOLOGIES PROPRIETARY AND CONFIDENTIAL
 * __________________
 *
 * Copyright © 2026 Starisian Technologies (Max Barrett)
 * All Rights Reserved.
 *
 * NOTICE: All information, technical concepts, and intellectual property
 * contained herein are, and remain the property of Starisian Technologies.
 * This material is protected by trade secret, copyright, and patent law.
 *
 * Access to this software is granted strictly under the terms of a
 * Starisian Technologies Service Agreement, Commercial License, or
 * Employment Agreement. Dissemination, reproduction, or reverse
 * engineering of this material is strictly forbidden unless prior
 * written permission is obtained from Starisian Technologies.
 ************************************************************************/

declare(strict_types=1);

namespace StarCache;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * StarResponseController — Response Header Manager
 *
 * The ONLY place in StarCache that sets Cache-Control response headers.
 * Inspired by WordPress VIP's TTL_Manager, but self-contained and
 * WordPress-VIP-free.
 *
 * Eligibility rules (strict, evaluated in order)
 * -----------------------------------------------
 * 1. Authenticated user  → no-cache (hard rule, no exceptions)
 * 2. Method is not GET or HEAD → no-cache
 * 3. DONOTCACHEPAGE defined and truthy → no-cache
 * 4. Other ineligible or private requests → no-cache
 * 5. Cache-Control or Expires already present → bypass storage, preserve policy
 * 6. Otherwise → apply the configured public-cache policy
 *
 * Default policy
 * --------------
 *   Cache-Control: public, max-age=300, stale-while-revalidate=30
 *   Vary: Cookie, Accept-Encoding
 *   X-StarCache-Context: {context-hash}
 *   X-Cache: MISS
 *
 * Overriding TTL values
 * ---------------------
 * Use WP filters before headers are sent:
 *   add_filter('starcache_max_age',                fn() => 600);
 *   add_filter('starcache_stale_while_revalidate', fn() => 60);
 *
 * @package StarCache
 * @author  MaximillianGroup (Max Barrett) <maximilliangroup@gmail.com>
 * @license Proprietary, see LICENSE.md
 */
class StarResponseController
{
    // -------------------------------------------------------------------------
    // Default policy values
    // -------------------------------------------------------------------------

    /** Default public max-age in seconds (5 minutes). */
    public const DEFAULT_MAX_AGE = 300;

    /** Default stale-while-revalidate window in seconds. */
    public const DEFAULT_STALE_WHILE_REVALIDATE = 30;

    /** @var bool Whether headers have been applied for this request. */
    private static bool $applied = false;

    /**
     * Whether upstream Cache-Control/Expires headers existed at the moment
     * apply() ran — captured BEFORE StarCache sets its own headers.
     *
     * null = apply() has not been called yet.
     *
     * @var bool|null
     */
    private static ?bool $hadUpstreamHeaders = null;

    private static bool $bypassRequested = false;

    private static bool $preserveUpstreamHeaders = false;

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Apply the appropriate cache headers for the current response.
     *
     * Idempotent – subsequent calls are no-ops once headers have been applied
     * or once headers_sent() returns true.
     *
     * Called on the WordPress 'send_headers' action at priority 999 so it runs
     * AFTER default-priority (10) plugin/theme callbacks. This ensures that
     * upstream Cache-Control/Expires decisions made by other plugins are already
     * present in headers_list() when Gate 4 executes, making the upstream-header
     * gate reliable.
     */
    public static function apply(): void
    {
        if (self::$applied || headers_sent()) {
            return;
        }

        // Capture upstream state BEFORE StarCache sets any headers of its own.
        // StarPageCache::capturePageOutput() (ob callback, runs at PHP shutdown)
        // uses hadUpstreamHeadersBeforeApply() so it does not mistake StarCache's
        // own Cache-Control for an upstream no-cache decision.
        self::$hadUpstreamHeaders = self::upstreamHeadersExist();

        self::$applied = true;

        // Private or ineligible requests must not retain a public upstream policy.
        if (
            (self::$bypassRequested && !self::$preserveUpstreamHeaders)
            || !self::isEligible()
            || self::hasPrivateResponseHeaders()
        ) {
            self::sendNoCache();
            return;
        }

        if (self::$preserveUpstreamHeaders || self::$hadUpstreamHeaders) {
            self::bypassPreservingUpstream();
            return;
        }

        // All gates passed – apply the public-cache policy
        self::sendPublicCacheHeaders();
    }

    /** Reject shared caching for a private or ineligible request. */
    public static function bypassRequest(): void
    {
        self::$bypassRequested = true;
        self::$preserveUpstreamHeaders = false;
        if (self::$applied && !headers_sent()) {
            self::sendNoCache();
        }
    }

    /** Bypass page storage without changing an upstream cache policy. */
    public static function bypassPreservingUpstream(): void
    {
        self::$bypassRequested = true;
        self::$preserveUpstreamHeaders = true;
        if (self::$applied && !headers_sent()) {
            header('X-Cache: BYPASS');
        }
    }

    /**
     * Explicitly mark the current response as not cacheable.
     *
     * Call this from any plugin or theme that produces uncacheable output.
     * Safe to call at any point before headers_sent().
     */
    public static function doNotCache(): void
    {
        if (!headers_sent()) {
            self::sendNoCache();
        }
        self::$applied = true;
    }

    /**
     * Returns true when the current request is eligible for page caching.
     *
     * This method does NOT set any headers; it is a pure eligibility check
     * used by StarPageCache to decide whether to start output buffering.
     */
    public static function isEligible(): bool
    {
        // Hard rule: authenticated users bypass cache
        if (StarCacheContext::shouldBypass() || (function_exists('is_user_logged_in') && is_user_logged_in())) {
            return false;
        }

        // Shared HTML is only safe on anonymous, uncredentialed document requests.
        if (
            !empty($_COOKIE) || !empty($_SERVER['HTTP_COOKIE']) || !empty($_SERVER['HTTP_AUTHORIZATION'])
            || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) || isset($_SERVER['PHP_AUTH_USER'])
            || isset($_SERVER['HTTP_X_WP_NONCE']) || session_status() === PHP_SESSION_ACTIVE
            || (defined('REST_REQUEST') && REST_REQUEST) || isset($_GET['rest_route'])
            || (defined('DOING_CRON') && DOING_CRON)
        ) {
            return false;
        }

        // Only GET and HEAD
        $method = self::requestMethod();
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }

        // Explicit no-cache flag
        if (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE) {
            return false;
        }

        // WordPress admin area
        if (function_exists('is_admin') && is_admin()) {
            return false;
        }

        // AJAX requests
        if (defined('DOING_AJAX') && DOING_AJAX) {
            return false;
        }

        // WP-CLI
        if (defined('WP_CLI') && WP_CLI) {
            return false;
        }

        // WooCommerce dynamic pages
        if (function_exists('is_woocommerce')) {
            if (function_exists('is_cart') && is_cart()) {
                return false;
            }
            if (function_exists('is_checkout') && is_checkout()) {
                return false;
            }
            if (function_exists('is_account_page') && is_account_page()) {
                return false;
            }
        }

        // Plugin/theme opt-out
        return !(bool) apply_filters('starcache_bypass_page_cache', false);
    }

    public static function hasPrivateResponseHeaders(): bool
    {
        foreach (headers_list() as $header) {
            $lower = strtolower($header);

            if (str_starts_with($lower, 'set-cookie:')) {
                return true;
            }

            if (str_starts_with($lower, 'cache-control:')) {
                if (preg_match('/\b(private|no-store|no-cache)\b/', $lower) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function canUseSharedCache(): bool
    {
        return self::isEligible() && !self::hasPrivateResponseHeaders();
    }

    /** Recheck policy at template selection and again after rendering. */
    public static function canSharePage(): bool
    {
        if (headers_sent() || self::$hadUpstreamHeaders === true || !self::isEligible()) {
            return false;
        }
        $public = false;
        foreach (headers_list() as $header) {
            if (preg_match('/^(set-cookie|location|expires|pragma|www-authenticate):/i', $header)) {
                return false;
            }
            if (stripos($header, 'Cache-Control:') === 0) {
                if (!preg_match('/^Cache-Control: public, max-age=\d+, stale-while-revalidate=\d+$/iD', $header)) {
                    return false;
                }
                $public = true;
            }
            if (
                str_starts_with(strtolower($header), 'vary:')
                && !preg_match('/^vary: *(?:cookie, *)?accept-encoding *$/iD', $header)
            ) {
                return false;
            }
            if (stripos($header, 'Content-Type:') === 0 && stripos($header, 'text/html') === false) {
                return false;
            }
        }
        return $public && http_response_code() === 200;
    }

    /**
     * Mark the response as not cacheable when StarCache has already declared it
     * public, or when it carries private headers. An upstream policy that
     * StarCache did not write is left unchanged.
     */
    public static function withdrawPublicPolicy(): void
    {
        $ownPolicy = self::$applied && !self::$bypassRequested && self::$hadUpstreamHeaders === false;
        if ($ownPolicy || self::hasPrivateResponseHeaders()) {
            self::doNotCache();
        }
    }

    public static function sendCacheTags(): void
    {
        if (headers_sent()) {
            return;
        }

        if (!function_exists('is_singular') || !function_exists('is_archive')) {
            return;
        }

        if (is_singular()) {
            $postId = function_exists('get_queried_object_id') ? get_queried_object_id() : 0;
            if ($postId) {
                header('X-Cache-Tags: post-' . (int) $postId);
            }
        } elseif (is_archive() || is_home() || is_front_page()) {
            header('X-Cache-Tags: archive');
        }
    }

    /**
     * Replay stored content headers, keeping any that this request already set.
     *
     * @param list<string> $headers Validated header lines.
     */
    public static function replayHeaders(array $headers): void
    {
        $current = [];
        foreach (headers_list() as $line) {
            $current[strtolower(explode(':', $line, 2)[0])] = true;
        }
        foreach ($headers as $line) {
            if (!isset($current[strtolower(explode(':', $line, 2)[0])])) {
                header($line, false);
            }
        }
    }

    /** Keep this request's security headers on a hit. */
    public static function hit(): void
    {
        header('X-Cache: HIT');
    }

    /**
     * Reset internal state (used in tests / when switching blogs).
     */
    public static function reset(): void
    {
        self::$applied = false;
        self::$hadUpstreamHeaders = null;
        self::$bypassRequested = false;
        self::$preserveUpstreamHeaders = false;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Emit the default public-cache policy headers.
     * This is the ONLY place Cache-Control is written for cacheable responses.
     */
    private static function sendPublicCacheHeaders(): void
    {
        $maxAge = self::sanitizeDirectiveSeconds(
            apply_filters('starcache_max_age', self::DEFAULT_MAX_AGE),
            self::DEFAULT_MAX_AGE
        );
        $swr = self::sanitizeDirectiveSeconds(
            apply_filters('starcache_stale_while_revalidate', self::DEFAULT_STALE_WHILE_REVALIDATE),
            self::DEFAULT_STALE_WHILE_REVALIDATE
        );

        header('Cache-Control: public, max-age=' . $maxAge . ', stale-while-revalidate=' . $swr);

        // Vary on Cookie + Accept-Encoding so that CDNs serve correct context buckets.
        header('Vary: Cookie, Accept-Encoding');
        header('X-Cache: MISS');

        // Debug header: context hash for cache-bucket verification.
        header('X-StarCache-Context: ' . StarCacheContext::hash());
    }

    /**
     * Normalize cache directive durations to a safe, non-negative integer.
     *
     * Negative or non-sensical values from third-party filters can result in
     * invalid Cache-Control headers. This guard keeps header output valid and
     * predictable while still allowing plugin-level TTL customization.
     *
     * @param mixed $value Requested TTL value from filter callbacks.
     * @param int $fallback Default value used when the request is invalid.
     */
    private static function sanitizeDirectiveSeconds(mixed $value, int $fallback): int
    {
        if (!is_numeric($value)) {
            return max(0, $fallback);
        }

        $seconds = (int) $value;
        if ($seconds < 0) {
            return max(0, $fallback);
        }

        return $seconds;
    }

    /**
     * Emit no-cache headers.
     */
    private static function sendNoCache(): void
    {
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('X-Cache: BYPASS');
    }

    private static function requestMethod(): string
    {
        if (!array_key_exists('REQUEST_METHOD', $_SERVER) || !is_string($_SERVER['REQUEST_METHOD'])) {
            return 'GET';
        }
        return strtoupper($_SERVER['REQUEST_METHOD']);
    }

    /**
     * Return true when Cache-Control or Expires was already set by an upstream
     * plugin at the time apply() ran — i.e. BEFORE StarCache set its own headers.
     *
     * Use this in ob callbacks (e.g. capturePageOutput) where StarCache's own
     * Cache-Control is already in headers_list() and calling upstreamHeadersExist()
     * directly would always return true.
     *
     * Returns false if apply() has not been called yet.
     */
    public static function hadUpstreamHeadersBeforeApply(): bool
    {
        return self::$hadUpstreamHeaders ?? false;
    }

    /**
     * Return true when Cache-Control or Expires is already set (upstream decision).
     *
     * Public so that StarPageCache can consult the same gate before persisting
     * a captured response – preventing HTML from being stored when another plugin
     * has already declared the response non-cacheable.
     */
    public static function upstreamHeadersExist(): bool
    {
        foreach (headers_list() as $header) {
            $lower = strtolower($header);
            if (preg_match('/^(cache-control|expires):/', $lower)) {
                return true;
            }
        }
        return false;
    }
}
