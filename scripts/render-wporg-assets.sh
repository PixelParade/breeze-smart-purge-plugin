#!/usr/bin/env bash
# Render the wordpress.org / agency icons and banners from the SVG sources with headless Chrome.
# Each size is rendered natively from vector, so nothing is resampled out of proportion.
# Usage (repo root, Git Bash): bash scripts/render-wporg-assets.sh [path-to-chrome]
set -euo pipefail

CHROME="${1:-/c/Program Files/Google/Chrome/Application/chrome.exe}"
SRC="assets/wporg/source"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

to_url() { if command -v cygpath >/dev/null; then echo "file:///$(cygpath -m "$1")"; else echo "file://$1"; fi; }
to_out() { if command -v cygpath >/dev/null; then cygpath -m "$1"; else echo "$1"; fi; }

render() { # svg width height out [extra chrome args]
	local svg="$1" w="$2" h="$3" out="$4" extra="${5:-}"
	sed -E "0,/width=\"[0-9]+\" height=\"[0-9]+\"/s//width=\"$w\" height=\"$h\"/" "$svg" > "$TMP/a.svg"
	printf '<!doctype html><html><head><style>html,body{margin:0;padding:0;background:transparent;overflow:hidden}</style></head><body>%s</body></html>' "$(cat "$TMP/a.svg")" > "$TMP/a.html"
	# shellcheck disable=SC2086
	"$CHROME" --headless=new --disable-gpu --hide-scrollbars --force-device-scale-factor=1 $extra \
		--window-size="$w,$h" --screenshot="$(to_out "$PWD/$out")" "$(to_url "$TMP/a.html")" 2>/dev/null
	echo "rendered $out (${w}x${h})"
}

render "$SRC/banner.svg" 1544 500 assets/wporg/banner-1544x500.png
render "$SRC/banner.svg" 772 250 assets/wporg/banner-772x250.png
for n in 128 256; do
	render "$SRC/icon.svg" "$n" "$n" "assets/wporg/icon-${n}x${n}.png" "--default-background-color=00000000"
done
for n in 128 256 512; do
	render "$SRC/icon.svg" "$n" "$n" "assets/icon-${n}x${n}.png" "--default-background-color=00000000"
done
