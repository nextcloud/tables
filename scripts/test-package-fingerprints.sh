#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
set -euo pipefail
cd "${1:?Usage: bash test-package-fingerprints.sh APP_DIRECTORY [verify]}"
manifest=BUILD-ASSETS.sha256
if [[ "${2:-}" == verify ]]; then
  sha256sum -c "$manifest"
  exit
fi
test -s js/tables-main.mjs
test -s l10n/de.js
test -s l10n/de_DE.js
find js l10n -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum > "$manifest"
test -s "$manifest"
sha256sum -c "$manifest"
