#!/usr/bin/env bash
# Uploads a built folder over encrypted FTP. Never deletes anything on the server.
# Needs FTP_HOST, FTP_USERNAME and LFTP_PASSWORD in the environment.
set -euo pipefail
SRC="$1"
: "${FTP_HOST:?}" "${FTP_USERNAME:?Add the FTP_USERNAME secret in GitHub}" "${LFTP_PASSWORD:?Add the FTP_PASSWORD secret in GitHub}"
run(){ lftp -c "set cmd:fail-exit yes; set net:max-retries 3; set net:timeout 30; set ftp:ssl-force yes; set ftp:ssl-protect-data yes; set ssl:verify-certificate ${FTP_VERIFY:-yes}; open --user \"$FTP_USERNAME\" --env-password \"$FTP_HOST\"; $1"; }
LIST="$(run 'cls -1')"
if grep -qxE 'public_html/?' <<<"$LIST"; then echo "This login opens the whole hosting account, not the design studio folder. Stopping so no other site is touched."; exit 1; fi
if grep -qiE '^(index\.(php|html?)|wp-config\.php)$' <<<"$LIST"; then
  OURS=no
  if grep -qx 'robots.txt' <<<"$LIST"; then
    ROBOTS="$(run 'cat robots.txt')"
    if grep -q 'southwestdesignstudio.com/sitemap.xml' <<<"$ROBOTS"; then OURS=yes; fi
  fi
  [ "$OURS" = yes ] || { echo "Another website is already in this folder. Stopping so it is not overwritten."; exit 1; }
fi
# assets first, home page last, so visitors never see a half-uploaded site
ASSETS="--no-perms --exclude-glob index.html --exclude-glob robots.txt"
for try in 1 2 3 4; do
  run "mirror -R $ASSETS --parallel=4 \"$SRC/\" ./"
  # anything still listed here is missing or the wrong size on the server
  LEFT="$(run "mirror -R $ASSETS --ignore-time --dry-run \"$SRC/\" ./" | grep -vE '^(mkdir|chmod) ' || true)"
  [ -n "$LEFT" ] || break
  echo "Pass $try: some files did not arrive whole, sending them again."
done
[ -z "$LEFT" ] || { echo "Some files never arrived whole. The home page was not updated."; exit 1; }
(cd "$SRC" && find . -name index.html -mindepth 2 -printf '%P\n') | sort | while read -r f; do run "put -O \"$(dirname "$f")\" \"$SRC/$f\""  </dev/null; done
run "put \"$SRC/robots.txt\"; put \"$SRC/index.html\""
echo "Upload finished."
