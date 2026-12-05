#!/usr/bin/env bash
# Build the UISP plugin zip for dishnet-shopbot-bridge (upload in UISP → Settings → Plugins → Add plugin).
#   scripts/pack-ucrm-bridge.sh            → dist/dishnet-shopbot-bridge-<version>.zip
set -euo pipefail
cd "$(dirname "$0")/.."
src=integrations/ucrm/dishnet-shopbot-bridge
ver=$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["information"]["version"];' "$src/manifest.json")
out="dist/dishnet-shopbot-bridge-${ver}.zip"
mkdir -p dist
rm -f "$out"
(cd "$src" && zip -q -r -X "../../../$out" manifest.json main.php public.php src)
echo "$out"
