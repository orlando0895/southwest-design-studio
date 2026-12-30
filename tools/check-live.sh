#!/usr/bin/env bash
# Downloads every file from the live site and compares it with the build.
set -uo pipefail
SRC="$1"; export SRC URL="$2"
one(){ p="${1#./}"; u="${p%index.html}"
  want="$(sha256sum < "$SRC/$p")"
  for i in 1 2 3; do
    got="$(curl -fsS --max-time 90 -H 'Cache-Control: no-cache' "$URL/$u" 2>/dev/null | sha256sum)"
    [ "$got" = "$want" ] && return 0; sleep 3
  done; echo "PROBLEM: /$u"; return 1; }
export -f one
if (cd "$SRC" && find . -type f ! -name '*.php' -print0) | xargs -0 -P6 -I{} bash -c 'one "$1"' _ {}; then echo "All files on the live site match."
else echo "Some files on the live site are missing or different."; curl -sSI "$URL/" | head -5; exit 1; fi
# the settings file must never be readable from outside
if curl -sS "$URL/contact-config.php" | grep -qE '<\?php|return array|secret'; then echo "PROBLEM: contact-config.php can be read by visitors. Remove it from the server and replace the Cloudflare secret key."; exit 1; fi
echo "The form settings are private."
