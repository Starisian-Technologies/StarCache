<?php

/************************************************************************
 * STARISIAN TECHNOLOGIES - PROPRIETARY AND CONFIDENTIAL
 * Copyright © 2026 Starisian Technologies (Max Barrett)
 * Jurisdiction: Los Angeles, CA
 ************************************************************************/

declare(strict_types=1);

defined('WP_CLI') && WP_CLI || exit;

$check = static function (bool $ok, string $operation): void {
    if (!$ok) {
        throw new RuntimeException('Native cache failed ' . $operation);
    }
};

$check(wp_using_ext_object_cache() && $GLOBALS['wp_object_cache'] instanceof StarCache\StarObjectCache, 'load');
$group = 'sc-test-' . wp_generate_uuid4();
$local = $group . '-local';
$peer = new StarCache\StarObjectCache();
$check($peer->set('l1', 'first', $group, 60), 'peer set');
$check(wp_cache_get('l1', $group) === 'first', 'local fill');
$check($peer->set('l1', 'second', $group, 60), 'peer update');
$check(wp_cache_get('l1', $group) === 'first', 'local hit');
$check(wp_cache_get('l1', $group, true) === 'second', 'forced refresh');
$check($peer->delete('l1', $group), 'peer delete');
$check(wp_cache_get('l1', $group, true, $found) === false && !$found, 'forced miss');
$check(wp_cache_get('l1', $group, false, $found) === false && !$found, 'miss evicts local');
$check(wp_cache_set('l1', 1, $group, 60) && wp_cache_get('l1', $group) === 1, 'set invalidation');
$check($peer->set('l1', 4, $group, 60), 'failed add setup');
$check(!wp_cache_add('l1', 5, $group, 60) && wp_cache_get('l1', $group) === 4, 'failed add invalidation');
$check(wp_cache_set('l1', 1, $group, 60) && wp_cache_get('l1', $group) === 1, 'set refresh');
$check(wp_cache_incr('l1', 1, $group) === 2 && wp_cache_get('l1', $group) === 2, 'counter invalidation');
$check(wp_cache_decr('l1', 1, $group) === 1 && wp_cache_get('l1', $group) === 1, 'decrement invalidation');
$check(wp_cache_replace('l1', 3, $group, 60) && wp_cache_get('l1', $group) === 3, 'replace invalidation');
$check(wp_cache_delete('l1', $group) && wp_cache_get('l1', $group) === false, 'delete invalidation');
$object = (object) ['value' => 1];
$check(wp_cache_set('object', $object, $group, 60), 'object set');
$copy = wp_cache_get('object', $group);
$copy->value = 2;
$check(wp_cache_get('object', $group)->value === 1, 'object isolation');
$check($peer->set('l1', 'before flush', $group, 60), 'runtime flush setup');
$check(wp_cache_get('l1', $group) === 'before flush', 'runtime flush fill');
$check($peer->set('l1', 'after flush', $group, 60), 'runtime flush peer update');
$check(wp_cache_flush_runtime() && wp_cache_get('l1', $group) === 'after flush', 'persistent runtime flush');
wp_cache_add_non_persistent_groups([$local]);
$check(wp_cache_add('a', false, $group, 60), 'add');
$check(!wp_cache_add('a', 2, $group, 60), 'duplicate');
$check(wp_cache_get('a', $group, true, $found) === false && $found, 'stored false');
$check(wp_cache_get('a', $group, false, $found) === false && $found, 'local stored false');
$check(wp_cache_replace('a', 2, $group, 60), 'replace');
$check(wp_cache_incr('a', 3, $group) === 5 && wp_cache_decr('a', 7, $group) === 0, 'counter');
$check(wp_cache_delete('a', $group) && !wp_cache_replace('a', 1, $group), 'delete');
$values = ['a' => 5, 'b' => ['test']];
$check(!in_array(false, wp_cache_set_multiple($values, $group, 60), true), 'bulk set');
wp_cache_set('a', 1, $local);
$check(wp_cache_get('a', $local) === 1, 'runtime');
wp_cache_flush_runtime();
$check(wp_cache_get('a', $local) === false, 'runtime flush');
$check(wp_cache_get_multiple(array_keys($values), $group) === $values, 'bulk get');
if (is_multisite()) {
    $other = get_sites(['fields' => 'ids', 'number' => 1, 'site__not_in' => [get_current_blog_id()]]);
    if ($other) {
        $global = $group . '-global';
        wp_cache_add_global_groups([$global]);
        $check(wp_cache_set('shared', 1, $global, 60) && wp_cache_get('shared', $global) === 1, 'global fill');
        switch_to_blog((int) $other[0]);
        try {
            $check(wp_cache_get('a', $group) === false, 'switch');
            $check(wp_cache_get('shared', $global) === 1, 'global switch');
            $check(wp_cache_set('shared', 2, $global, 60), 'global switch update');
            wp_cache_set('a', 7, $group, 60);
            $check(wp_cache_flush_group($group), 'other group flush');
        } finally {
            restore_current_blog();
        }
        $check(wp_cache_get('a', $group) === 5, 'restore');
        $check(wp_cache_get('shared', $global) === 2, 'global restore');
        $check(wp_cache_flush_group($global), 'global group flush');
    }
}
$check(wp_cache_flush_group($group) && wp_cache_get('a', $group) === false, 'group flush');
WP_CLI::success('Native object cache passed.');
