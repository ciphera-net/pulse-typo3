#!/usr/bin/env bash
# Install a real TYPO3, install this extension into it, and read the tag out of
# the served HTML.
#
# 🔴 This is the check that matters. Every surface in this family has emitted a
# different byte-string from the same intent, and no amount of reading the
# source tells you which one you got:
#
#   Drupal      'defer' => TRUE   -> <script defer ...>
#   Joomla      'defer' => true   -> <script ... defer ...>   (+ wanted to append ?mediaVersion)
#   Docusaurus  {defer: true}     -> <script ... defer="defer" ...>  (its HTML minifier rewrote it)
#   TYPO3       'defer' => 'defer'-> <script defer="defer" ...>
#
# TYPO3's GeneralUtility::implodeAttributes() has NO bare-attribute path — every
# attribute is emitted as name="value" — so a boolean true would have rendered
# defer="1". That is valid HTML and would never have been reported.
#
#   ./scripts/verify.sh 14
#   ./scripts/verify.sh 13
#
# Needs php (8.2+), composer and node. Uses SQLite, so no database server is
# required. Exits non-zero if any case does not match.
#
# Since 1.2.0 it also checks the "Self-hosted server" setting: empty gives the
# same tag byte for byte, set gives <server>/script.js with data-api, a stored
# value that is not an https origin gives no tag, and the settings field is
# what TYPO3's own Settings module renders (scripts/config-form.php), with a
# pattern node compiles the way a browser does.

set -uo pipefail

MAJOR="${1:-14}"
EXT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WORK="${TYPO3_WORK:-${TMPDIR:-/tmp}/pulse-typo3-verify}"
APP="$WORK/v$MAJOR"
HTTP_PORT="${HTTP_PORT:-18100}"

for tool in php composer curl node; do
  command -v "$tool" >/dev/null || { echo "REFUSING: $tool is not on PATH"; exit 1; }
done

mkdir -p "$WORK"

if [ ! -f "$APP/config/system/settings.php" ]; then
  echo "==> creating a TYPO3 v$MAJOR app in $APP (first run, a few minutes)"
  rm -rf "$APP"
  composer create-project "typo3/cms-base-distribution:^$MAJOR" "$APP" --no-interaction --quiet || {
    echo "REFUSING: could not create the TYPO3 $MAJOR base distribution"; exit 1; }
  # ⚠️ The driver is `sqlite`, not `pdo_sqlite`. The setup command rejects the
  # Doctrine name with "The connection type pdo_sqlite does not exist".
  # Generated password: nobody logs into this throwaway, but a literal one in a
  # public repository is a thing somebody eventually reuses.
  ADMIN_PASS="fixture-$(LC_ALL=C tr -dc 'A-Za-z0-9' </dev/urandom | head -c 24)"
  ( cd "$APP" && php vendor/bin/typo3 setup \
      --driver=sqlite --dbname=t3fixture \
      --admin-username=admin --admin-user-password="$ADMIN_PASS" \
      --admin-email=admin@example.com \
      --project-name="Pulse Fixture" \
      --create-site="http://127.0.0.1:$HTTP_PORT/" \
      --server-type=other --no-interaction --force ) | tail -1
fi

echo "==> installing the extension"
rm -rf "$APP/packages/pulse_analytics"
mkdir -p "$APP/packages"
cp -R "$EXT_DIR" "$APP/packages/pulse_analytics"
rm -rf "$APP/packages/pulse_analytics/.git"
( cd "$APP" \
  && composer config repositories.pulse path 'packages/pulse_analytics' --no-interaction \
  && composer require ciphera/pulse-analytics:@dev --no-interaction --quiet \
  && php vendor/bin/typo3 extension:setup >/dev/null 2>&1 )

cd "$APP"
php -S "127.0.0.1:$HTTP_PORT" -t public > "$WORK/php-$MAJOR.log" 2>&1 &
SERVER=$!
trap 'kill $SERVER 2>/dev/null' EXIT
for _ in $(seq 1 30); do
  curl -sf -o /dev/null "http://127.0.0.1:$HTTP_PORT/" && break
  sleep 0.5
done

FAILURES=0
CORE='https://js\.ciphera\.net/script\.js'

