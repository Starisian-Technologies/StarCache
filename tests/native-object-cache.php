<?php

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
wp_cache_add_non_persistent_groups([$local]);
$check(wp_cache_add('a', false, $group, 60), 'add');
$check(!wp_cache_add('a', 2, $group, 60), 'duplicate');
$check(wp_cache_get('a', $group, true, $found) === false && $found, 'stored false');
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
        switch_to_blog((int) $other[0]);
        try {
            $check(wp_cache_get('a', $group) === false, 'switch');
            wp_cache_set('a', 7, $group, 60);
            $check(wp_cache_flush_group($group), 'other group flush');
        } finally {
            restore_current_blog();
        }
        $check(wp_cache_get('a', $group) === 5, 'restore');
    }
}
$check(wp_cache_flush_group($group) && wp_cache_get('a', $group) === false, 'group flush');
WP_CLI::success('Native object cache passed.');
