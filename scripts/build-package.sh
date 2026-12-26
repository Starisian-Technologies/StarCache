#!/usr/bin/env bash
# ************************************************************************
# STARISIAN TECHNOLOGIES - PROPRIETARY AND CONFIDENTIAL
# Copyright © 2026 Starisian Technologies (Max Barrett)
# Jurisdiction: Los Angeles, CA
# ************************************************************************
# Build the MU-plugin archive and prove that the packaged loader works.
# Usage: scripts/build-package.sh <archive-name.zip> [output-directory]
set -euo pipefail

archive="${1:?archive name required}"
root="$(cd "$(dirname "$0")/.." && pwd)"
out="${2:-$root/dist}"
if [[ ! "$archive" =~ ^[A-Za-z0-9][A-Za-z0-9._-]+\.zip$ ]]; then
    echo "Invalid archive name: $archive" >&2
    exit 1
fi

stage="$(mktemp -d)"
trap 'rm -rf "${stage:?}"' EXIT
mkdir -p "$stage/starcache" "$out"

cp "$root/starcache.php" "$stage/"
cp "$root"/{LICENSE.md,README.md,index.php,object-cache.php,uninstall.php} "$root"/Star*.php "$stage/starcache/"

# Every companion class must load from the packaged layout.
php -d display_errors=stderr -r '
    define("ABSPATH", sys_get_temp_dir() . "/");
    function add_action() {}
    function add_filter() {}
    require $argv[1] . "/starcache.php";
    foreach (glob($argv[1] . "/starcache/Star*.php") as $file) {
        $class = "StarCache\\" . basename($file, ".php");
        // StarObjectCache is loaded by the optional object-cache.php drop-in.
        if ($class !== "StarCache\\StarObjectCache" && !class_exists($class, false)) {
            fwrite(STDERR, "Packaged loader did not load $class\n");
            exit(1);
        }
    }
' "$stage"

(cd "$stage" && zip -qrX "$archive" starcache.php starcache)
mv -f "$stage/$archive" "$out/$archive"
echo "$out/$archive"
