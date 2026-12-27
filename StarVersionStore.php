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
 * StarVersionStore — Version-based cache invalidation
 *
 * Maintains monotonically-increasing integer version counters for named groups.
 * When a version is bumped the counter increments, which causes all subsequent
 * cache-key lookups (which embed the version) to miss automatically.
 * Stale entries expire naturally on their own TTL — no flush required.
 *
 * This avoids the thundering-herd problem caused by global cache flushes and
 * is consistent with how WordPress VIP handles cache invalidation without
 * relying on `wp_cache_flush()`.
 *
 * Built-in groups
 * ---------------
 *   GROUP_PAGES   — full-page cache entries (bumped on save_post / status change)
 *   GROUP_QUERIES — WP_Query results       (bumped on clean_post_cache)
 *   GROUP_OBJECTS — arbitrary object cache (bumped for fragment / data cache)
 *
 * WP-CLI integration
 * ------------------
 *   wp starcache flush  → bumps all groups (NOT a global flush)
 *   wp starcache status → shows backend + context
 *
 * @package StarCache
 * @author  MaximillianGroup (Max Barrett) <maximilliangroup@gmail.com>
 * @license Proprietary, see LICENSE.md
 */
class StarVersionStore
{
    // -------------------------------------------------------------------------
    // Group name constants
    // -------------------------------------------------------------------------

    /** Full-page cache version group. */
    public const GROUP_PAGES   = 'pages';

    /** WP_Query / SQL result cache version group. */
    public const GROUP_QUERIES = 'queries';

    /** Arbitrary object / fragment cache version group. */
    public const GROUP_OBJECTS = 'objects';

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    private const KEY_PREFIX  = 'sc_ver_';
    private const CACHE_GROUP = 'starcache_version';
    private const INITIAL_VER = 1;

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Return the current version number for a named group.
     *
     * @param  string $group  Logical group name (use GROUP_* constants).
     * @return int            Version number (≥ 1).
     */
    public static function get(string $group): int
    {
        $key     = self::buildKey($group);
        $version = StarCacheAdapter::get($key, self::CACHE_GROUP);
        return ($version !== false && is_int($version)) ? $version : self::INITIAL_VER;
    }

    /**
     * Increment the version for a named group by 1.
     *
     * All cache entries whose keys embedded the previous version number are
     * now effectively unreachable and will expire naturally.
     *
     * @param  string $group  Logical group name.
     * @return int            The new version, or zero if the write failed.
     */
    public static function bump(string $group): int
    {
        $key        = self::buildKey($group);
        $newVersion = self::atomicBump($key);
        if ($newVersion === 0) {
            return 0;
        }
        do_action('starcache_version_bumped', $group, $newVersion);
        return $newVersion;
    }

    /**
     * Reset a group's version back to the initial value (1).
     *
     * Use only for testing or after a full cache flush on deploy.
     *
     * @param string $group
     */
    public static function reset(string $group): void
    {
        if (!StarCacheAdapter::set(self::buildKey($group), self::INITIAL_VER, 0, self::CACHE_GROUP)) {
            error_log('[StarCache] Cache version reset failed.');
        }
    }

    /**
     * Bump all built-in groups at once.
     * Called by WP-CLI `wp starcache flush` — NOT a global cache flush.
     */
    public static function bumpAll(): bool
    {
        $pages = self::bump(self::GROUP_PAGES);
        $queries = self::bump(self::GROUP_QUERIES);
        $objects = self::bump(self::GROUP_OBJECTS);
        return min($pages, $queries, $objects) > 0;
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    /**
     * Build the raw (non-hashed) storage key for a version counter.
     *
     * Keys are scoped to the current blog ID for multisite isolation.
     */
    private static function buildKey(string $group): string
    {
        $blogId = function_exists('get_current_blog_id') ? get_current_blog_id() : 1;
        return self::KEY_PREFIX . $blogId . '_' . hash('sha256', $group);
    }

    /**
     * Bump a version key using the adapter storage format.
     *
     * Version keys may already exist as adapter-serialized values, so backend-
     * specific raw counter APIs (`incr`/`increment`) are not safe here. Instead,
     * store a fresh high-resolution timestamp through the adapter so reads and
     * writes always use the same format.
     */
    private static function atomicBump(string $key): int
    {
        $newVersion = (int) hrtime(true);
        if (!StarCacheAdapter::set($key, $newVersion, 0, self::CACHE_GROUP)) {
            error_log('[StarCache] Cache version update failed.');
            return 0;
        }
        return $newVersion;
    }
}