# 🔴 THE FLUSH MUST BE INSIDE THE RETRY LOOP, and getting that wrong produced a
# test that was reliably one step behind itself.
#
# `config/system/settings.php` is a PHP file that TYPO3 `require`s, so the web
# server's opcache holds it for up to `opcache.revalidate_freq` seconds (2 by
# default). Write the config, flush, request immediately, and the page renders
# with the PREVIOUS config — and then TYPO3 caches that page. Retrying the
# request alone can never recover: retry 1 renders stale and writes the page
# cache, retries 2..N are served that same stale entry. Every case saw the
# previous case's tag, consistently, in five runs across both branches.
#
# Flushing on every attempt makes each retry a fresh render, so the loop rides
# out the opcache window instead of freezing the first wrong answer.
#
# The page cache is deliberately left ON rather than nulled out in the fixture:
# a cached page is where an analytics tag most easily goes wrong, so it is worth
# exercising rather than configuring away.
#
# $1 label, $2 domain, $3 api, $4 must-match ERE, $5 must-NOT-match ERE, $6 any value = also store the retired companion key,
# $7 the self-hosted server (when given, even empty, the key is stored; when absent it is left out, as before 1.2.0)
check() {
  php "$EXT_DIR/scripts/set-config.php" config/system/settings.php "$2" "$3" ${7+"--server=$7"} ${6:+--stale}
  local tags
  for _ in $(seq 1 20); do
    php vendor/bin/typo3 cache:flush >/dev/null 2>&1
    # analytics.example.com is the self-hosted server the cases below use: its
    # tag names no ciphera host at all.
    tags=$(curl -s "http://127.0.0.1:$HTTP_PORT/" \
      | grep -oE '<script[^>]*(ciphera|analytics\.example)[^>]*></script>' | tr '\n' ' ')
    printf '%s' "$tags" | grep -qE "$4" && break
    sleep 0.5
  done
  if printf '%s' "$tags" | grep -qE "$4"; then
    echo "    ✅ $1"
  else
    echo "    ❌ $1"
    echo "       expected to match: $4"
    echo "       got: ${tags:-<nothing>}"
    FAILURES=$((FAILURES + 1))
  fi
  if [ -n "${5:-}" ] && printf '%s' "$tags" | grep -qE "$5"; then
    echo "    ❌ $1 — unexpectedly present: $5"
    echo "       got: $tags"
    FAILURES=$((FAILURES + 1))
  fi
}

echo "==> checking the served HTML"

# 🔴 `script\.js\?` as the must-NOT-match is the assertion that TYPO3 leaves our
# CDN url alone. Joomla did not — it appended ?mediaVersion — so this is checked
# rather than assumed. Do not relax it.
check "domain only, and no query appended to the CDN url" \
  "example.com" "" \
  "<script defer=\"defer\" data-domain=\"example\.com\" src=\"$CORE\"></script>" \
  "script\.js\?"

# A stale `companion` value is stored on purpose (last argument): it must be
# ignored, so the page carries one tag and no flag attribute.
check "domain + api: one tag, a stale companion value ignored, no flag attributes" \
  "chosen.dev" "https://proxy.example.com/" \
  "^<script defer=\"defer\" data-domain=\"chosen\.dev\" data-api=\"https://proxy\.example\.com\" src=\"$CORE\"></script> \$" \
  "interactions|data-no-|data-ignore-" stale

check "no domain configured means auto-detect, not an empty attribute" \
  "" "" \
  "^<script defer=\"defer\" src=\"$CORE\"></script> \$" \
  "data-domain"

check "an invalid domain is dropped, never injected" \
  'bad" onload="x' "" \
  "^<script defer=\"defer\" src=\"$CORE\"></script> \$" \
  "onload"

# ── The self-hosted server (Pulse Community Edition) ────────────────────────
# 🔴 Empty must leave the tag byte for byte as it was: the same tag as a
# configuration with no server key at all (the first case above).
check "an empty self-hosted server leaves the tag byte for byte as before" \
  "example.com" "" \
  "^<script defer=\"defer\" data-domain=\"example\.com\" src=\"$CORE\"></script> \$" \
  "script\.js\?|analytics\.example" "" ""

# Stored with a trailing slash on purpose: the tag must not carry it.
SERVER_RE='https://analytics\.example\.com'
check "a self-hosted server serves the script and receives the events" \
  "example.com" "" \
  "^<script defer=\"defer\" data-domain=\"example\.com\" data-api=\"$SERVER_RE\" src=\"$SERVER_RE/script\.js\"></script> \$" \
  "script\.js\?|js\.ciphera\.net" "" "https://analytics.example.com/"

check "with a server set, the server receives the events, not the custom API origin" \
  "chosen.dev" "https://proxy.example.com" \
  "^<script defer=\"defer\" data-domain=\"chosen\.dev\" data-api=\"$SERVER_RE:8443\" src=\"$SERVER_RE:8443/script\.js\"></script> \$" \
  "proxy|js\.ciphera\.net" "" "https://analytics.example.com:8443"

# A stored value that is not an https origin (written past the settings field,
# as here) adds no tag at all, rather than sending the visits to Pulse Cloud.
# The control is that the page still renders.
php "$EXT_DIR/scripts/set-config.php" config/system/settings.php "example.com" "" "--server=http://analytics.example.com"
PAGE=""
for _ in $(seq 1 20); do
  php vendor/bin/typo3 cache:flush >/dev/null 2>&1
  PAGE=$(curl -s "http://127.0.0.1:$HTTP_PORT/")
  printf '%s' "$PAGE" | grep -qE 'ciphera|analytics\.example' || break
  sleep 0.5
done
PAGE_HITS=$(printf '%s' "$PAGE" | grep -cE 'ciphera|analytics\.example' || true)
if [ "$PAGE_HITS" -eq 0 ] && printf '%s' "$PAGE" | grep -q '</head>'; then
  echo "    ✅ a stored server that is not an https origin adds no tag"
