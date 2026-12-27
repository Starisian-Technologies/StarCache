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

use Exception;

/**
 * StarPageCache
 *
 * Provides full-page output-buffer caching and fragment (partial) caching for
 * WordPress, with first-class Varnish integration.
 *
 * Architecture alignment
 * ----------------------
 * - Cache eligibility is determined by StarResponseController::isEligible()
 *   (single gate, no duplicate logic).
 * - Cache-Control headers are set ONLY by StarResponseController::apply().
 * - Context (device / experiment) is resolved by StarCacheContext::resolve()
 *   BEFORE startPageCache() is called.  The context hash is embedded in every
 *   page and fragment cache key so different context buckets are served
 *   independently without cache poisoning.
 * - Invalidation uses StarVersionStore::bump() rather than direct entry
 *   deletion.  A version bump makes all keys built with the old version
 *   unreachable; entries expire naturally on their TTL.
 * - Varnish PURGE requests are still sent for edge-cache invalidation.
 * - X-Cache-Tags headers are emitted for targeted CDN tag-based purging.
 *
 * Fragment / partial cache
 * ------------------------
 *   if (!\StarCache\StarPageCache::getFragment('sidebar')) {
 *       get_sidebar();
 *       \StarCache\StarPageCache::saveFragment('sidebar');
 *   }
 *
 * @package StarCache
 * @author  MaximillianGroup (Max Barrett) <maximilliangroup@gmail.com>
 * @license Proprietary, see LICENSE.md
 */
class StarPageCache
{
    /** Cache group for full pages. */
    private const GROUP_PAGE = 'starcache_page';

    /** Cache group for fragments. */
    private const GROUP_FRAG = 'starcache_frag';

    /** Default full-page TTL in seconds (10 minutes). */
    public const TTL_PAGE = 600;

    /** Default fragment TTL in seconds (1 hour). */
    public const TTL_FRAG = 3600;

    /** Varnish host/port – override with VARNISH_HOST / VARNISH_PORT constants. */
    private const VARNISH_HOST = '127.0.0.1';
    private const VARNISH_PORT = 6081;

    /** @var string|null Cache key for the page currently being buffered. */
    private static ?string $currentPageKey = null;

    private static ?int $bufferLevel = null;

    private static bool $servingHit = false;

    // -------------------------------------------------------------------------
    // Full-page cache
    // -------------------------------------------------------------------------

    /**
     * Start output buffering for pages that are eligible for caching.
     *
     * Must be called AFTER StarCacheContext::resolve() has run.
     * Called on the 'init' hook (priority 1) via starcache.php.
     */
    public static function startPageCache(): void
    {
        if (!StarResponseController::isEligible() || StarResponseController::hasPrivateResponseHeaders()) {
            StarResponseController::bypassRequest();
            return;
        }

        if (StarResponseController::upstreamHeadersExist()) {
            StarResponseController::bypassPreservingUpstream();
        }

        // Keep buffering at init, but allow routing and access checks to finish
        // before a hit can terminate WordPress. REST and redirects never select a template.
        $key = self::buildPageKey();
        if (ob_start([self::class, 'capturePageOutput'])) {
            self::$bufferLevel = ob_get_level();
        }
        add_filter('template_include', static function (string $template) use ($key): string {
            if (!StarResponseController::canSharePage()) {
                if (!StarResponseController::isEligible() || StarResponseController::hasPrivateResponseHeaders()) {
                    StarResponseController::bypassRequest();
                } elseif (StarResponseController::hadUpstreamHeadersBeforeApply()) {
                    StarResponseController::bypassPreservingUpstream();
                } else {
                    StarResponseController::doNotCache();
                }
                return $template;
            }
            $cached = StarCacheAdapter::get($key, self::GROUP_PAGE);
            if (is_array($cached) && is_string($cached['html'] ?? null)) {
                if (self::serveCachedPage($cached)) {
                    exit;
                }
                StarResponseController::doNotCache();
                return $template;
            }
            self::$currentPageKey = $key;
            return $template;
        }, PHP_INT_MAX);
    }

