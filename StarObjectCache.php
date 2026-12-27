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

use Redis;
use RedisException;

defined('ABSPATH') || exit;

/** Native WordPress object storage on the adapter's existing PhpRedis connection. */
final class StarObjectCache extends \WP_Object_Cache
{
    private static string $prefix;
    private static string $generation;
    private static bool $available = false;

    /** @var array<string, bool> */
    private array $runtime = [];
    /** @var array<string, array<string, array<int|string, mixed>>> */
    private array $local = [];
    private int $site;

    public function __construct()
    {
        parent::__construct();
        $this->site = (int) get_current_blog_id();
    }

    private static function marker(): string
    {
        return WP_CONTENT_DIR . '/cache/.starcache-offline';
    }

    /** Discard pre-outage data on recovery, including invalidations missed by Redis. */
    public static function markUnavailable(): void
    {
        self::$available = false;
        $path = self::marker();
        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0755, true);
        }
        self::markOffline();
    }

    public static function markOffline(): void
    {
        $marker = self::marker();
        $lockHandle = @fopen($marker . '.lock', 'c');

        if ($lockHandle !== false && flock($lockHandle, LOCK_EX)) {
            try {
                if (!@touch($marker)) {
                    error_log('[StarCache] Cannot mark outage. Flush caches manually on recovery.');
                }
            } finally {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
            return;
        }

        if ($lockHandle !== false) {
            fclose($lockHandle);
        }

        if (!@touch($marker)) {
            error_log('[StarCache] Cannot mark outage. Flush caches manually on recovery.');
        }
    }

    public static function prepare(): bool
    {
        global $table_prefix;
        $salt = defined('WP_CACHE_KEY_SALT') ? WP_CACHE_KEY_SALT : '';
        self::$prefix = 'scwp:' . hash('sha256', DB_NAME . ':' . $table_prefix . ':' . $salt);
        try {
            $marker = self::marker();
            if (!is_file($marker)) {
                self::$generation = self::version(self::$prefix);
            } else {
                $lock = @fopen($marker . '.lock', 'c');
                if ($lock !== false && flock($lock, LOCK_EX)) {
                    try {
                        clearstatcache(true, $marker);
                        $offline = is_file($marker);
                        self::$generation = self::version(self::$prefix, $offline);
                        if ($offline && !@unlink($marker) && is_file($marker)) {
                            error_log('[StarCache] Cannot clear object cache outage marker.');
                            return false;
                        }
                    } finally {
                        flock($lock, LOCK_UN);
                        fclose($lock);
                    }
                } else {
                    if ($lock !== false) {
                        fclose($lock);
                    }
                    error_log('[StarCache] Cannot lock outage marker. Keeping request-local storage.');
                    return false;
                }
            }
            self::$available = true;
            return true;
        } catch (RedisException $e) {
            self::failed();
            return false;
        }
    }

    public static function generation(): string
    {
        return self::$available ? self::$generation : '';
    }

    private static function redis(): Redis
    {
        $redis = StarCacheAdapter::getConnection();
        if (!$redis instanceof Redis) {
            throw new RedisException('Redis unavailable');
        }
        return $redis;
    }

    private static function failed(): void
    {
        error_log('[StarCache] Native Redis cache unavailable. Falling back to request-local storage.');
        self::markUnavailable();
    }

    /** Random tokens avoid resurrecting entries if Redis evicts only a version key. */
    private static function version(string $key, bool $rotate = false): string
    {
        $redis = self::redis();
        if (!$rotate) {
            $existing = $redis->get($key);
            if (is_string($existing)) {
                return $existing;
            }
        }
        $token = bin2hex(random_bytes(16));
        if ($redis->set($key, $token, $rotate ? [] : ['NX'])) {
            return $token;
        }
        if (!$rotate) {
            $existing = $redis->get($key);
            if (is_string($existing)) {
                return $existing;
            }
        }
        throw new RedisException('Cache generation unavailable');
    }

    /**
     * @param int $blog_id
     */
    public function switch_to_blog($blog_id): void
    {
        parent::switch_to_blog($blog_id);
        $this->site = (int) $blog_id;
    }

    /**
     * @param string|string[] $groups
     */
    public function add_non_persistent_groups($groups): void
    {
        foreach ((array) $groups as $group) {
            $this->runtime[$group] = true;
        }
    }

    private function persistent(string $group): bool
    {
        return self::$available && !isset($this->runtime[$group]);
    }

    private function scope(string $group): string
    {
        $base = self::$prefix . ':' . self::$generation;
        if (isset($this->global_groups[$group])) {
            // WP keys network options by network ID itself. Users and site lookups are installation-wide.
            global $current_site;
            if (is_object($current_site) && isset($current_site->id)) {
                $network = (int) $current_site->id;
            } elseif (defined('SITE_ID_CURRENT_SITE')) {
                $network = (int) SITE_ID_CURRENT_SITE;
            } else {
                $network = 1;
            }
            $shared = in_array($group, [
                'users', 'user_meta', 'useremail', 'userlogins', 'userslugs', 'user-queries',
                'sites', 'site-details', 'site-options', 'site-queries', 'networks', 'network-queries',
                'blog-details', 'blog-id-cache', 'blog-lookup', 'blog_meta',
            ], true);
            return $base . ($shared ? ':global' : ':network:' . $network);
        }
        return $base . ':site:' . $this->site;
    }

    private function groupKey(string $group): string
    {
        $scope = $this->scope($group);
        if (!isset($this->global_groups[$group])) {
            $scope .= ':' . self::version($scope);
        }
        return $scope . ':' . hash('sha256', $group);
    }

    private function key(string $group, string $key): string
    {
        $prefix = $this->groupKey($group);
        return $prefix . ':' . self::version($prefix) . ':' . hash('sha256', $key);
    }

    /**
     * @param int|string $key
     * @param string $group
     * @param bool $force
     * @param mixed $found
     */
    public function get($key, $group = 'default', $force = false, &$found = null): mixed
    {
        $group = $group ?: 'default';
        $found = false;
        if (!$this->is_valid_key($key)) {
            return false;
        }
        if ($this->persistent($group)) {
            $scope = $this->scope($group);
            if (!$force && array_key_exists($key, $this->local[$scope][$group] ?? [])) {
                ++$this->cache_hits;
                $found = true;
                $value = $this->local[$scope][$group][$key];
                return is_object($value) ? clone $value : $value;
            }
            unset($this->local[$scope][$group][$key]);
            try {
                $raw = self::redis()->get($this->key($group, (string) $key));
                if (is_string($raw)) {
                    $value = @unserialize($raw);
                    if ($value !== false || $raw === 'b:0;') {
                        ++$this->cache_hits;
                        $found = true;
                        $this->local[$scope][$group][$key] = is_object($value) ? clone $value : $value;
                        return $value;
                    }
                    error_log('[StarCache] Invalid native object cache entry.');
                }
                ++$this->cache_misses;
                return false;
            } catch (RedisException $e) {
                self::failed();
            }
        }
        return parent::get($key, $group, $force, $found);
    }

    /**
     * @param int|string $key
     * @param mixed $data
     * @param string $group
     * @param int $expire
     */
    public function set($key, $data, $group = 'default', $expire = 0): bool
    {
        return $this->write($key, $data, $group ?: 'default', (int) $expire, 'set');
    }

    /**
     * @param int|string $key
     * @param mixed $data
     * @param string $group
     * @param int $expire
     */
    public function add($key, $data, $group = 'default', $expire = 0): bool
    {
        return !wp_suspend_cache_addition() && $this->write($key, $data, $group ?: 'default', (int) $expire, 'add');
    }

    /**
     * @param int|string $key
     * @param mixed $data
     * @param string $group
     * @param int $expire
     */
    public function replace($key, $data, $group = 'default', $expire = 0): bool
    {
        return $this->write($key, $data, $group ?: 'default', (int) $expire, 'replace');
    }

    /** @param int|string $key */
    private function write(mixed $key, mixed $data, string $group, int $expire, string $op): bool
    {
        if (!$this->is_valid_key($key)) {
            return false;
        }
        if (!$this->persistent($group)) {
            $result = match ($op) {
                'add' => parent::add($key, $data, $group, $expire),
                'replace' => parent::replace($key, $data, $group, $expire),
                default => parent::set($key, $data, $group, $expire),
            };
            if (!self::$available) {
                self::markOffline();
            }
            return $result;
        }
        unset($this->local[$this->scope($group)][$group][$key]);
        // Bound unreachable entries after a version rotation. Explicit TTLs take precedence.
        $options = ['EX' => $expire > 0 ? $expire : 86400];
        if ($op !== 'set') {
            $options[] = $op === 'add' ? 'NX' : 'XX';
        }
        try {
            $id = $this->key($group, (string) $key);
            $ok = self::redis()->set($id, serialize($data), $options);
            if (!$ok && $op === 'set') {
                self::failed();
            }
            return (bool) $ok;
        } catch (RedisException $e) {
            self::failed();
        } catch (\Throwable $e) {
            error_log('[StarCache] Native object serialization failed.');
        }
        return false;
    }

    /**
     * @param int|string $key
     * @param string $group
     * @param bool $deprecated
     */
    public function delete($key, $group = 'default', $deprecated = false): bool
    {
        $group = $group ?: 'default';
        if (!$this->is_valid_key($key)) {
            return false;
        }
        if (!$this->persistent($group)) {
            $result = parent::delete($key, $group);
            if (!self::$available) {
                self::markOffline();
            }
            return $result;
        }
        unset($this->local[$this->scope($group)][$group][$key]);
        try {
            return (bool) self::redis()->del($this->key($group, (string) $key));
        } catch (RedisException $e) {
            self::failed();
            return false;
        }
    }

    /**
     * @param int|string $key
     * @param int $offset
     * @param string $group
     */
    public function incr($key, $offset = 1, $group = 'default'): int|false
    {
        return $this->change($key, (int) $offset, $group ?: 'default');
    }

    /**
     * @param int|string $key
     * @param int $offset
     * @param string $group
     */
    public function decr($key, $offset = 1, $group = 'default'): int|false
    {
        return $this->change($key, -(int) $offset, $group ?: 'default');
    }

    /** @param int|string $key */
    private function change(mixed $key, int $offset, string $group): int|false
    {
        if (!$this->is_valid_key($key)) {
            return false;
        }
        if (!$this->persistent($group)) {
            $result = $offset < 0
                ? parent::decr($key, -$offset, $group)
                : parent::incr($key, $offset, $group);
            if (!self::$available) {
                self::markOffline();
            }
            return $result;
        }
        unset($this->local[$this->scope($group)][$group][$key]);
        try {
            $redis = self::redis();
            $id = $this->key($group, (string) $key);
            for ($i = 0; $i < 16; ++$i) {
                $redis->watch($id);
                $raw = $redis->get($id);
                if (!is_string($raw)) {
                    $redis->unwatch();
                    return false;
                }
                $old = @unserialize($raw, ['allowed_classes' => false]);
                $new = max(0, (is_numeric($old) ? (int) $old : 0) + $offset);
                $redis->multi();
                $redis->set($id, serialize($new), ['KEEPTTL']);
                $result = $redis->exec();
                if (is_array($result) && !empty($result[0])) {
                    return $new;
                }
            }
        } catch (RedisException $e) {
            self::failed();
            return false;
        }
        error_log('[StarCache] Native counter update failed.');
        return false;
    }

    public function flush_runtime(): bool
    {
        $this->local = [];
        return parent::flush();
    }

    /**
     * @param string $group
     */
    public function flush_group($group): bool
    {
        $group = $group ?: 'default';
        parent::flush_group($group);
        if (!$this->persistent($group)) {
            if (!self::$available) {
                self::markOffline();
            }
            return self::$available;
        }
        unset($this->local[$this->scope($group)][$group]);
        try {
            self::version($this->groupKey($group), true);
            return true;
        } catch (RedisException $e) {
            self::failed();
            return false;
        }
    }

    public function flushSite(): bool
    {
        parent::flush();
        if (!self::$available) {
            self::markOffline();
            return false;
        }
        unset($this->local[self::$prefix . ':' . self::$generation . ':site:' . $this->site]);
        try {
            self::version(self::$prefix . ':' . self::$generation . ':site:' . $this->site, true);
            return true;
        } catch (RedisException $e) {
            self::failed();
            return false;
        }
    }

    public function flush(): bool
    {
        parent::flush();
        $this->local = [];
        if (!self::$available) {
            self::markOffline();
            return false;
        }
        try {
            self::$generation = self::version(self::$prefix, true);
            return true;
        } catch (RedisException $e) {
            self::failed();
            return false;
        }
    }
}