else
  echo "    ❌ a stored server that is not an https origin still left $PAGE_HITS reference(s), or the page did not render"
  FAILURES=$((FAILURES + 1))
fi

# 🔴 The backend uses the same PageRenderer and the same AssetRenderer as the
# frontend, so without the ApplicationType guard the tracker would be injected
# into the TYPO3 backend. 
php "$EXT_DIR/scripts/set-config.php" config/system/settings.php "example.com" ""
# Flush on every attempt, for the opcache reason above.
for _ in $(seq 1 20); do
  php vendor/bin/typo3 cache:flush >/dev/null 2>&1
  curl -s "http://127.0.0.1:$HTTP_PORT/" | grep -q 'js.ciphera.net' && break
  sleep 0.5
done
BE_HITS=$(curl -s "http://127.0.0.1:$HTTP_PORT/typo3/" | grep -c 'ciphera')
FE_HITS=$(curl -s "http://127.0.0.1:$HTTP_PORT/" | grep -c 'js.ciphera.net')
if [ "$BE_HITS" -eq 0 ] && [ "$FE_HITS" -gt 0 ]; then
  echo "    ✅ the TYPO3 backend carries no tag, while the frontend still does"
else
  echo "    ❌ backend references: $BE_HITS (want 0); frontend references: $FE_HITS (want >0)"
  FAILURES=$((FAILURES + 1))
fi

# ── The settings field, as the Settings module renders it ───────────────────
# TYPO3 runs no check of its own when Extension Configuration is saved, so the
# field refuses a wrong address in the browser: a `pattern` plus the message
# as its `title`. scripts/config-form.php runs TYPO3's own template parser,
# which calls Configuration\ServerField; node then compiles the pattern the
# way a browser does (`^(?:pattern)$`, the `v` flag, and `u` for older ones).
echo "==> checking the settings field"
php "$EXT_DIR/scripts/set-config.php" config/system/settings.php "example.com" "" "--server=https://analytics.example.com"
FIELD_JSON=$(php "$EXT_DIR/scripts/config-form.php" "$APP" 2>&1)
FIELD_OK=$(printf '%s' "$FIELD_JSON" | php -r '
  $f = json_decode(stream_get_contents(STDIN), true);
  $help = "Leave this empty to use Pulse Cloud. If you run Pulse Community Edition, enter your server'"'"'s address, such as https://analytics.example.com.";
  $message = "Enter an https address such as https://analytics.example.com. Only a port may follow the host name.";
  $html = (string)($f["html"] ?? "");
  $ok = ($f["type"] ?? "") === "user"
    && ($f["label"] ?? "") === "Self-hosted server"
    && ($f["description"] ?? "") === $help
    && str_contains($html, "id=\"em-pulse_analytics-server\"")
    && str_contains($html, "name=\"server\"")
    && str_contains($html, "value=\"https://analytics.example.com\"")
    && str_contains($html, "title=\"" . $message . "\"");
  echo $ok ? "yes" : "no";')
if [ "$FIELD_OK" = "yes" ]; then
  echo "    ✅ the Settings module renders the field with its label, help, stored value and message"
else
  echo "    ❌ the settings field is not what the Settings module should render"
  echo "       got: $FIELD_JSON"
  FAILURES=$((FAILURES + 1))
fi

PATTERN=$(printf '%s' "$FIELD_JSON" | php -r '
  $f = json_decode(stream_get_contents(STDIN), true);
  echo preg_match("/pattern=\"([^\"]*)\"/", (string)($f["html"] ?? ""), $m) ? html_entity_decode($m[1], ENT_QUOTES) : "";')
PATTERN_RESULT=$(node -e '
  const pattern = process.argv[1];
  const accept = ["https://analytics.example.com", "https://analytics.example.com/", "HTTPS://Analytics.Example.com:8443/", "https://192.168.1.10"];
  const refuse = ["http://analytics.example.com", "analytics.example.com", "https://analytics.example.com/pulse",
    "https://analytics.example.com?a=1", "https://analytics.example.com#top", "https://user@analytics.example.com"];
  const wrong = [];
  for (const flag of ["v", "u"]) {
    let re;
    try { re = new RegExp("^(?:" + pattern + ")$", flag); } catch (e) { wrong.push(flag + ": does not compile"); continue; }
    for (const v of accept) if (!re.test(v)) wrong.push(flag + ": refuses " + v);
    for (const v of refuse) if (re.test(v)) wrong.push(flag + ": accepts " + v);
  }
  console.log(pattern === "" ? "no pattern" : (wrong.length ? wrong.join("; ") : "ok"));
' "$PATTERN")
if [ "$PATTERN_RESULT" = "ok" ]; then
  echo "    ✅ the browser refuses http, a bare host, a path, a query, a fragment and a user name, and takes an origin"
else
  echo "    ❌ the field's pattern does not behave: $PATTERN_RESULT"
  FAILURES=$((FAILURES + 1))
fi

echo
if [ "$FAILURES" -eq 0 ]; then
  echo "TYPO3 v$MAJOR: ALL CHECKS PASSED"
else
  echo "TYPO3 v$MAJOR: $FAILURES FAILURE(S)"
fi
exit "$FAILURES"
