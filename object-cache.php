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

/**
 * Optional WordPress drop-in. Copy to WP_CONTENT_DIR/object-cache.php.
 * Load before MU plugins, or fall through to core's request-local implementation.
 */

declare(strict_types=1);

use StarCache\StarCacheAdapter;
use StarCache\StarObjectCache;

defined('ABSPATH') || exit;

$starCacheDir = (defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins') . '/starcache';
if (
    !is_readable(dirname($starCacheDir) . '/starcache.php')
    || !is_readable($starCacheDir . '/StarCacheAdapter.php')
    || !is_readable($starCacheDir . '/StarObjectCache.php')
) {
    unset($starCacheDir);
    return;
}
require_once $starCacheDir . '/StarCacheAdapter.php';
require_once ABSPATH . WPINC . '/class-wp-object-cache.php';
require_once $starCacheDir . '/StarObjectCache.php';
unset($starCacheDir);

StarCacheAdapter::init();
$starCacheReady = StarCacheAdapter::getConnection() instanceof Redis && StarObjectCache::prepare();
if (!$starCacheReady && (extension_loaded('redis') || defined('WP_REDIS_HOST') || defined('WP_REDIS_PORT'))) {
    StarObjectCache::markUnavailable();
}

// Defining wp_cache_init tells core to skip cache.php, even in local fallback mode.
if ($starCacheReady || extension_loaded('redis') || defined('WP_REDIS_HOST') || defined('WP_REDIS_PORT')) {
    function wp_cache_init()
    {
        $GLOBALS['wp_object_cache'] = new StarObjectCache();
    }

    function wp_cache_get($key, $group = '', $force = false, &$found = null)
    {
        return $GLOBALS['wp_object_cache']->get($key, $group, $force, $found);
    }

    function wp_cache_add($key, $data, $group = '', $expire = 0)
    {
        return $GLOBALS['wp_object_cache']->add($key, $data, $group, $expire);
    }

    function wp_cache_replace($key, $data, $group = '', $expire = 0)
    {
        return $GLOBALS['wp_object_cache']->replace($key, $data, $group, $expire);
    }

    function wp_cache_set($key, $data, $group = '', $expire = 0)
    {
        return $GLOBALS['wp_object_cache']->set($key, $data, $group, $expire);
    }

    function wp_cache_delete($key, $group = '')
    {
        return $GLOBALS['wp_object_cache']->delete($key, $group);
    }

    function wp_cache_incr($key, $offset = 1, $group = '')
    {
        return $GLOBALS['wp_object_cache']->incr($key, $offset, $group);
    }

    function wp_cache_decr($key, $offset = 1, $group = '')
    {
        return $GLOBALS['wp_object_cache']->decr($key, $offset, $group);
    }

    function wp_cache_flush()
    {
        return $GLOBALS['wp_object_cache']->flush();
    }

    function wp_cache_flush_runtime()
    {
        return $GLOBALS['wp_object_cache']->flush_runtime();
    }

    function wp_cache_flush_group($group)
    {
        return $GLOBALS['wp_object_cache']->flush_group($group);
    }

    function wp_cache_switch_to_blog($blog_id)
    {
        $GLOBALS['wp_object_cache']->switch_to_blog($blog_id);
    }

    function wp_cache_add_global_groups($groups)
    {
        $GLOBALS['wp_object_cache']->add_global_groups($groups);
    }

    function wp_cache_add_non_persistent_groups($groups)
    {
        $GLOBALS['wp_object_cache']->add_non_persistent_groups($groups);
    }

    function wp_cache_reset()
    {
        $GLOBALS['wp_object_cache']->reset();
    }

    function wp_cache_close()
    {
        // The adapter still owns this connection during shutdown and page capture.
        return true;
    }

    function wp_cache_supports($feature)
    {
        // Core cache-compat.php supplies the four bulk functions via the primitives above.
        return in_array($feature, [
            'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group',
        ], true);
    }
}
unset($starCacheReady);
