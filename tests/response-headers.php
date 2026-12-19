<?php

declare(strict_types=1);

namespace StarCache;

/** @return list<string> */
function headers_list(): array
{
    return $GLOBALS['_starcache_test_response_headers'] ?? [];
}
