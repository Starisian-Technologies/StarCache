<?php

/************************************************************************
 * STARISIAN TECHNOLOGIES - PROPRIETARY AND CONFIDENTIAL
 * Copyright © 2026 Starisian Technologies (Max Barrett)
 * Jurisdiction: Los Angeles, CA
 ************************************************************************/

declare(strict_types=1);

namespace StarCache;

/** @return list<string> */
function headers_list(): array
{
    return $GLOBALS['_starcache_test_response_headers'] ?? [];
}

function headers_sent(): bool
{
    return false;
}

function header(string $header): void
{
    $name = strtolower(strtok($header, ':'));
    $GLOBALS['_starcache_test_response_headers'] = array_values(array_filter(
        headers_list(),
        static fn (string $existing): bool => strtolower(strtok($existing, ':')) !== $name
    ));
    $GLOBALS['_starcache_test_response_headers'][] = $header;
}
