#!/usr/bin/env bash
# Builds the live, Google-indexable site into a separate folder: tools/package.sh <empty-output-folder>
set -euo pipefail
OUT="$1"; HERE="$(cd "$(dirname "$0")/.." && pwd)"
: "${TURNSTILE_SITE_KEY:?Add the TURNSTILE_SITE_KEY secret in GitHub}" "${TURNSTILE_SECRET_KEY:?Add the TURNSTILE_SECRET_KEY secret in GitHub}" "${CONTACT_EMAIL:?Add the CONTACT_EMAIL secret in GitHub}" "${RESEND_API_KEY:?Add the RESEND_API_KEY secret in GitHub}"
mkdir -p "$OUT"
[ -z "$(ls -A "$OUT")" ] || { echo "Output folder is not empty: $OUT"; exit 1; }
WORK="$(mktemp -d)"
(cd "$HERE" && tar cf - --exclude=./.git .) | tar xf - -C "$WORK"
(cd "$WORK" && TURNSTILE_SITE_KEY="$(tr -d '[:space:]' <<<"$TURNSTILE_SITE_KEY")" SITE_URL="https://southwestdesignstudio.com" LAUNCH=1 python3 tools/build.py >/dev/null)
(cd "$WORK" && tar cf - index.html robots.txt sitemap.xml about portfolio services visit privacy css js fonts img media contact.php) | tar xf - -C "$OUT"
python3 - "$OUT/contact-config.php" <<'PY'
import os, re, sys
v = {k: os.environ[k].strip() for k in ("CONTACT_EMAIL", "RESEND_API_KEY", "TURNSTILE_SECRET_KEY", "TURNSTILE_SITE_KEY")}
if not re.fullmatch(r"[^@\s]+@[^@\s]+\.[^@\s]+", v["CONTACT_EMAIL"]): sys.exit("CONTACT_EMAIL is not an email address")
if not re.fullmatch(r"re_[A-Za-z0-9_]{10,}", v["RESEND_API_KEY"]): sys.exit("RESEND_API_KEY does not look like a Resend key (it starts with re_)")
for k in ("TURNSTILE_SECRET_KEY", "TURNSTILE_SITE_KEY"):
    if not re.fullmatch(r"[\w-]{15,}", v[k]): sys.exit(k + " does not look like a Cloudflare key")
if v["TURNSTILE_SECRET_KEY"] == v["TURNSTILE_SITE_KEY"] or len(v["TURNSTILE_SITE_KEY"]) > len(v["TURNSTILE_SECRET_KEY"]): sys.exit("The two Cloudflare keys look swapped")
q = lambda s: "'" + s.replace("\\", "\\\\").replace("'", "\\'") + "'"
open(sys.argv[1], "w").write("<?php\nif (!defined('SWDS_CONTACT')) { http_response_code(404); exit; }\nreturn array(\n  'to' => %s,\n  'from' => 'website@southwestdesignstudio.com',\n  'resend' => %s,\n  'secret' => %s,\n  'hosts' => array('southwestdesignstudio.com', 'www.southwestdesignstudio.com'),\n);\n" % (q(v["CONTACT_EMAIL"]), q(v["RESEND_API_KEY"]), q(v["TURNSTILE_SECRET_KEY"])))
PY
if grep -rlE 'noindex|github\.io|lovable\.app' "$OUT" --include=*.html --include=*.xml --include=*.txt --include=*.js; then echo "Preview settings leaked into the live build"; exit 1; fi
echo "Built $(find "$OUT" -type f | wc -l) files, $(du -sh "$OUT" | cut -f1)"
