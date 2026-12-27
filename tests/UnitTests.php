<?php

/************************************************************************
 * STARISIAN TECHNOLOGIES - PROPRIETARY AND CONFIDENTIAL
 * Copyright © 2026 Starisian Technologies (Max Barrett)
 * Jurisdiction: Los Angeles, CA
 ************************************************************************/

declare(strict_types=1);

namespace StarCache\Tests;

use PHPUnit\Framework\TestCase;
use StarCache\StarCacheKey;
use StarCache\StarCache;
use StarCache\StarAssetMinifier;
use StarCache\StarPageCache;
use StarCache\StarCacheContext;
use StarCache\StarResponseController;
use StarCache\StarVersionStore;
use StarCache\StarQueryCache;
use StarCache\StarCacheAdapter;
use StarCache\StarTransientCache;
use StarCache\StarObjectCache;

class FakeRedisConnection extends \Redis
{
    /** @var array<string,string> */
    private array $store = [];

    public function get($key): mixed
    {
        return $this->store[$key] ?? false;
    }

    public function setEx($key, $expiration, $value): bool
    {
        $this->store[$key] = $value;
        return true;
    }

    public function set($key, $value, $options = null): bool|string
    {
        $normalizedOptions = is_array($options) ? $options : [];

        if (
            $normalizedOptions !== []
            && (in_array('NX', $normalizedOptions, true) || in_array('nx', $normalizedOptions, true))
            && array_key_exists($key, $this->store)
        ) {
            return false;
        }
        $this->store[$key] = (string) $value;
        return true;
    }

    public function del($key, ...$other_keys): int
    {
        if (!array_key_exists($key, $this->store)) {
            return 0;
        }
        unset($this->store[$key]);
        return 1;
    }
}

class FakeMemcachedConnection extends \Memcached
{
    /** @var array<string,string> */
    private array $store = [];

    private int $resultCode = \Memcached::RES_NOTFOUND;

    public function get(string $key, ?callable $cache_cb = null, int $get_flags = 0): mixed
    {
        if (!array_key_exists($key, $this->store)) {
            $this->resultCode = \Memcached::RES_NOTFOUND;
            return false;
        }
        $this->resultCode = \Memcached::RES_SUCCESS;
        return $this->store[$key];
    }

    public function getResultCode(): int
    {
        return $this->resultCode;
    }

    public function set(string $key, mixed $value, int $expiration = 0): bool
    {
        $this->store[$key] = (string) $value;
        $this->resultCode  = \Memcached::RES_SUCCESS;
        return true;
    }

    public function add(string $key, mixed $value, int $expiration = 0): bool
    {
        if (array_key_exists($key, $this->store)) {
            return false;
        }
        $this->store[$key] = (string) $value;
        $this->resultCode  = \Memcached::RES_SUCCESS;
        return true;
    }

    public function delete(string $key, int $time = 0): bool
    {
        unset($this->store[$key]);
        return true;
    }
}

class UnrestorableValue
{
    public function __wakeup(): void
    {
        throw new \TypeError('incompatible class version');
    }
}

class FakePredisPongResponse
{
    public function getPayload(): string
    {
        return 'PONG';
    }
}

class FakePredisErrorResponse
{
    public function getPayload(): string
    {
        return 'NOAUTH Authentication required.';
    }
}

class FakePredisOkResponse
{
    public function getPayload(): string
    {
        return 'OK';
    }
}

class FakePredisStringOkResponse
{
    public function __toString(): string
    {
        return 'OK';
    }
}

/**
 * StarCache Test Suite
 *
 * These tests cover the core logic exercisable without a live WordPress or
 * cache-server environment:
 *
 * - StarCacheKey: static build(), segment methods, reference length guard
 * - StarCache: public API
 * - StarAssetMinifier: CSS and JS minification
 * - StarPageCache: bypass detection (delegates to StarResponseController)
 * - StarCacheContext: registration, resolution, constraints, locking, hash
 * - StarResponseController: eligibility checks
 * - StarVersionStore: version get/bump/reset with renamed groups
 * - StarQueryCache (legacy utility): key determinism, version invalidation
 */