    /**
     * Output-buffer callback: persist the captured HTML and return it.
     *
     * Note: Cache-Control headers are NOT set here – that is StarResponseController's
     * responsibility, which runs on the 'send_headers' / 'wp' action.
     *
     * @param string $html  The complete page HTML.
     * @param int    $phase Output handler phase.
     * @return string       The same HTML (unmodified).
     */
    public static function capturePageOutput(string $html, int $phase): string
    {
        if (self::$servingHit) {
            return $html;
        }

        if (($phase & PHP_OUTPUT_HANDLER_CLEAN) !== 0) {
            // Nothing is stored. Once this buffer is gone no later phase can
            // recheck privacy, so the public policy must not outlive it.
            if (($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0) {
                self::$currentPageKey = null;
                StarResponseController::withdrawPublicPolicy();
            }
            return $html;
        }

        if (($phase & PHP_OUTPUT_HANDLER_FINAL) === 0) {
            self::$currentPageKey = null;
            StarResponseController::doNotCache();
            return $html;
        }

        if (self::$currentPageKey === null || strlen(trim($html)) < 10) {
            if (StarResponseController::hasPrivateResponseHeaders()) {
                StarResponseController::doNotCache();
            }
            return $html;
        }

        // Recheck status, redirects and late privacy headers after rendering.
        if (!StarResponseController::canSharePage()) {
            StarResponseController::doNotCache();
            return $html;
        }

        $filteredTtl = apply_filters('starcache_page_ttl', self::TTL_PAGE);
        $ttl         = is_numeric($filteredTtl) ? (int) $filteredTtl : self::TTL_PAGE;
        $payload = [
            'html' => $html,
            'time' => time(),
            'headers' => self::contentHeaders(headers_list()),
        ];

        if (!StarCacheAdapter::set(self::$currentPageKey, $payload, $ttl, self::GROUP_PAGE)) {
            error_log('[StarCache] Page cache write failed.');
            StarResponseController::doNotCache();
            return $html;
        }
        self::sendCacheTags();

        return $html;
    }

    /**
     * Validate on both write and read, including payloads from older versions.
     * @param array<mixed> $headers
     * @return list<string>
     */
    private static function contentHeaders(array $headers): array
    {
        $safe = [];
        foreach ($headers as $line) {
            if (!is_string($line) || preg_match('/[\x00-\x1f\x7f]/', $line)) {
                continue;
            }
            if (
                preg_match('/^(?:content-language|x-robots-tag):/i', $line)
                || preg_match('~^content-type: *text/html(?:; *charset=[a-z0-9._-]+)?$~i', $line)
                || preg_match('/^vary: *(?:cookie, *)?accept-encoding *$/i', $line)
                || preg_match('~^link: *<[^?@<>]+>; *rel="?canonical"?$~i', $line)
            ) {
                $safe[] = $line;
            }
        }
        return $safe;
    }

    /**
     * Serve cached HTML using the current request's headers.
     *
     * @param array<mixed,mixed> $cached  Payload stored by capturePageOutput().
     */
    private static function serveCachedPage(array $cached): bool
    {
        $level = self::$bufferLevel;
        if ($level === null || ob_get_level() < $level) {
            return false;
        }
        // Leave the entire stack intact when a plugin owns a non-removable buffer.
        $buffers = array_slice(ob_get_status(true), $level - 1);
        if (($buffers[0]['name'] ?? '') !== self::class . '::capturePageOutput') {
            return false;
        }
        foreach ($buffers as $buffer) {
            if (($buffer['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                return false;
            }
        }
        // Finalize nested handlers into our own buffer: they may still add private
        // headers, and their output must survive if the hit is declined.
        $closed = 0;
        while (ob_get_level() > $level) {
            if (!ob_end_flush()) {
                break;
            }
            $closed++;
        }
        $finalized = ob_get_level() === $level;
        if (
            !$finalized
            || StarResponseController::hasPrivateResponseHeaders()
            || !StarResponseController::canSharePage()
        ) {
            // Keep the nesting depth that the owners of the closed buffers expect.
            while ($closed-- > 0) {
                ob_start();
            }
            self::$currentPageKey = null;
            StarResponseController::doNotCache();
            return false;
        }
        self::$servingHit = true;
        if (!ob_end_clean()) {
            self::$servingHit = false;
            self::$currentPageKey = null;
            StarResponseController::doNotCache();
            return false;
        }
        self::$bufferLevel = null;
        StarResponseController::replayHeaders(
            self::contentHeaders(is_array($cached['headers'] ?? null) ? $cached['headers'] : [])
        );
        StarResponseController::hit();
        self::sendCacheTags();
        $html = $cached['html'] ?? '';
        echo is_string($html) ? $html : '';
        return true;
    }

    // -------------------------------------------------------------------------
    // Fragment / partial cache
    // -------------------------------------------------------------------------

    /**
     * Return a cached fragment, or start output buffering so the caller can
     * generate and cache it.
     *
     * Pattern:
     *   if (!StarPageCache::getFragment('sidebar')) {
     *       // … render sidebar …
     *       StarPageCache::saveFragment('sidebar');
     *   }
     *
     * The TTL is specified on the paired saveFragment() call, not here.
     *
     * @param string $name  Unique fragment identifier.
     * @return bool  True if cached content was echoed; false if caller must render.
     */
    public static function getFragment(string $name): bool
    {
        if (!StarResponseController::canUseSharedCache()) {
            ob_start();
            return false;
        }
        $key    = self::buildFragmentKey($name);
        $cached = StarCacheAdapter::get($key, self::GROUP_FRAG);

        if (is_string($cached)) {
            echo $cached;
            return true;
        }

        ob_start();
        return false;
    }

    /**
     * End output buffering, cache the output under $name, and echo it.
     *
     * @param string $name  Same identifier used in the matching getFragment() call.
     * @param int    $ttl   Time-to-live in seconds.
     */
    public static function saveFragment(string $name, int $ttl = self::TTL_FRAG): void
    {
        $output = ob_get_clean();
        if ($output === false) {
            return;
        }

        $key = self::buildFragmentKey($name);
        if (
            StarResponseController::canUseSharedCache()
            && !StarCacheAdapter::set($key, $output, $ttl, self::GROUP_FRAG)
        ) {
            error_log('[StarCache] Fragment cache write failed.');
        }
        echo $output;
    }

    /**
     * Invalidate a single cached fragment by name.
     *
     * @param string $name
     */
    public static function deleteFragment(string $name): void
    {
        $key = self::buildFragmentKey($name);
        StarCacheAdapter::delete($key, self::GROUP_FRAG);
    }

    // -------------------------------------------------------------------------
    // Cache invalidation
    // -------------------------------------------------------------------------

    /**
     * Invalidate page and fragment caches when a post is saved.
     *
     * Uses version bumping (preferred) so that all cache entries that embedded
     * the old content version naturally become unreachable.  Also sends a
     * targeted Varnish PURGE request for the specific post URL.
     *
     * @param int      $postId
     * @param \WP_Post $post
     */
    public static function purgeOnSave(int $postId, \WP_Post $post): void
    {
        if (
            (function_exists('wp_is_post_revision')  && wp_is_post_revision($postId)) ||
            (function_exists('wp_is_post_autosave') && wp_is_post_autosave($postId))
        ) {
            return;
        }

        // Version bump makes ALL pages/fragments built with the old version
        // unreachable – no need to enumerate individual keys.
        $pages = StarVersionStore::bump(StarVersionStore::GROUP_PAGES);
        $objects = StarVersionStore::bump(StarVersionStore::GROUP_OBJECTS);
        $purged = $pages > 0 && $objects > 0;

        // A runtime-only fallback cannot invalidate the disconnected persistent cache.
        $hasPersistentBackend = defined('WP_REDIS_HOST')
            || defined('WP_REDIS_PORT')
            || extension_loaded('redis')
            || class_exists('\Predis\Client')
            || defined('MEMCACHED_SERVERS')
            || extension_loaded('memcached')
            || defined('MEMCACHE_SERVER_HOST')
            || defined('MEMCACHE_SERVER_PORT')
            || extension_loaded('memcache');
        if (
            $hasPersistentBackend
            && StarCacheAdapter::getBackend() === StarCacheAdapter::BACKEND_WP
            && StarCacheAdapter::getBackendCapabilities()['wp_object_cache_mode'] === 'runtime'
        ) {
            $purged = false;
        }

        // Send Varnish PURGE for the specific URL as well (edge cache)
        if (self::isVarnishEnabled()) {
            $url = function_exists('get_permalink') ? get_permalink($postId) : null;
            if ($url) {
                $purged = self::varnishPurge($url) && $purged;
            }
            $homeUrl = function_exists('home_url') ? home_url('/') : null;
            if ($homeUrl) {
                $purged = self::varnishPurge($homeUrl) && $purged;
            }
        }

        if (!$purged) {
            self::logMessage('Post invalidation incomplete for post ' . $postId . '. Retry the flush after recovery.');
            return;
        }
        do_action('starcache_after_purge', $postId, $post);
    }

    /**
     * Invalidate on post status transition (e.g. draft → publish).
     *
     * @param string   $new
     * @param string   $old
     * @param \WP_Post $post
     */
    public static function purgeOnStatusChange(string $new, string $old, \WP_Post $post): void
    {
        if ($new === $old) {
            return;
        }
        if (in_array($new, ['publish', 'trash'], true) || $old === 'publish') {
            self::purgeOnSave($post->ID, $post);
        }
    }

    /**
     * Purge a specific URL from the object cache and Varnish.
     *
     * This is kept for backward compatibility and for callers that need
     * targeted invalidation of a known URL.
     *
     * @param string $url
     */
    public static function purgeUrl(string $url): void
    {
        // Build the key that would have been used for this URL at the current
        // version – note this will NOT clear entries built with older versions,
        // but those will expire naturally.
        $key = self::buildPageKeyFromUrl($url);
        StarCacheAdapter::delete($key, self::GROUP_PAGE);

        if (self::isVarnishEnabled()) {
            self::varnishPurge($url);
        }
    }

    // -------------------------------------------------------------------------
    // Backward-compatible bypass helper
    // -------------------------------------------------------------------------

    /**
     * Returns true when the current request must not be served from cache.
     *
     * Delegates to StarResponseController::isEligible() so the eligibility
     * logic lives in exactly one place.
     */
    public static function shouldBypass(): bool
    {
        return !StarResponseController::isEligible();
    }

    // -------------------------------------------------------------------------
    // Varnish helpers
    // -------------------------------------------------------------------------

    /**
     * Emit X-Cache-Tags header for targeted CDN / Varnish purging.
     *
     * This method only emits informational tag headers – it does NOT set
     * Cache-Control (that is StarResponseController's job).
     */
    public static function sendCacheTags(): void
    {
        StarResponseController::sendCacheTags();
    }

    /**
     * Send an HTTP PURGE request to Varnish for the given URL.
     *
     * @param string $url
     */
    private static function varnishPurge(string $url): bool
    {
        $host = defined('VARNISH_HOST') ? VARNISH_HOST : self::VARNISH_HOST;
        $port = defined('VARNISH_PORT') ? (int) VARNISH_PORT : self::VARNISH_PORT;

        $parsed      = wp_parse_url($url);
        if (!is_array($parsed)) {
            self::logMessage('Varnish PURGE skipped: malformed URL.');
            return false;
        }
        $path        = ($parsed['path'] ?? '/');
        $requestHost = 'localhost';
        if (array_key_exists('host', $parsed) && is_string($parsed['host']) && $parsed['host'] !== '') {
            $requestHost = self::sanitizeHost($parsed['host']);
        } else {
            $requestHost = self::currentRequestHost();
        }

        if (!empty($parsed['query'])) {
            $path .= '?' . $parsed['query'];
        }

        if ($requestHost === '') {
            $requestHost = 'localhost';
        }

        $args = [
            'method'    => 'PURGE',
            'timeout'   => 5,
            'sslverify' => false,
            'headers'   => ['Host' => $requestHost],
        ];

        $purgeUrl = 'http://' . $host . ':' . $port . $path;
        $response = wp_remote_request($purgeUrl, $args);

        if ($response instanceof \WP_Error) {
            self::logMessage('Varnish PURGE transport failed.');
            return false;
        }
        $status = wp_remote_retrieve_response_code($response);
        if (!is_numeric($status) || $status < 200 || $status >= 300) {
            self::logMessage('Varnish PURGE failed with HTTP status ' . (int) $status);
            return false;
        }
        return true;
    }

    // -------------------------------------------------------------------------
    // Key construction
    // -------------------------------------------------------------------------

    /**
     * Build the context-aware, versioned cache key for the current request URL.
     */
    private static function buildPageKey(): string
    {
        return self::buildPageKeyFromUrl(self::currentUrl());
    }

    /**
     * Build the context-aware, versioned cache key for a given URL.
     * Uses StarCacheKey::build() so that context and version are automatically
     * included and all key construction rules are applied consistently.
     *
     * The URL is hashed because request URLs are unbounded, while
     * StarCacheKey rejects references longer than its maximum length.
     *
     * @param string $url
     */
    private static function buildPageKeyFromUrl(string $url): string
    {
        return StarCacheKey::build(
            'page-v3|' . StarCacheKey::star_hashKey($url),
            null,
            StarVersionStore::GROUP_PAGES
        );
    }

    /**
     * Build the context-aware, versioned cache key for a named fragment.
     *
     * @param string $name
     */
    private static function buildFragmentKey(string $name): string
    {
        return StarCacheKey::build('fragment-v2|' . $name, null, StarVersionStore::GROUP_OBJECTS);
    }

    // -------------------------------------------------------------------------
    // Utilities
    // -------------------------------------------------------------------------

    /**
     * Returns the full URL of the current request.
     */
    private static function currentUrl(): string
    {
        $scheme = (function_exists('is_ssl') && is_ssl()) ? 'https' : 'http';
        $host   = self::currentRequestHost();
        $uri    = self::currentRequestUri();

        return $scheme . '://' . $host . $uri;
    }

    /**
     * Returns true when Varnish integration is enabled.
     */
    private static function isVarnishEnabled(): bool
    {
        return (bool) apply_filters('starcache_varnish_enabled', defined('VARNISH_HOST'));
    }

    /**
     * Return a safe host value for cache keys and PURGE headers.
     */
    private static function currentRequestHost(): string
    {
        if (array_key_exists('HTTP_HOST', $_SERVER) && is_string($_SERVER['HTTP_HOST'])) {
            $host = self::sanitizeHost($_SERVER['HTTP_HOST']);
            if ($host !== '') {
                return $host;
            }
        }

        if (function_exists('home_url')) {
            $homeHost = wp_parse_url(home_url('/'), PHP_URL_HOST);
            if (is_string($homeHost)) {
                $homeHost = self::sanitizeHost($homeHost);
                if ($homeHost !== '') {
                    return $homeHost;
                }
            }
        }

        return 'localhost';
    }

    /**
     * Return a safe request URI for cache keys.
     */
    private static function currentRequestUri(): string
    {
        if (array_key_exists('REQUEST_URI', $_SERVER) && is_string($_SERVER['REQUEST_URI'])) {
            $uri = preg_replace('/[\x00-\x1F\x7F]/', '', $_SERVER['REQUEST_URI']) ?? '';
            if ($uri !== '' && str_starts_with($uri, '/')) {
                return $uri;
            }
        }

        return '/';
    }

    /**
     * Normalize a host/header value to a safe subset.
     */
    private static function sanitizeHost(string $host): string
    {
        $host = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $host) ?? '');
        if ($host === '' || strpbrk($host, "/\\?#@\t\n\r\0\x0B ") !== false) {
            return '';
        }

        $parsedHost = wp_parse_url('http://' . $host, PHP_URL_HOST);
        if (!is_string($parsedHost) || $parsedHost === '') {
            return '';
        }

        $validatedHost = '';
        $ipAddress     = filter_var($parsedHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6);
        if ($ipAddress !== false) {
            $validatedHost = str_contains($ipAddress, ':')
                ? '[' . strtolower($ipAddress) . ']'
                : strtolower($ipAddress);
        } else {
            $domain = filter_var($parsedHost, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);
            if ($domain === false) {
                return '';
            }
            $validatedHost = strtolower($domain);
        }

        $parsedPort = wp_parse_url('http://' . $host, PHP_URL_PORT);
        if ($parsedPort !== null) {
            if (!is_int($parsedPort) || $parsedPort < 1 || $parsedPort > 65535) {
                return '';
            }
            $validatedHost .= ':' . $parsedPort;
        }

        return $validatedHost;
    }

    /**
     * Log a page-cache warning via StarExceptionHandler when available.
     */
    private static function logMessage(string $message): void
    {
        $exception = new \RuntimeException($message);
        if (class_exists('\StarExceptionHandler')) {
            $logger = \StarExceptionHandler::star_getInstance();
            $logger->star_handleException($exception);
        } else {
            error_log("[StarCache] {$message}");
        }
    }
}
