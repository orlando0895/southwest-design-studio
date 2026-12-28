#!/usr/bin/env bash
# Builds the live, Google-indexable site into a separate folder: tools/package.sh <empty-output-folder>
set -euo pipefail
OUT="$1"; HERE="$(cd "$(dirname "$0")/.." && pwd)"
mkdir -p "$OUT"
[ -z "$(ls -A "$OUT")" ] || { echo "Output folder is not empty: $OUT"; exit 1; }
WORK="$(mktemp -d)"
(cd "$HERE" && tar cf - --exclude=./.git .) | tar xf - -C "$WORK"
(cd "$WORK" && SITE_URL="https://southwestdesignstudio.com" LAUNCH=1 python3 tools/build.py >/dev/null)
(cd "$WORK" && tar cf - index.html robots.txt sitemap.xml about portfolio services visit privacy css js fonts img media) | tar xf - -C "$OUT"
if grep -rlE 'noindex|github\.io|lovable\.app' "$OUT" --include=*.html --include=*.xml --include=*.txt --include=*.js; then echo "Preview settings leaked into the live build"; exit 1; fi
echo "Built $(find "$OUT" -type f | wc -l) files, $(du -sh "$OUT" | cut -f1)"