class UnitTests extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        StarCacheContext::reset();
        StarResponseController::reset();
        $_SERVER['REQUEST_METHOD']  = 'GET';
        // Standard Chrome User-Agent (kept long intentionally — PSR-12 line-length: warning only)
        // phpcs:ignore Generic.Files.LineLength
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
        // Reset the blog-ID stub to 1 so tests that modify it don't pollute later tests.
        $GLOBALS['_starcache_test_actions'] = [];
        $GLOBALS['_starcache_test_filters'] = [];
        $GLOBALS['_starcache_test_blog_id'] = 1;
        $GLOBALS['_starcache_wp_cache_flush_calls'] = 0;
        $GLOBALS['_starcache_scheduled_events'] = [];
        $GLOBALS['_starcache_wpcache'] = [];
        $GLOBALS['_starcache_transients'] = [];
        $GLOBALS['_starcache_test_response_headers'] = [];
        $GLOBALS['_starcache_test_template_filter'] = null;
        $this->resetAdapterToWpFallback();
    }

    // =========================================================================
    // StarCacheKey — static build()
    // =========================================================================

    public function testHashKeyReturnsSha256(): void
    {
        $hash = StarCacheKey::star_hashKey('hello');
        $this->assertEquals(64, strlen($hash));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
    }

    public function testBuildIsDeterministic(): void
    {
        $a = StarCacheKey::build('my_reference');
        $b = StarCacheKey::build('my_reference');
        $this->assertSame($a, $b);
    }

    public function testBuildVariesByReference(): void
    {
        $this->assertNotSame(StarCacheKey::build('users'), StarCacheKey::build('posts'));
    }

    public function testBuildVariesByUser(): void
    {
        $this->assertNotSame(
            StarCacheKey::build('profile', 'user1'),
            StarCacheKey::build('profile', 'user2')
        );
    }

    public function testBuildWithoutUserEqualsNullUser(): void
    {
        $this->assertSame(StarCacheKey::build('data'), StarCacheKey::build('data', null));
    }

    public function testBuildVariesByVersionGroup(): void
    {
        $a = StarCacheKey::build('ref', null, StarVersionStore::GROUP_PAGES);
        $b = StarCacheKey::build('ref', null, StarVersionStore::GROUP_OBJECTS);
        $this->assertNotSame($a, $b);
    }

    public function testBuildThrowsOnEmptyReference(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StarCacheKey::build('');
    }

    public function testBuildThrowsOnTooLongReference(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StarCacheKey::build(str_repeat('x', StarCacheKey::MAX_REFERENCE_LENGTH + 1));
    }

    public function testBuildAtMaxReferenceLengthDoesNotThrow(): void
    {
        $key = StarCacheKey::build(str_repeat('x', StarCacheKey::MAX_REFERENCE_LENGTH));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);
    }

    // =========================================================================
    // StarCacheKey — backward-compatible instance API
    // =========================================================================

    public function testGetCacheKeyIsDeterministic(): void
    {
        $key = new StarCacheKey('testsalt', 'ns');
        $this->assertSame($key->star_getCacheKey('users', 'user1'), $key->star_getCacheKey('users', 'user1'));
    }

    public function testGetCacheKeyVariesByReference(): void
    {
        $key = new StarCacheKey('testsalt', 'ns');
        $this->assertNotSame($key->star_getCacheKey('users'), $key->star_getCacheKey('posts'));
    }

    public function testGetCacheKeyVariesByUserId(): void
    {
        $key = new StarCacheKey('testsalt', 'ns');
        $this->assertNotSame(
            $key->star_getCacheKey('profile', 'user1'),
            $key->star_getCacheKey('profile', 'user2')
        );
    }

    public function testGetCacheKeyWithoutUserIdIsStable(): void
    {
        $key = new StarCacheKey('testsalt', 'ns');
        $this->assertSame($key->star_getCacheKey('data'), $key->star_getCacheKey('data', null));
    }

    public function testGetNetworkKeyDiffersFromSiteKey(): void
    {
        $key = new StarCacheKey('testsalt', 'ns');
        $this->assertNotSame($key->star_getCacheKey('settings'), $key->star_getNetworkKey('settings'));
    }

    public function testGetCacheKeyThrowsOnEmptyReference(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new StarCacheKey())->star_getCacheKey('');
    }

    public function testNetworkKeyThrowsOnEmptyReference(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new StarCacheKey())->star_getNetworkKey('');
    }

    public function testDefaultSaltFallback(): void
    {
        $result = (new StarCacheKey())->star_getCacheKey('test');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $result);
    }

    // =========================================================================
    // StarCacheContext — registration + constraints
    // =========================================================================

    public function testContextResolvesAuth(): void
    {
        StarCacheContext::resolve();
        $auth = StarCacheContext::get(StarCacheContext::DIM_AUTH);
        $this->assertContains($auth, [
            StarCacheContext::AUTH_AUTHENTICATED,
            StarCacheContext::AUTH_ANONYMOUS,
        ]);
    }

    public function testContextResolvesDesktopDevice(): void
    {
        StarCacheContext::resolve();
        $this->assertSame(StarCacheContext::DEVICE_DESKTOP, StarCacheContext::get(StarCacheContext::DIM_DEVICE));
    }

    public function testContextDetectsMobileUA(): void
    {
        StarCacheContext::reset();
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17)';
        StarCacheContext::resolve();
        $this->assertSame(StarCacheContext::DEVICE_MOBILE, StarCacheContext::get(StarCacheContext::DIM_DEVICE));
    }

    public function testContextHashIsStable(): void
    {
        StarCacheContext::resolve();
        $this->assertSame(StarCacheContext::hash(), StarCacheContext::hash());
    }

    public function testContextHashExcludesAuth(): void
    {
        StarCacheContext::reset();
        StarCacheContext::set(StarCacheContext::DIM_AUTH, StarCacheContext::AUTH_ANONYMOUS);
        StarCacheContext::set(StarCacheContext::DIM_DEVICE, StarCacheContext::DEVICE_DESKTOP);
        $hashAnon = StarCacheContext::hash();

        StarCacheContext::reset();
        StarCacheContext::set(StarCacheContext::DIM_AUTH, StarCacheContext::AUTH_AUTHENTICATED);
        StarCacheContext::set(StarCacheContext::DIM_DEVICE, StarCacheContext::DEVICE_DESKTOP);
        $hashAuth = StarCacheContext::hash();

        $this->assertSame($hashAnon, $hashAuth, 'Auth dimension must not affect context hash.');
    }

    public function testContextSetIsRejectedAfterLock(): void
    {
        StarCacheContext::resolve();
        $before = StarCacheContext::get(StarCacheContext::DIM_DEVICE);
        StarCacheContext::lock();
        StarCacheContext::set(StarCacheContext::DIM_DEVICE, StarCacheContext::DEVICE_MOBILE);
        $this->assertSame($before, StarCacheContext::get(StarCacheContext::DIM_DEVICE));
    }

    public function testContextShouldBypassForAnonymous(): void
    {
        StarCacheContext::reset();
        StarCacheContext::set(StarCacheContext::DIM_AUTH, StarCacheContext::AUTH_ANONYMOUS);
        $this->assertFalse(StarCacheContext::shouldBypass());
    }

    public function testContextShouldBypassForAuthenticated(): void
    {
        StarCacheContext::reset();
        StarCacheContext::set(StarCacheContext::DIM_AUTH, StarCacheContext::AUTH_AUTHENTICATED);
        $this->assertTrue(StarCacheContext::shouldBypass());
    }

    public function testContextRegistrationBlocksUnregisteredDimension(): void
    {
        StarCacheContext::resolve();
        // 'my_custom' is not registered — set() should be silently rejected.
        StarCacheContext::set('my_custom', 'value');
        $this->assertSame('', StarCacheContext::get('my_custom'));
    }

    public function testContextRegistrationNormalizesNameToLowercase(): void
    {
        // Uppercase letters in the name should be folded to lowercase, making
        // 'Locale' and 'locale' the same registered dimension.
        StarCacheContext::register('Locale', ['en', 'fr']);
        StarCacheContext::resolve();
        StarCacheContext::set('locale', 'fr');
        $this->assertSame('fr', StarCacheContext::get('locale'));
    }

    public function testSetAndGetNormalizeDimensionNameToLowercase(): void
    {
        // set() and get() must normalize $dimension to lowercase so that
        // 'Locale', 'LOCALE', and 'locale' all refer to the same dimension.
        StarCacheContext::register('locale', ['en', 'fr']);
        StarCacheContext::resolve();

        StarCacheContext::set('LOCALE', 'fr');
        $this->assertSame('fr', StarCacheContext::get('LOCALE'), 'get() with uppercase name must match lowercase key');
        $this->assertSame('fr', StarCacheContext::get('locale'), 'get() with lowercase name must return same value');
    }

    public function testContextRegistrationRejectsInvalidCharactersInName(): void
    {
        // Names with characters outside [a-z0-9_:-] must be silently rejected.
        StarCacheContext::register('my dimension!', []);
        StarCacheContext::resolve();
        // The invalid name was not registered, so set() is a no-op.
        StarCacheContext::set('my dimension!', 'val');
        $this->assertSame('', StarCacheContext::get('my dimension!'));
    }

    public function testContextRegistrationRejectsEmptyName(): void
    {
        // Empty string is not a valid dimension name.
        StarCacheContext::register('', []);
        StarCacheContext::resolve();
        // Nothing was registered; calling get('') returns the default.
        $this->assertSame('', StarCacheContext::get(''));
    }

    public function testContextRegistrationRejectsNameExceedingMaxLength(): void
    {
        $longName = str_repeat('a', 65); // > 64 chars
        StarCacheContext::register($longName, []);
        StarCacheContext::resolve();
        StarCacheContext::set($longName, 'val');
        $this->assertSame('', StarCacheContext::get($longName));
    }

    public function testContextRegistrationAllowsRegisteredDimension(): void
    {
        // Register before resolve
        StarCacheContext::register('locale', ['en', 'fr', 'es']);
        StarCacheContext::resolve();
        StarCacheContext::set('locale', 'fr');
        $this->assertSame('fr', StarCacheContext::get('locale'));
    }

    public function testContextRegistrationEnforcesAllowedValues(): void
    {
        StarCacheContext::register('plan', ['free', 'pro', 'enterprise']);
        StarCacheContext::resolve();
        // 'unknown' is not in the allowed list — should default to 'free' (first allowed)
        StarCacheContext::set('plan', 'unknown');
        $this->assertSame('free', StarCacheContext::get('plan'));
    }

    public function testContextSanitizesValueCharacters(): void
    {
        StarCacheContext::register('campaign', []);
        StarCacheContext::resolve();
        // Characters outside [a-z0-9_:-] should be stripped
        StarCacheContext::set('campaign', 'Hello World! @#$');
        $this->assertSame('helloworld', StarCacheContext::get('campaign'));
    }

    public function testContextTruncatesLongValues(): void
    {
        StarCacheContext::register('longdim', []);
        StarCacheContext::resolve();
        $longValue = str_repeat('a', StarCacheContext::MAX_DIMENSION_VALUE_LENGTH + 10);
        StarCacheContext::set('longdim', $longValue);
        $this->assertSame(StarCacheContext::MAX_DIMENSION_VALUE_LENGTH, strlen(StarCacheContext::get('longdim')));
    }

    // =========================================================================
    // StarResponseController
    // =========================================================================

    public function testResponseControllerIsEligibleForGetRequest(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        StarCacheContext::reset();
        StarCacheContext::set(StarCacheContext::DIM_AUTH, StarCacheContext::AUTH_ANONYMOUS);
        $this->assertTrue(StarResponseController::isEligible());
    }

    public function testResponseControllerNotEligibleForPost(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->assertFalse(StarResponseController::isEligible());
    }

    public function testLateCookieProtectsShortAndUnroutedOutput(): void
    {
        $property = new \ReflectionProperty(StarPageCache::class, 'currentPageKey');
        try {
            foreach ([null, 'sample'] as $key) {
                $property->setValue(null, $key);
                $GLOBALS['_starcache_test_response_headers'] = ['Set-Cookie: session=private'];
                self::assertSame('ok', StarPageCache::capturePageOutput('ok', PHP_OUTPUT_HANDLER_FINAL));
                self::assertContains('X-Cache: BYPASS', $GLOBALS['_starcache_test_response_headers']);
            }
        } finally {
            $property->setValue(null, null);
            $GLOBALS['_starcache_test_response_headers'] = [];
        }
    }

    public function testPageCacheDoesNotStoreNonFinalOutputFlush(): void
    {
        $property = new \ReflectionProperty(StarPageCache::class, 'currentPageKey');
        try {
            $property->setValue(null, 'sample');
            $html = 'partial page prefix';

            self::assertSame(
                $html,
                StarPageCache::capturePageOutput(
                    $html,
                    PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_WRITE
                )
            );
            self::assertNull($property->getValue());
            self::assertSame([], array_filter(
                array_keys($GLOBALS['_starcache_wpcache']),
                static fn ($key): bool => str_starts_with($key, 'starcache_page:')
            ));
            self::assertContains(
                'Cache-Control: no-store, no-cache, must-revalidate',
                $GLOBALS['_starcache_test_response_headers']
            );
            self::assertContains('X-Cache: BYPASS', $GLOBALS['_starcache_test_response_headers']);
        } finally {
            $property->setValue(null, null);
            $GLOBALS['_starcache_test_response_headers'] = [];
        }
    }

    public function testPageCacheRejectsHitWhenNestedHandlerAddsPrivateHeader(): void
    {
        $level = ob_get_level();
        $status = http_response_code(200);
        $pageKey = new \ReflectionProperty(StarPageCache::class, 'currentPageKey');
        $bufferLevel = new \ReflectionProperty(StarPageCache::class, 'bufferLevel');
        try {
            ob_start();
            StarPageCache::startPageCache();
            echo 'live prefix;';
            StarResponseController::apply();
            self::assertTrue(StarResponseController::canSharePage());

            ob_start(static function (string $html, int $phase): string {
                if (($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0) {
                    $GLOBALS['_starcache_test_response_headers'][] = 'Set-Cookie: nested=private';
                }
                return $html;
            });
            echo 'nested output;';
            $depth = ob_get_level();
            $serve = new \ReflectionMethod(StarPageCache::class, 'serveCachedPage');

            self::assertFalse($serve->invoke(null, ['html' => 'cached page']));
            self::assertSame($depth, ob_get_level(), 'Buffer owners must find the depth they left.');
            echo 'template output';
            ob_end_flush();
            ob_end_flush();
            self::assertSame('live prefix;nested output;template output', ob_get_contents());
            self::assertContains(
                'Set-Cookie: nested=private',
                $GLOBALS['_starcache_test_response_headers']
            );
            self::assertContains(
                'Cache-Control: no-store, no-cache, must-revalidate',
                $GLOBALS['_starcache_test_response_headers']
            );
            self::assertContains('X-Cache: BYPASS', $GLOBALS['_starcache_test_response_headers']);
            self::assertNull($pageKey->getValue());
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            $pageKey->setValue(null, null);
            $bufferLevel->setValue(null, null);
            if (is_int($status)) {
                http_response_code($status);
            }
        }
    }

    public function testPageCacheDiscardsOwnedBuffersBeforeServingHit(): void
    {
        $level = ob_get_level();
        $status = http_response_code(200);
        ob_start();
        try {
            echo 'parent:';
            StarPageCache::startPageCache();
            echo 'prefix:';
            StarResponseController::apply();
            self::assertTrue(StarResponseController::canSharePage());
            $filter = $GLOBALS['_starcache_test_template_filter'];
            self::assertIsCallable($filter);
            self::assertSame('template.php', $filter('template.php'));
            echo 'template content';
            ob_end_flush();

            self::assertSame('parent:prefix:template content', ob_get_contents());
            $pageEntries = array_filter(
                $GLOBALS['_starcache_wpcache'],
                static fn ($key): bool => str_starts_with($key, 'starcache_page:'),
                ARRAY_FILTER_USE_KEY
            );
            self::assertCount(1, $pageEntries);
            $cached = reset($pageEntries);
            self::assertSame('prefix:template content', $cached['html']);

            ob_clean();
            echo 'parent:';
            StarResponseController::reset();
            $GLOBALS['_starcache_test_response_headers'] = [];
            StarPageCache::startPageCache();
            echo 'prefix:';
            ob_start();
            echo 'nested:';
            StarResponseController::apply();
            $serve = new \ReflectionMethod(StarPageCache::class, 'serveCachedPage');
            $cached['headers'] = [
                'X-Robots-Tag: noindex', 'Set-Cookie: private=1', 'Cache-Control: private',
                "Content-Language: en\r\nSet-Cookie: bad", 'Link: </?secret=1>; rel=canonical',
            ];
            self::assertTrue($serve->invoke(null, $cached));
            $sent = $GLOBALS['_starcache_test_response_headers'];
            self::assertContains('X-Robots-Tag: noindex', $sent);
            self::assertNotContains('Set-Cookie: private=1', $sent);
            self::assertNotContains('Cache-Control: private', $sent);
            self::assertNotContains($cached['headers'][3], $sent);
            self::assertNotContains($cached['headers'][4], $sent);

            self::assertSame($level + 1, ob_get_level());
            self::assertSame('parent:prefix:template content', ob_get_contents());
            self::assertSame($pageEntries, array_intersect_key($GLOBALS['_starcache_wpcache'], $pageEntries));
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            (new \ReflectionProperty(StarPageCache::class, 'currentPageKey'))->setValue(null, null);
            (new \ReflectionProperty(StarPageCache::class, 'bufferLevel'))->setValue(null, null);
            (new \ReflectionProperty(StarPageCache::class, 'servingHit'))->setValue(null, false);
            if (is_int($status)) {
                http_response_code($status);
            }
        }
    }

    public function testPageCacheDoesNotStoreCleanedBuffer(): void
    {
        $level = ob_get_level();
        $status = http_response_code(200);
        try {
            StarPageCache::startPageCache();
            StarResponseController::apply();
            self::assertTrue(StarResponseController::canSharePage());
            $filter = $GLOBALS['_starcache_test_template_filter'];
            self::assertIsCallable($filter);
            self::assertSame('template.php', $filter('template.php'));
            echo 'discarded page output';
            ob_end_clean();
            // A cookie set after this point could no longer be detected.
            self::assertContains(
                'Cache-Control: no-store, no-cache, must-revalidate',
                $GLOBALS['_starcache_test_response_headers']
            );
            self::assertSame([], array_filter(
                array_keys($GLOBALS['_starcache_wpcache']),
                static fn ($key): bool => str_starts_with($key, 'starcache_page:')
            ));
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            (new \ReflectionProperty(StarPageCache::class, 'currentPageKey'))->setValue(null, null);
            (new \ReflectionProperty(StarPageCache::class, 'bufferLevel'))->setValue(null, null);
            if (is_int($status)) {
                http_response_code($status);
            }
        }
    }

    public function testDiscardedBufferKeepsUpstreamPolicyUnlessPrivate(): void
    {
        $clean = PHP_OUTPUT_HANDLER_CLEAN | PHP_OUTPUT_HANDLER_FINAL;
        $upstream = 'Cache-Control: public, max-age=600';

        $GLOBALS['_starcache_test_response_headers'] = [$upstream];
        StarResponseController::apply();
        StarPageCache::capturePageOutput('', $clean);
        self::assertContains($upstream, $GLOBALS['_starcache_test_response_headers']);

        $GLOBALS['_starcache_test_response_headers'][] = 'Set-Cookie: session=private';
        StarPageCache::capturePageOutput('', $clean);
        self::assertNotContains($upstream, $GLOBALS['_starcache_test_response_headers']);
    }

    public function testLongRequestUrlsBuildDistinctPageKeys(): void
    {
        $url = 'https://example.com/?fbclid=' . str_repeat('x', 4000);
        self::assertSame(64, strlen($this->buildPageKeyForTest($url)));
        self::assertNotSame($this->buildPageKeyForTest($url), $this->buildPageKeyForTest($url . 'y'));
    }

    public function testMinificationIsOffByDefaultAndCanBeEnabled(): void
    {
        $enabled = new \ReflectionMethod(StarAssetMinifier::class, 'isEnabled');
        self::assertFalse($enabled->invoke(null));
        $GLOBALS['_starcache_test_filters']['starcache_minify_enabled'] = true;
        self::assertTrue($enabled->invoke(null));
    }

    public function testPageBypassPreservesUpstreamPoliciesAtBothGates(): void
    {
        foreach (['Cache-Control: public, max-age=600', 'Expires: Wed, 21 Oct 2037 07:28:00 GMT'] as $policy) {
            foreach ([true, false] as $early) {
                StarResponseController::reset();
                $GLOBALS['_starcache_test_response_headers'] = $early ? [$policy] : [];
                $GLOBALS['_starcache_test_template_filter'] = null;
                $level = ob_get_level();
                try {
                    StarPageCache::startPageCache();
                    if (!$early) {
                        $GLOBALS['_starcache_test_response_headers'][] = $policy;
                    }
                    StarResponseController::apply();
                    if (!$early) {
                        $filter = $GLOBALS['_starcache_test_template_filter'];
                        self::assertIsCallable($filter);
                        self::assertSame('template.php', $filter('template.php'));
                    }
                    self::assertSame([$policy, 'X-Cache: BYPASS'], $GLOBALS['_starcache_test_response_headers']);
                    self::assertSame([], $GLOBALS['_starcache_wpcache']);
                } finally {
                    while (ob_get_level() > $level) {
                        ob_end_clean();
                    }
                }
            }
        }
    }

    public function testPageBypassMonitorsLateCookiesAfterUpstreamPolicy(): void
    {
        $level = ob_get_level();
        $GLOBALS['_starcache_test_response_headers'] = ['Cache-Control: public, max-age=600'];
        $GLOBALS['_starcache_test_template_filter'] = null;
        ob_start();
        try {
            StarPageCache::startPageCache();
            $filter = $GLOBALS['_starcache_test_template_filter'];
            self::assertIsCallable($filter);

            StarResponseController::apply();
            self::assertSame(
                ['Cache-Control: public, max-age=600', 'X-Cache: BYPASS'],
                $GLOBALS['_starcache_test_response_headers']
            );
            self::assertSame('template.php', $filter('template.php'));

            $GLOBALS['_starcache_test_response_headers'][] = 'Set-Cookie: session=private';
            echo 'rendered page output';
            ob_end_flush();

            self::assertContains(
                'Cache-Control: no-store, no-cache, must-revalidate',
                $GLOBALS['_starcache_test_response_headers']
            );
            self::assertContains('X-Cache: BYPASS', $GLOBALS['_starcache_test_response_headers']);
            self::assertSame([], array_filter(
                array_keys($GLOBALS['_starcache_wpcache']),
                static fn ($key): bool => str_starts_with($key, 'starcache_page:')
            ));
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    public function testPageBypassRejectsPrivateAndIneligibleRequests(): void
    {
        foreach (['Set-Cookie: session=1', 'Cache-Control: private, max-age=600', 'request-cookie', 'post'] as $case) {
            foreach ([true, false] as $early) {
                StarResponseController::reset();
                $GLOBALS['_starcache_test_response_headers'] = $early ? ['Cache-Control: public, max-age=600'] : [];
                $GLOBALS['_starcache_test_template_filter'] = null;
                $level = ob_get_level();
                $reject = static function () use ($case): void {
                    if ($case === 'request-cookie') {
                        $_SERVER['HTTP_COOKIE'] = 'session=1';
                    } elseif ($case === 'post') {
                        $_SERVER['REQUEST_METHOD'] = 'POST';
                    } else {
                        $GLOBALS['_starcache_test_response_headers'][] = $case;
                    }
                };
                try {
                    if ($early) {
                        $reject();
                    }
                    StarPageCache::startPageCache();
                    if (!$early) {
                        $GLOBALS['_starcache_test_response_headers'][] = 'Cache-Control: public, max-age=600';
                        $reject();
                    }
                    StarResponseController::apply();
                    if (!$early && is_callable($GLOBALS['_starcache_test_template_filter'])) {
                        ($GLOBALS['_starcache_test_template_filter'])('template.php');
                    }
                    self::assertContains(
                        'Cache-Control: no-store, no-cache, must-revalidate',
                        $GLOBALS['_starcache_test_response_headers']
                    );
                    self::assertContains('X-Cache: BYPASS', $GLOBALS['_starcache_test_response_headers']);
                    self::assertNotContains(
                        'Cache-Control: public, max-age=600',
                        $GLOBALS['_starcache_test_response_headers']
                    );
                } finally {
                    unset($_SERVER['HTTP_COOKIE']);
                    $_SERVER['REQUEST_METHOD'] = 'GET';
                    while (ob_get_level() > $level) {
                        ob_end_clean();
                    }
                }
            }
        }
    }

    public function testPageBypassRejectsPrivateHeadersAfterApply(): void
    {
        $level = ob_get_level();
        try {
            StarPageCache::startPageCache();
            $GLOBALS['_starcache_test_response_headers'][] = 'Cache-Control: public, max-age=600';
            StarResponseController::apply();
            $GLOBALS['_starcache_test_response_headers'][] = 'Set-Cookie: session=1';
            $filter = $GLOBALS['_starcache_test_template_filter'];
            self::assertIsCallable($filter);
            self::assertSame('template.php', $filter('template.php'));
            self::assertContains(
                'Cache-Control: no-store, no-cache, must-revalidate',
                $GLOBALS['_starcache_test_response_headers']
            );
            self::assertContains('X-Cache: BYPASS', $GLOBALS['_starcache_test_response_headers']);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    public function testPrivateRequestsCannotUseSharedHtml(): void
    {
        foreach (['HTTP_COOKIE', 'HTTP_AUTHORIZATION', 'HTTP_X_WP_NONCE'] as $header) {
            $_SERVER[$header] = 'private';
            try {
                self::assertFalse(StarResponseController::isEligible());
            } finally {
                unset($_SERVER[$header]);
            }
        }
    }

    public function testLegacyFragmentsAreNotServedAfterNamespaceRotation(): void
    {
        foreach ([1, 2] as $blogId) {
            $GLOBALS['_starcache_test_blog_id'] = $blogId;
            $legacyKey = StarCacheKey::build('fragment|title', null, StarVersionStore::GROUP_OBJECTS);
            $currentKey = StarCacheKey::build('fragment-v2|title', null, StarVersionStore::GROUP_OBJECTS);
            self::assertTrue(StarCacheAdapter::set($legacyKey, 'personal', 300, 'starcache_frag'));

            $level = ob_get_level();
            ob_start();
            try {
                $hit = StarPageCache::getFragment('title');
                if (!$hit) {
                    echo 'public';
                    StarPageCache::saveFragment('title');
                }
                $output = ob_get_contents();
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }
            self::assertFalse($hit);
            self::assertSame('public', $output);
            self::assertSame('public', StarCacheAdapter::get($currentKey, 'starcache_frag'));

            ob_start();
            try {
                $hit = StarPageCache::getFragment('title');
                $output = ob_get_contents();
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }
            self::assertTrue($hit);
            self::assertSame('public', $output);
            StarPageCache::deleteFragment('title');
            self::assertFalse(StarCacheAdapter::get($currentKey, 'starcache_frag'));
            self::assertSame('personal', StarCacheAdapter::get($legacyKey, 'starcache_frag'));
        }
        self::assertSame(0, $GLOBALS['_starcache_wp_cache_flush_calls']);
    }

    public function testPrivateFragmentCannotReplaceAnonymousFragment(): void
    {
        $level = ob_get_level();
        try {
            ob_start();
            self::assertFalse(StarPageCache::getFragment('title'));
            echo 'public';
            StarPageCache::saveFragment('title');
            self::assertSame('public', ob_get_clean());

            $_COOKIE['session'] = 'private';
            try {
                ob_start();
                self::assertFalse(StarPageCache::getFragment('title'));
                echo 'personal';
                StarPageCache::saveFragment('title');
                self::assertSame('personal', ob_get_clean());
            } finally {
                unset($_COOKIE['session']);
            }

            ob_start();
            self::assertTrue(StarPageCache::getFragment('title'));
            self::assertSame('public', ob_get_clean());
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    public function testResponsePrivacyHeadersPreventFragmentReadsAndWrites(): void
    {
        ob_start();
        self::assertFalse(StarPageCache::getFragment('title'));
        echo 'public';
        StarPageCache::saveFragment('title');
        self::assertSame('public', ob_get_clean());

        foreach (
            ['Set-Cookie: session=1', 'cache-control: PRIVATE', 'Cache-Control: no-store',
            'CACHE-CONTROL: public, NO-CACHE'] as $header
        ) {
            $GLOBALS['_starcache_test_response_headers'] = [$header];
            self::assertTrue(StarResponseController::hasPrivateResponseHeaders());
            self::assertFalse(StarResponseController::canUseSharedCache());
            ob_start();
            self::assertFalse(StarPageCache::getFragment('title'));
            echo 'personal';
            StarPageCache::saveFragment('title');
            self::assertSame('personal', ob_get_clean());
        }

        $GLOBALS['_starcache_test_response_headers'] = ['Cache-Control: public, max-age=300'];
        self::assertFalse(StarResponseController::hasPrivateResponseHeaders());
        ob_start();
        self::assertTrue(StarPageCache::getFragment('title'));
        self::assertSame('public', ob_get_clean());
    }

    public function testFragmentWriteRechecksResponsePrivacyAfterRendering(): void
    {
        foreach (['Set-Cookie: session=1', 'Cache-Control: private, no-store', 'Cache-Control: no-cache'] as $header) {
            $GLOBALS['_starcache_test_response_headers'] = [];
            ob_start();
            self::assertFalse(StarPageCache::getFragment('late-header'));
            echo 'personal';
            $GLOBALS['_starcache_test_response_headers'] = [$header];
            StarPageCache::saveFragment('late-header');
            self::assertSame('personal', ob_get_clean());
        }

        $GLOBALS['_starcache_test_response_headers'] = [];
        ob_start();
        self::assertFalse(StarPageCache::getFragment('late-header'));
        echo 'public';
        StarPageCache::saveFragment('late-header');
        self::assertSame('public', ob_get_clean());
    }

    public function testResponseControllerEligibleForHead(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'HEAD';
        StarCacheContext::reset();
        StarCacheContext::set(StarCacheContext::DIM_AUTH, StarCacheContext::AUTH_ANONYMOUS);
        $this->assertTrue(StarResponseController::isEligible());
    }

    public function testResponseControllerNotEligibleWhenAuthenticated(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        StarCacheContext::reset();
        StarCacheContext::set(StarCacheContext::DIM_AUTH, StarCacheContext::AUTH_AUTHENTICATED);
        $this->assertFalse(StarResponseController::isEligible());
    }

    public function testResponseControllerSanitizeDirectiveSecondsFallsBackForNegativeValue(): void
    {
        $method = new \ReflectionMethod(StarResponseController::class, 'sanitizeDirectiveSeconds');
        $method->setAccessible(true);

        $maxAge = $method->invoke(null, -15, StarResponseController::DEFAULT_MAX_AGE);
        $swr    = $method->invoke(null, -3, StarResponseController::DEFAULT_STALE_WHILE_REVALIDATE);

        $this->assertSame(StarResponseController::DEFAULT_MAX_AGE, $maxAge);
        $this->assertSame(StarResponseController::DEFAULT_STALE_WHILE_REVALIDATE, $swr);
    }

    public function testResponseControllerSanitizeDirectiveSecondsFallsBackForInvalidType(): void
    {
        $method = new \ReflectionMethod(StarResponseController::class, 'sanitizeDirectiveSeconds');
        $method->setAccessible(true);

        $this->assertSame(120, $method->invoke(null, null, 120));
        $this->assertSame(90, $method->invoke(null, 'not-a-number', 90));
        $this->assertSame(0, $method->invoke(null, false, -10));
    }

    // =========================================================================
    // StarVersionStore — renamed groups
    // =========================================================================

    public function testVersionStoreGroupPagesDefaultsToOne(): void
    {
        $this->assertSame(1, StarVersionStore::get(StarVersionStore::GROUP_PAGES));
    }

    public function testVersionStoreGroupObjectsDefaultsToOne(): void
    {
        $this->assertSame(1, StarVersionStore::get(StarVersionStore::GROUP_OBJECTS));
    }

    public function testVersionStoreGroupQueriesDefaultsToOne(): void
    {
        $this->assertSame(1, StarVersionStore::get(StarVersionStore::GROUP_QUERIES));
    }

    public function testVersionBumpAdvancesVersion(): void
    {
        $group  = 'test_group_' . uniqid();
        $before = StarVersionStore::get($group);
        $newVer = StarVersionStore::bump($group);
        $this->assertGreaterThan($before, $newVer);
        $this->assertSame($newVer, StarVersionStore::get($group));
    }

    public function testVersionResetRestoresOne(): void
    {
        $group = 'test_group_' . uniqid();
        StarVersionStore::bump($group);
        StarVersionStore::bump($group);
        StarVersionStore::reset($group);
        $this->assertSame(1, StarVersionStore::get($group));
    }

    public function testVersionBumpAllBumpsAllGroups(): void
    {
        $before = [
            StarVersionStore::get(StarVersionStore::GROUP_PAGES),
            StarVersionStore::get(StarVersionStore::GROUP_QUERIES),
            StarVersionStore::get(StarVersionStore::GROUP_OBJECTS),
        ];

        StarVersionStore::bumpAll();

        $this->assertGreaterThan($before[0], StarVersionStore::get(StarVersionStore::GROUP_PAGES));
        $this->assertGreaterThan($before[1], StarVersionStore::get(StarVersionStore::GROUP_QUERIES));
        $this->assertGreaterThan($before[2], StarVersionStore::get(StarVersionStore::GROUP_OBJECTS));
    }

    // =========================================================================
    // StarAssetMinifier — CSS
    // =========================================================================

    public function testMinifyCssRemovesBlockComments(): void
    {
        $input    = "/* header styles */\nbody { color: red; }";
        $minified = StarAssetMinifier::minifyCss($input);
        $this->assertStringNotContainsString('header styles', $minified);
        $this->assertStringContainsString('color:red', $minified);
    }

    public function testMinifyCssCollapsesWhitespace(): void
    {
        $input    = "body  {   color :  red  ;  }";
        $minified = StarAssetMinifier::minifyCss($input);
        $this->assertStringNotContainsString('  ', $minified);
    }

    public function testMinifyCssRemovesFinalSemicolon(): void
    {
        $input    = "body { color: red; }";
        $minified = StarAssetMinifier::minifyCss($input);
        $this->assertStringNotContainsString(';}', $minified);
    }

    public function testMinifyCssPreservesImportantDeclarations(): void
    {
        $input    = "body { color: red !important; }";
        $minified = StarAssetMinifier::minifyCss($input);
        $this->assertStringContainsString('!important', $minified);
    }

    public function testMinifyCssRemovesLineComments(): void
    {
        $input    = "// this is a comment\nbody { color: blue; }";
        $minified = StarAssetMinifier::minifyCss($input);
        $this->assertStringNotContainsString('this is a comment', $minified);
    }

    // =========================================================================
    // StarAssetMinifier — JS
    // =========================================================================

    /**
     * minifyJs() performs safe-only normalisation (trim only).
     * It deliberately does NOT strip comments or collapse whitespace because
     * regex-based stripping breaks valid JS that contains `//` or `/*` inside
     * strings, template literals, or regex literals.
     */
    public function testMinifyJsPreservesContent(): void
    {
        // Content inside a line comment must survive — stripping it would be unsafe
        $input    = "var x = 1; // this is a comment\nvar y = 2;";
        $minified = StarAssetMinifier::minifyJs($input);
        $this->assertStringContainsString('this is a comment', $minified);
    }

    public function testMinifyJsPreservesBlockComments(): void
    {
        // Block comment content is preserved intact
        $input    = "/* block comment */\nvar a = 1;";
        $minified = StarAssetMinifier::minifyJs($input);
        $this->assertStringContainsString('block comment', $minified);
    }

    public function testMinifyJsPreservesLicenseComments(): void
    {
        $input    = "/*! License header */\nvar a = 1;";
        $minified = StarAssetMinifier::minifyJs($input);
        $this->assertStringContainsString('License header', $minified);
    }

    public function testMinifyJsTrimsSurroundingWhitespace(): void
    {
        // Only leading/trailing whitespace is removed
        $input    = "  \n  var x = 1;  \n  ";
        $minified = StarAssetMinifier::minifyJs($input);
        $this->assertSame('var x = 1;', $minified);
    }

    public function testBuildAssetFromCronWritesMinifiedCssFile(): void
    {
        $dir      = sys_get_temp_dir() . '/starcache_test_' . uniqid('', true);
        $this->assertTrue(mkdir($dir, 0755, true));

        $srcPath  = $dir . '/style.css';
        $destPath = $dir . '/style.min.css';

        $this->assertNotFalse(file_put_contents($srcPath, "/* comment */ body { color : red ; } "));

        StarAssetMinifier::buildAssetFromCron($srcPath, $destPath, 'css');

        $this->assertFileExists($destPath);
        $content = (string) file_get_contents($destPath);
        $this->assertStringNotContainsString('/* comment */', $content);
        $this->assertStringContainsString('color:red', $content);

        // Clean up
        unlink($srcPath);
        unlink($destPath);
        rmdir($dir);
    }

    public function testBuildAssetFromCronWritesNormalizedJsFile(): void
    {
        $dir      = sys_get_temp_dir() . '/starcache_test_' . uniqid('', true);
        $this->assertTrue(mkdir($dir, 0755, true));

        $srcPath  = $dir . '/app.js';
        $destPath = $dir . '/app.min.js';

        $this->assertNotFalse(file_put_contents($srcPath, "  var x = 1;  \n"));

        StarAssetMinifier::buildAssetFromCron($srcPath, $destPath, 'js');

        $this->assertFileExists($destPath);
        $content = (string) file_get_contents($destPath);
        $this->assertSame('var x = 1;', $content);

        // Clean up
        unlink($srcPath);
        unlink($destPath);
        rmdir($dir);
    }

    public function testBuildAssetFromCronSkipsWhenDestAlreadyExists(): void
    {
        $dir      = sys_get_temp_dir() . '/starcache_test_' . uniqid('', true);
        $this->assertTrue(mkdir($dir, 0755, true));

        $srcPath  = $dir . '/style.css';
        $destPath = $dir . '/style.min.css';

        $this->assertNotFalse(file_put_contents($srcPath, 'body { color: blue }'));
        $this->assertNotFalse(file_put_contents($destPath, 'original_content'));

        StarAssetMinifier::buildAssetFromCron($srcPath, $destPath, 'css');

        // The existing file should not be overwritten
        $this->assertSame('original_content', (string) file_get_contents($destPath));

        // Clean up
        unlink($srcPath);
        unlink($destPath);
        rmdir($dir);
    }

    public function testBuildAssetFromCronSkipsUnreadableSource(): void
    {
        StarAssetMinifier::buildAssetFromCron('/nonexistent/path/style.css', '/tmp/out.min.css', 'css');
        $this->assertFileDoesNotExist('/tmp/out.min.css');
    }

    // =========================================================================
    // StarPageCache — bypass detection
    // =========================================================================

    public function testShouldBypassReturnsTrueForNonGetRequest(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->assertTrue(StarPageCache::shouldBypass());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testShouldBypassReturnsTrueWhenDoNotCachePage(): void
    {
        define('DONOTCACHEPAGE', true);
        $this->assertTrue(StarPageCache::shouldBypass());
    }

    // =========================================================================
    // StarResponseController — upstream header detection
    // =========================================================================

    public function testUpstreamHeadersExistReturnsFalseWhenNoHeaders(): void
    {
        // headers_list() returns an empty array in the CLI/test environment;
        // upstreamHeadersExist() should therefore report no upstream headers.
        $this->assertFalse(StarResponseController::upstreamHeadersExist());
    }

    // =========================================================================
    // StarCache — getUserGroup
    // =========================================================================

    public function testGetUserGroupWithUserId(): void
    {
        $this->assertSame('user_42', (new StarCache())->star_getUserGroup('profile', '42'));
    }

    public function testGetUserGroupWithoutUserId(): void
    {
        $this->assertSame('my_feature', (new StarCache())->star_getUserGroup('my_feature'));
    }

    // =========================================================================
    // StarCache — get/set/delete round-trip (WP object cache stub)
    // =========================================================================

    public function testSetAndGetCachedData(): void
    {
        $cache = new StarCache();
        $data  = ['foo' => 'bar', 'num' => 42];
        $this->assertTrue($cache->star_setCachedData($data, 'test_roundtrip'));
        $this->assertSame($data, $cache->star_getCachedData('test_roundtrip'));
    }

    public function testDeleteCachedData(): void
    {
        $cache = new StarCache();
        $cache->star_setCachedData(['x' => 1], 'test_delete');
        $this->assertTrue($cache->star_deleteCachedData('test_delete'));
        $this->assertFalse($cache->star_getCachedData('test_delete'));
    }

    public function testFlushReloadClearsEntry(): void
    {
        $cache = new StarCache();
        $cache->star_setCachedData(['a' => 'b'], 'test_flush');
        $cache->star_flushReloadCachedData('test_flush');
        $this->assertFalse($cache->star_getCachedData('test_flush'));
    }

    public function testRememberReturnsCachedValue(): void
    {
        $cache     = new StarCache();
        $callCount = 0;
        $callback  = static function () use (&$callCount): array {
            $callCount++;
            return ['computed' => true];
        };

        $first  = $cache->star_remember('test_remember', $callback, 60);
        $second = $cache->star_remember('test_remember', $callback, 60);

        $this->assertSame(['computed' => true], $first);
        $this->assertSame(['computed' => true], $second);
        $this->assertSame(1, $callCount, 'Callback must not be called twice.');
    }

    public function testRememberCachesFalseValue(): void
    {
        $cache     = new StarCache();
        $callCount = 0;
        $callback  = static function () use (&$callCount): bool {
            $callCount++;
            return false;
        };

        $first  = $cache->star_remember('test_remember_false', $callback, 60);
        $second = $cache->star_remember('test_remember_false', $callback, 60);

        $this->assertFalse($first);
        $this->assertFalse($second);
        $this->assertSame(1, $callCount, 'False values must be cached and reused.');
    }

    public function testRememberLockContentionServesStaleWithoutSecondCallbackRun(): void
    {
        $cache     = new StarCache();
        $callCount = 0;
        $callback  = static function () use (&$callCount): array {
            $callCount++;
            return ['computed' => $callCount];
        };
        $first = $cache->star_remember('remember_lock_contention', $callback, 2);

        $keyMethod = new \ReflectionMethod(StarCache::class, 'buildKey');
        $keyMethod->setAccessible(true);
        $key = $keyMethod->invoke($cache, 'remember_lock_contention', null);

        $lockMethod = new \ReflectionMethod(StarCache::class, 'buildRememberLockKey');
        $lockMethod->setAccessible(true);
        $lockKey = $lockMethod->invoke($cache, $key);

        $group = $cache->star_getUserGroup('remember_lock_contention', null);
        $stored = StarCacheAdapter::getWithFound($key, $group);
        $this->assertTrue($stored['found']);
        $this->assertIsArray($stored['value']);

        $stalePayload = $stored['value'];
        $stalePayload['created_at'] = time() - 5;
        $stalePayload['soft_ttl'] = 1;
        $stalePayload['hard_ttl'] = 30;
        $this->assertTrue(StarCacheAdapter::set($key, $stalePayload, 30, $group));

        $this->assertTrue(StarCacheAdapter::add($lockKey, 1, 30, $group));

        $second = $cache->star_remember('remember_lock_contention', $callback, 2);

        $this->assertSame($first, $second);
        $this->assertSame(1, $callCount, 'Callback should not run again while another lock holder is refreshing.');
    }

    public function testGetCachedDataFoundFlagDistinguishesFalseHitFromMiss(): void
    {
        $cache = new StarCache();
        $cache->star_setCachedData(false, 'test_false_value');

        $found = null;
        $value = $cache->star_getCachedData('test_false_value', null, $found);
        $this->assertFalse($value);
        $this->assertTrue($found);

        $foundMiss = null;
        $missValue = $cache->star_getCachedData('test_false_miss', null, $foundMiss);
        $this->assertFalse($missValue);
        $this->assertFalse($foundMiss);
    }

    public function testRememberPropagatesCallbackException(): void
    {
        $cache = new StarCache();
        $this->expectException(\RuntimeException::class);
        $cache->star_remember('test_ex', static function (): never {
            throw new \RuntimeException('callback error');
        }, 60);
    }

    public function testSetWithExplicitTtl(): void
    {
        $cache = new StarCache();
        $this->assertTrue($cache->star_setCachedDataWithTtl(['ttl' => 'test'], 'test_ttl', 120));
        $this->assertSame(['ttl' => 'test'], $cache->star_getCachedData('test_ttl'));
    }

    public function testGetBackendReturnsString(): void
    {
        $this->assertIsString((new StarCache())->star_getBackend());
    }

    public function testIsOpcacheEnabledReturnsBool(): void
    {
        $this->assertIsBool((new StarCache())->star_isOpcacheEnabled());
    }

    // =========================================================================
    // StarTransientCache — site/network key spaces and lifecycle
    // =========================================================================

    public function testTransientCacheSetGetAndDeleteRoundTrip(): void
    {
        $this->assertTrue(StarTransientCache::star_setCachedData(['ok' => true], 'transient_roundtrip'));
        $this->assertSame(['ok' => true], StarTransientCache::star_getCachedData('transient_roundtrip'));
        StarTransientCache::star_deleteCache('transient_roundtrip');
        $this->assertFalse(StarTransientCache::star_getCachedData('transient_roundtrip'));
    }

    public function testTransientCacheIsolatedByBlogId(): void
    {
        $GLOBALS['_starcache_test_blog_id'] = 1;
        $this->assertTrue(StarTransientCache::star_setCachedData('site-1', 'transient_blog_isolation'));

        $GLOBALS['_starcache_test_blog_id'] = 2;
        $this->assertFalse(StarTransientCache::star_getCachedData('transient_blog_isolation'));
        $this->assertTrue(StarTransientCache::star_setCachedData('site-2', 'transient_blog_isolation'));
        $this->assertSame('site-2', StarTransientCache::star_getCachedData('transient_blog_isolation'));

        $GLOBALS['_starcache_test_blog_id'] = 1;
        $this->assertSame('site-1', StarTransientCache::star_getCachedData('transient_blog_isolation'));
    }

    public function testNetworkTransientSharedAcrossBlogIdsAndDeletable(): void
    {
        $GLOBALS['_starcache_test_blog_id'] = 1;
        $this->assertTrue(StarTransientCache::star_setNetworkCachedData('network-value', 'network_transient'));

        $GLOBALS['_starcache_test_blog_id'] = 2;
        $this->assertSame('network-value', StarTransientCache::star_getNetworkCachedData('network_transient'));

        StarTransientCache::star_deleteNetworkCache('network_transient');
        $this->assertFalse(StarTransientCache::star_getNetworkCachedData('network_transient'));
    }

    // =========================================================================
    // StarCacheAdapter — add/flush safety behavior
    // =========================================================================

    public function testMemcachedProbeDoesNotRequireWordPressPluggableFunctions(): void
    {
        self::assertFalse(function_exists('wp_generate_password'));
        $keyMethod = new \ReflectionMethod(StarCacheAdapter::class, 'generateProbeKey');
        $first = $keyMethod->invoke(null);
        $second = $keyMethod->invoke(null);
        self::assertMatchesRegularExpression('/^starcache_probe_[a-f0-9]+$/', $first);
        self::assertNotSame($first, $second);

        if (extension_loaded('memcached')) {
            $probe = new \ReflectionMethod(StarCacheAdapter::class, 'tryMemcached');
            self::assertIsBool($probe->invoke(null));
        }
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testAdapterFallsBackWithoutPluggableFunctionsDuringBootstrap(): void
    {
        if (!extension_loaded('memcached')) {
            self::markTestSkipped('Memcached extension is required.');
        }
        define('WP_REDIS_PORT', 1);
        define('MEMCACHED_SERVERS', [['host' => '127.0.0.1', 'port' => 1]]);
        define('MEMCACHE_SERVER_PORT', 1);
        (new \ReflectionProperty(StarCacheAdapter::class, 'initialised'))->setValue(null, false);
        self::assertFalse(function_exists('wp_generate_password'));
        $log = tempnam(sys_get_temp_dir(), 'starcache-test-');
        self::assertIsString($log);
        $previousLog = ini_set('error_log', $log);
        try {
            StarCacheAdapter::init();
            self::assertSame(StarCacheAdapter::BACKEND_WP, StarCacheAdapter::getBackend());
        } finally {
            if ($previousLog !== false) {
                ini_set('error_log', $previousLog);
            }
            unlink($log);
        }
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testNativeGlobalGroupsFollowActiveNetwork(): void
    {
        require_once dirname(__DIR__) . '/phpstan-bootstrap.php';
        $this->setAdapterBackendForTest(StarCacheAdapter::BACKEND_REDIS, new FakeRedisConnection());
        $cacheClass = new \ReflectionClass(StarObjectCache::class);
        $state = ['prefix' => 'test-prefix', 'generation' => 'test-generation', 'available' => true];
        foreach ($state as $name => $value) {
            $cacheClass->getProperty($name)->setValue(null, $value);
        }
        $cache = new StarObjectCache();
        $groups = new \ReflectionProperty(\WP_Object_Cache::class, 'global_groups');
        $groups->setValue($cache, ['custom' => true, 'users' => true]);
        $scope = new \ReflectionMethod(StarObjectCache::class, 'scope');
        unset($GLOBALS['current_site']);
        self::assertSame('test-prefix:test-generation:network:1', $scope->invoke($cache, 'custom'));
        define('SITE_ID_CURRENT_SITE', 7);
        self::assertSame('test-prefix:test-generation:network:7', $scope->invoke($cache, 'custom'));
        $GLOBALS['current_site'] = (object) ['id' => 1];
        self::assertTrue($cache->set('key', 'network-one', 'custom'));
        self::assertTrue($cache->set('key', 'shared-user', 'users'));
        $GLOBALS['current_site'] = (object) ['id' => 2];
        self::assertFalse($cache->get('key', 'custom'));
        self::assertSame('shared-user', $cache->get('key', 'users'));
        self::assertTrue($cache->set('key', 'network-two', 'custom'));
        self::assertTrue($cache->flush_group('custom'));
        self::assertFalse($cache->get('key', 'custom'));
        $GLOBALS['current_site'] = (object) ['id' => 1];
        self::assertSame('network-one', $cache->get('key', 'custom'));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testNativeRecoveryWaitsAndReusesCommittedGeneration(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('stream_socket_pair')) {
            self::markTestSkipped('Process control and socket pairs are required.');
        }
        require_once dirname(__DIR__) . '/phpstan-bootstrap.php';
        $marker = WP_CONTENT_DIR . '/cache/.starcache-offline';
        if (is_file($marker)) {
            self::markTestSkipped('An outage marker already exists.');
        }
        if (!is_dir(dirname($marker))) {
            mkdir(dirname($marker), 0755, true);
        }
        $lock = fopen($marker . '.lock', 'c');
        self::assertIsResource($lock);
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            self::markTestSkipped('The recovery lock is already in use.');
        }
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($sockets);
        $redis = new FakeRedisConnection();
        $this->setAdapterBackendForTest(StarCacheAdapter::BACKEND_REDIS, $redis);
        $GLOBALS['table_prefix'] = 'wp_';
        $salt = defined('WP_CACHE_KEY_SALT') ? WP_CACHE_KEY_SALT : '';
        $prefix = 'scwp:' . hash('sha256', DB_NAME . ':wp_:' . $salt);
        $redis->set($prefix, 'committed-generation');
        $pid = pcntl_fork();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            fclose($sockets[0]);
            fclose($lock);
            $healthy = StarObjectCache::prepare() ? StarObjectCache::generation() : 'failed';
            fwrite($sockets[1], $healthy . "\n");
            fgets($sockets[1]);
            $result = StarObjectCache::prepare() ? StarObjectCache::generation() : 'failed';
            fwrite($sockets[1], $result . "\n");
            fclose($sockets[1]);
            exit(0);
        }
        fclose($sockets[1]);
        try {
            stream_set_timeout($sockets[0], 5);
            self::assertSame("committed-generation\n", fgets($sockets[0]));
            touch($marker);
            fwrite($sockets[0], "recover\n");
            $read = [$sockets[0]];
            $write = null;
            $except = null;
            self::assertSame(0, stream_select($read, $write, $except, 0, 300000));
            unlink($marker);
            flock($lock, LOCK_UN);
            self::assertSame("committed-generation\n", fgets($sockets[0]));
        } finally {
            @unlink($marker);
            flock($lock, LOCK_UN);
            fclose($lock);
            fclose($sockets[0]);
            pcntl_waitpid($pid, $status);
        }
        touch($marker);
        self::assertTrue(StarObjectCache::prepare());
        $generation = StarObjectCache::generation();
        self::assertNotSame('committed-generation', $generation);
        self::assertFileDoesNotExist($marker);
        self::assertTrue(StarObjectCache::prepare());
        self::assertSame($generation, StarObjectCache::generation());
        self::assertFileExists($marker . '.lock');
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testNativeFallbackMutationsReassertOutageMarker(): void
    {
        require_once dirname(__DIR__) . '/phpstan-bootstrap.php';
        $marker = WP_CONTENT_DIR . '/cache/.starcache-offline';
        if (is_file($marker)) {
            self::markTestSkipped('An outage marker already exists.');
        }
        if (!is_dir(dirname($marker))) {
            mkdir(dirname($marker), 0755, true);
        }

        StarObjectCache::markUnavailable();
        $cache = new StarObjectCache();
        $mutations = [
            static fn () => $cache->set('key', 'value'),
            static fn () => $cache->add('key', 'value'),
            static fn () => $cache->replace('key', 'value'),
            static fn () => $cache->delete('key'),
            static fn () => $cache->incr('key'),
            static fn () => $cache->decr('key'),
            static fn () => $cache->flush(),
            static fn () => $cache->flushSite(),
            static fn () => $cache->flush_group('group'),
        ];

        try {
            self::assertFalse($cache->flushSite());
            self::assertFalse($cache->flush());
            foreach ($mutations as $mutate) {
                @unlink($marker);
                $mutate();
                self::assertFileExists($marker);
            }
        } finally {
            @unlink($marker);
        }
    }

    public function testAdapterAddStoresOnlyWhenAbsentInWpFallback(): void
    {
        $this->assertTrue(StarCacheAdapter::add('adapter_add', 'first', 30, 'group'));
        $this->assertFalse(StarCacheAdapter::add('adapter_add', 'second', 30, 'group'));
        $this->assertSame('first', StarCacheAdapter::get('adapter_add', 'group'));
    }

    public function testAdapterFlushBlockedWithoutDangerousFlushConstant(): void
    {
        $this->assertFalse(StarCacheAdapter::flush());
        $this->assertSame(0, (int) ($GLOBALS['_starcache_wp_cache_flush_calls'] ?? -1));
    }

    // =========================================================================
    // StarQueryCache (legacy utility) — key determinism + version invalidation
    // =========================================================================

    public function testCachedWpdbQueryKeyIsDeterministic(): void
    {
        // Two identical SQL queries must resolve to the same cache entry.
        global $wpdb;
        $wpdb->callCount = 0;
        wp_cache_delete_group('starcache_wpdb');

        $sql = 'SELECT ID FROM wp_posts WHERE post_status = "publish" LIMIT 10';

        StarQueryCache::cachedWpdbQuery($sql); // miss → populates cache
        StarQueryCache::cachedWpdbQuery($sql); // hit  → no additional wpdb call

        $this->assertSame(1, $wpdb->callCount, 'Second call with same SQL must be served from cache.');
    }

    public function testCachedWpdbQueryKeyVariesBySql(): void
    {
        // Two different SQL statements must use independent cache entries.
        // We verify this by checking that the second SQL causes a fresh wpdb hit
        // while the first SQL is served from cache (call count = 1 not 2).
        global $wpdb;
        $wpdb->callCount = 0;
        wp_cache_delete_group('starcache_wpdb');

        $sql1 = 'SELECT ID FROM wp_posts WHERE post_status = "publish" LIMIT 10';
        $sql2 = 'SELECT ID FROM wp_posts WHERE post_status = "draft" LIMIT 10';

        StarQueryCache::cachedWpdbQuery($sql1); // miss → wpdb call 1
        StarQueryCache::cachedWpdbQuery($sql1); // hit  → no new wpdb call
        StarQueryCache::cachedWpdbQuery($sql2); // miss → wpdb call 2

        $this->assertSame(2, $wpdb->callCount, 'Each distinct SQL string must produce a separate cache key.');
    }

    public function testQueryCacheInvalidatedByVersionBump(): void
    {
        // Use a fresh group so no prior test state interferes.
        $group = 'test_q_invalidate_' . uniqid();

        // Version starts at 1 for any unknown group.
        $this->assertSame(1, StarVersionStore::get($group));

        // Key at version 1
        $keyV1 = StarCacheKey::build('homepage_posts', null, $group);

        // Bump makes all keys embedding the old version unreachable.
        StarVersionStore::bump($group);
        $keyV2 = StarCacheKey::build('homepage_posts', null, $group);

        $this->assertNotSame($keyV1, $keyV2, 'Bumped version must produce a different key.');

        // Resetting back to version 1 must reproduce the original key.
        StarVersionStore::reset($group);
        $keyV1again = StarCacheKey::build('homepage_posts', null, $group);

        $this->assertSame($keyV1, $keyV1again, 'Same version must produce the same key.');
    }

    public function testQueryCacheKeyIncludesBlogId(): void
    {
        // StarQueryCache::cachedWpdbQuery() embeds the blog ID in its cache key
        // so that identical SQL on different sites never shares entries.
        // We verify this by:
        //   1. Running a query on site 1 → populates the site-1 key.
        //   2. Confirming the second call on site 1 is a cache hit (wpdb called once).
        //   3. Switching to site 2 → the same SQL must produce a different key,
        //      causing a cache MISS and a fresh wpdb call.
        global $wpdb;

        // Start fresh with site 1.
        $GLOBALS['_starcache_test_blog_id'] = 1;
        $wpdb->callCount = 0;
        wp_cache_delete_group('starcache_wpdb');

        $sql = 'SELECT ID FROM wp_posts WHERE post_status = "publish" ORDER BY ID LIMIT 5';

        StarQueryCache::cachedWpdbQuery($sql); // MISS on site 1 — populates key sc_sql_1_*
        StarQueryCache::cachedWpdbQuery($sql); // HIT  on site 1 — served from cache
        $this->assertSame(1, $wpdb->callCount, 'Second call on the same site must be served from cache.');

        // Switch to site 2 — same SQL, different key prefix.
        $GLOBALS['_starcache_test_blog_id'] = 2;

        StarQueryCache::cachedWpdbQuery($sql); // MISS on site 2 — sc_sql_2_* is cold
        $this->assertSame(
            2,
            $wpdb->callCount,
            'Same SQL on a different site must be a cache miss due to different blog-ID key prefix.'
        );
    }

    public function testQueryCacheVersionGroupQueriesDefaultsToOne(): void
    {
        // GROUP_QUERIES must start at version 1 in a fresh environment.
        // (setUp() calls StarCacheContext::reset() but not StarVersionStore::reset()
        //  so we use a unique group name to avoid cross-test interference.)
        $uniqueGroup = 'test_qcache_' . uniqid();
        $this->assertSame(1, StarVersionStore::get($uniqueGroup));
    }

    // =========================================================================
    // StarAssetMinifier — asynchronous stored-file model
    // =========================================================================

    public function testAssetFirstRequestServesOriginalThenServesStoredMinifiedFile(): void
    {
        $uniqueSuffix = uniqid('', true);
        $themeName    = 'starcache-test-' . $uniqueSuffix;
        $assetHandle  = 'theme-style-' . $uniqueSuffix;
        $assetDir     = WP_CONTENT_DIR . '/themes/' . $themeName;
        $assetPath    = $assetDir . '/style.css';
        if (!is_dir($assetDir)) {
            $this->assertTrue(mkdir($assetDir, 0755, true), 'Failed to create asset directory: ' . $assetDir);
        }
        $this->assertNotFalse(file_put_contents($assetPath, '/* c */ body { color : red ; }'));

        $blogId  = (int) $GLOBALS['_starcache_test_blog_id'];
        $baseDir = WP_CONTENT_DIR . '/cache/starcache/assets/' . $blogId;
        if (!is_dir($baseDir)) {
            $this->assertTrue(mkdir($baseDir, 0755, true), 'Failed to create cache base directory: ' . $baseDir);
        }

        // Remove any leftover cached file for this handle so the first request is always a miss.
        $cachedPattern = $baseDir . '/' . $assetHandle . '.*';
        foreach (glob($cachedPattern) ?: [] as $staleFile) {
            @unlink($staleFile);
        }

        $styles = new \WP_Styles();
        $styles->queue            = [$assetHandle];
        $styles->registered[$assetHandle] = (object) [
            'src' => WP_CONTENT_URL . '/themes/' . $themeName . '/style.css',
            'ver' => null,
        ];
        $GLOBALS['wp_styles'] = $styles;

        $GLOBALS['_starcache_test_filters']['starcache_minify_enabled'] = true;
        StarAssetMinifier::init();
        StarAssetMinifier::processStyles();
        $this->assertSame(
            WP_CONTENT_URL . '/themes/' . $themeName . '/style.css',
            $styles->registered[$assetHandle]->src,
            'First request must keep original asset URL while build is pending.'
        );

        $scheduled = $GLOBALS['_starcache_scheduled_events'];
        $this->assertNotEmpty($scheduled, 'First request should schedule an async asset build.');
        $event = end($scheduled);
        $args  = $event['args'];
        StarAssetMinifier::buildAssetFromCron($args[0], $args[1], $args[2]);

        StarAssetMinifier::processStyles();
        $this->assertStringContainsString('.min.css', $styles->registered[$assetHandle]->src);
        $this->assertStringContainsString(
            '/cache/starcache/assets/' . $blogId . '/',
            $styles->registered[$assetHandle]->src
        );
    }

    // =========================================================================
    // StarCacheAdapter — backend round-trip semantics
    // =========================================================================

    public function testBackendRoundTripRedisValues(): void
    {
        $this->assertBackendRoundTripValues(
            StarCacheAdapter::BACKEND_REDIS,
            new FakeRedisConnection(),
            [false, ['a' => 1], 'hello', null]
        );
    }

    public function testBackendHitsRestoreObjects(): void
    {
        $backends = [
            StarCacheAdapter::BACKEND_REDIS => new FakeRedisConnection(),
            StarCacheAdapter::BACKEND_MEMCACHED => new FakeMemcachedConnection(),
        ];
        foreach ($backends as $backend => $connection) {
            $this->setAdapterBackendForTest($backend, $connection);
            $value = [(object) ['title' => 'Hello']];
            self::assertTrue(StarCacheAdapter::set('objects', $value, 60, 'grp'));
            self::assertEquals($value, StarCacheAdapter::get('objects', 'grp'));
        }
    }

    public function testUnrestorableObjectIsAMiss(): void
    {
        $this->setAdapterBackendForTest(StarCacheAdapter::BACKEND_REDIS, new FakeRedisConnection());
        self::assertTrue(StarCacheAdapter::set('broken', new UnrestorableValue(), 60, 'grp'));
        $log = ini_set('error_log', '/dev/null');
        try {
            self::assertFalse(StarCacheAdapter::getWithFound('broken', 'grp')['found']);
        } finally {
            ini_set('error_log', (string) $log);
        }
    }

    public function testBackendRoundTripMemcachedValues(): void
    {
        $this->assertBackendRoundTripValues(
            StarCacheAdapter::BACKEND_MEMCACHED,
            new FakeMemcachedConnection(),
            [false, ['a' => 1], 'hello', null]
        );
    }

    public function testPredisPingHelperAcceptsValidPongResponses(): void
    {
        $method = new \ReflectionMethod(StarCacheAdapter::class, 'isSuccessfulPredisPing');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke(null, 'PONG'));
        $this->assertTrue($method->invoke(null, '+PONG'));
        $this->assertTrue($method->invoke(null, new FakePredisPongResponse()));
    }

    public function testPredisPingHelperRejectsErrorLikeResponses(): void
    {
        $method = new \ReflectionMethod(StarCacheAdapter::class, 'isSuccessfulPredisPing');
        $method->setAccessible(true);

        $this->assertFalse($method->invoke(null, null));
        $this->assertFalse($method->invoke(null, false));
        $this->assertFalse($method->invoke(null, 'NOAUTH Authentication required.'));
        $this->assertFalse($method->invoke(null, new FakePredisErrorResponse()));
    }

    public function testPredisSetResultHelperAcceptsStatusResponses(): void
    {
        $method = new \ReflectionMethod(StarCacheAdapter::class, 'isSuccessfulSetResult');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke(null, 'OK'));
        $this->assertTrue($method->invoke(null, '+OK'));
        $this->assertTrue($method->invoke(null, new FakePredisOkResponse()));
        $this->assertTrue($method->invoke(null, new FakePredisStringOkResponse()));
    }

    public function testPredisSetResultHelperRejectsErrorResponses(): void
    {
        $method = new \ReflectionMethod(StarCacheAdapter::class, 'isSuccessfulSetResult');
        $method->setAccessible(true);

        $this->assertFalse($method->invoke(null, null));
        $this->assertFalse($method->invoke(null, false));
        $this->assertFalse($method->invoke(null, 'NOAUTH Authentication required.'));
        $this->assertFalse($method->invoke(null, new FakePredisErrorResponse()));
    }

    // =========================================================================
    // Version invalidation — no backend flush
    // =========================================================================

    public function testFailedInvalidationDoesNotAnnouncePurge(): void
    {
        $reject = new class extends FakeRedisConnection {
            public function set($key, $value, $options = null): bool
            {
                return false;
            }
        };
        $this->setAdapterBackendForTest(StarCacheAdapter::BACKEND_REDIS, $reject);
        $post = new \WP_Post(42);
        StarPageCache::purgeOnSave(42, $post);
        self::assertNotContains('starcache_after_purge', $GLOBALS['_starcache_test_actions']);
        self::assertNotContains('starcache_version_bumped', $GLOBALS['_starcache_test_actions']);
        self::assertFalse(StarVersionStore::bumpAll());

        $this->setAdapterBackendForTest(StarCacheAdapter::BACKEND_REDIS, new FakeRedisConnection());
        StarPageCache::purgeOnSave(42, $post);
        self::assertContains('starcache_after_purge', $GLOBALS['_starcache_test_actions']);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testRuntimeFallbackDoesNotReportPurgeWhenMemcacheIsConfigured(): void
    {
        define('MEMCACHE_SERVER_PORT', 11211);
        $this->resetAdapterToWpFallback();
        $post = new \WP_Post(42);
        $log = tempnam(sys_get_temp_dir(), 'starcache-');
        self::assertIsString($log);
        $previousLog = ini_set('error_log', $log);
        try {
            StarPageCache::purgeOnSave(42, $post);

            self::assertSame('runtime', StarCacheAdapter::getBackendCapabilities()['wp_object_cache_mode']);
            self::assertNotContains('starcache_after_purge', $GLOBALS['_starcache_test_actions']);
            self::assertStringContainsString(
                'Post invalidation incomplete for post 42',
                (string) file_get_contents($log)
            );
        } finally {
            if ($previousLog !== false) {
                ini_set('error_log', $previousLog);
            }
            unlink($log);
        }
    }

    public function testFailedRememberWriteReturnsComputedValueAndLogsWithoutPayload(): void
    {
        $reject = new class extends FakeRedisConnection {
            public function setEx($key, $expiration, $value): bool
            {
                return false;
            }
        };
        $this->setAdapterBackendForTest(StarCacheAdapter::BACKEND_REDIS, $reject);
        $log = tempnam(sys_get_temp_dir(), 'starcache-');
        self::assertNotFalse($log);
        $previous = ini_set('error_log', $log);
        try {
            $cache = new StarCache();
            $value = $cache->star_remember('private-key', static fn() => 'private-value', 60);
            self::assertSame('private-value', $value);
            self::assertFalse($cache->star_getCachedData('private-key'));
            $messages = file_get_contents($log);
            self::assertStringContainsString('Remember write failed', $messages);
            self::assertStringNotContainsString('private-', $messages);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }

    public function testVersionBumpInvalidatesWithoutBackendFlush(): void
    {
        $group = 'vtest_' . uniqid('', true);
        $v1Key = StarCacheKey::build('invalidate-key', null, $group);
        $this->assertTrue(StarCacheAdapter::set($v1Key, 'payload-v1', 3600, 'vtest'));

        $this->assertSame('payload-v1', StarCacheAdapter::get($v1Key, 'vtest'));
        StarVersionStore::bump($group);
        $v2Key = StarCacheKey::build('invalidate-key', null, $group);
        $this->assertNotSame($v1Key, $v2Key);
        $this->assertFalse(StarCacheAdapter::get($v2Key, 'vtest'));
        $this->assertSame('payload-v1', StarCacheAdapter::get($v1Key, 'vtest'));
        $this->assertSame(0, (int) ($GLOBALS['_starcache_wp_cache_flush_calls'] ?? 0));
    }

    // =========================================================================
    // Multisite isolation — page, object, query, asset
    // =========================================================================

    public function testMultisiteBlogIdIsolatesPageObjectDeprecatedQueryAndAssetCacheSpaces(): void
    {
        // Object cache space
        $GLOBALS['_starcache_test_blog_id'] = 1;
        $obj1 = StarCacheKey::build('obj-test');
        $GLOBALS['_starcache_test_blog_id'] = 2;
        $obj2 = StarCacheKey::build('obj-test');
        $this->assertNotSame($obj1, $obj2);

        // Query cache space (existing StarQueryCache key model)
        global $wpdb;
        $wpdb->callCount = 0;
        $sql = 'SELECT ID FROM wp_posts WHERE post_status = "publish" LIMIT 3';
        $GLOBALS['_starcache_test_blog_id'] = 1;
        StarQueryCache::cachedWpdbQuery($sql);
        StarQueryCache::cachedWpdbQuery($sql);
        $this->assertSame(1, $wpdb->callCount);
        $GLOBALS['_starcache_test_blog_id'] = 2;
        StarQueryCache::cachedWpdbQuery($sql);
        $this->assertSame(2, $wpdb->callCount);

        // Page cache key space
        $GLOBALS['_starcache_test_blog_id'] = 1;
        $page1 = $this->buildPageKeyForTest('http://localhost/sample');
        $GLOBALS['_starcache_test_blog_id'] = 2;
        $page2 = $this->buildPageKeyForTest('http://localhost/sample');
        $this->assertNotSame($page1, $page2);

        // Asset cache directory space
        $GLOBALS['_starcache_test_filters']['starcache_minify_enabled'] = true;
        $GLOBALS['_starcache_test_blog_id'] = 1;
        StarAssetMinifier::init();
        $dir1 = $this->readAssetCacheDir();
        $GLOBALS['_starcache_test_blog_id'] = 2;
        StarAssetMinifier::init();
        $dir2 = $this->readAssetCacheDir();
        $this->assertNotSame($dir1, $dir2);
    }

    // =========================================================================
    // Test helpers
    // =========================================================================

    private function resetAdapterToWpFallback(): void
    {
        $ref = new \ReflectionClass(StarCacheAdapter::class);
        foreach (
            [
                'connection'      => null,
                'detectedBackend' => StarCacheAdapter::BACKEND_WP,
                'initialised'     => true,
            ] as $name => $value
        ) {
            $prop = $ref->getProperty($name);
            $prop->setAccessible(true);
            $prop->setValue(null, $value);
        }
    }

    private function setAdapterBackendForTest(string $backend, object $connection): void
    {
        $ref = new \ReflectionClass(StarCacheAdapter::class);

        $connectionProperty = $ref->getProperty('connection');
        $connectionProperty->setAccessible(true);
        $connectionProperty->setValue(null, $connection);

        $backendProperty = $ref->getProperty('detectedBackend');
        $backendProperty->setAccessible(true);
        $backendProperty->setValue(null, $backend);

        $initialisedProperty = $ref->getProperty('initialised');
        $initialisedProperty->setAccessible(true);
        $initialisedProperty->setValue(null, true);
    }

    /**
     * @param list<mixed> $values
     */
    private function assertBackendRoundTripValues(string $backend, object $connection, array $values): void
    {
        $this->setAdapterBackendForTest($backend, $connection);
        foreach ($values as $index => $value) {
            $key = 'roundtrip_' . $backend . '_' . $index;
            $this->assertTrue(StarCacheAdapter::set($key, $value, 120, 'grp'));
            $hit = StarCacheAdapter::getWithFound($key, 'grp');
            $this->assertTrue($hit['found'], 'Expected cache hit for ' . $backend . ' value index ' . $index);
            $this->assertSame($value, $hit['value']);
        }
    }

    private function buildPageKeyForTest(string $url): string
    {
        $method = new \ReflectionMethod(StarPageCache::class, 'buildPageKeyFromUrl');
        $method->setAccessible(true);
        return $method->invoke(null, $url);
    }

    private function readAssetCacheDir(): string
    {
        $prop = new \ReflectionProperty(StarAssetMinifier::class, 'cacheDir');
        $prop->setAccessible(true);
        return (string) $prop->getValue();
    }
}
