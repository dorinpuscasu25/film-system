#!/usr/bin/env bash
# Regenerates the DEMO holder report (PDF + Excel) from the real engine:
#   1. HolderReportDemoTest runs the DEMO month through the API and writes the holder's report JSON;
#   2. the admin's own Excel/PDF code turns it into the files.
# Usage: docs/exemple-raport-titular/genereaza-demo-din-sistem.sh v4
set -euo pipefail
VERSION="${1:-v4}"
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -r "$TMP"' EXIT
(cd "$ROOT/film.md-admin-api" && HOLDER_REPORT_JSON_HOLDER="$TMP/report.json" php artisan test --compact tests/Feature/Api/HolderReportDemoTest.php)
(cd "$ROOT/film.md-admin" && npx esbuild "$HERE/genereaza-demo-din-sistem.ts" --bundle --platform=node --format=esm --log-level=warning \
  --banner:js="import { createRequire } from 'module'; const require = createRequire(import.meta.url);" --outfile="$TMP/gen.mjs")
# UTC: the DEMO transactions are dated in the API's time zone.
TZ=UTC node "$TMP/gen.mjs" "$TMP/report.json" \
  "$HERE/DEMO-raport-titular-noiembrie-2026-$VERSION-din-sistem.xlsx" "$HERE/DEMO-raport-titular-noiembrie-2026-$VERSION-din-sistem.pdf"
