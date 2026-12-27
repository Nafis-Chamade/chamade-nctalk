#!/bin/bash
# Publish chamade-nctalk from the Maquisard addon source.
#
# Without option, nothing leaves this machine:
#   1. Sync from the Maquisard source → Chamade branding + cleanup
#   2. Validate (branding leaks, dead code, private URLs, missing classes)
#   3. Commit, build the App Store archive from that commit outside the repo,
#      sign it and verify the signature against the App Store certificate
# With --push, once that archive has been tried on a real Nextcloud:
#   4. Build it again, refuse any difference, tag vX.Y.Z and push the public
#      mirror (GitHub)
#
# Hosting the archive at its download URL and submitting the release on
# apps.nextcloud.com stay manual (the script prints both steps).
#
# Usage:
#   ./publish.sh [--dry-run | --push]
#
# Environment:
#   NCTALK_SOURCE       addon source (default: Maquisard main checkout). Point it
#                       at the release worktree whose addon the prod gateway
#                       actually serves, e.g.
#                       /srv/apps/chamade-maquisard-nctalk-release/services/nextcloudtalk
#   NCTALK_DIST         output directory for the archive and its signature
#                       (default: ~/chamade-nctalk-dist)
#   NCTALK_CERT_DIR     directory holding chamade_talk.key / chamade_talk.crt
#                       (default: /srv/apps/chamade/legacy/addons/nctalk/certs)
#
# Prerequisites:
#   - SSH key ~/.ssh/github_nctalk (GitHub deploy key of the public mirror)

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
MQSR_SRC="${NCTALK_SOURCE:-/srv/apps/chamade-maquisard/services/nextcloudtalk}"
DIST_DIR="${NCTALK_DIST:-$HOME/chamade-nctalk-dist}"
CERT_DIR="${NCTALK_CERT_DIR:-/srv/apps/chamade/legacy/addons/nctalk/certs}"
DRY_RUN=false
PUSH=false
case "${1:-}" in
    "") ;;
    --dry-run) DRY_RUN=true ;;
    --push) PUSH=true ;;
    *) echo "usage: ./publish.sh [--dry-run | --push]"; exit 2 ;;
esac

if [[ ! -d "$MQSR_SRC" ]]; then
    echo "ERROR: Maquisard source not found at $MQSR_SRC"
    exit 1
fi

# ── Step 1: Get version from maquisard source ──
MQSR_VERSION=$(grep -oP '<version>\K[^<]+' "$MQSR_SRC/appinfo/info.xml")
CURRENT_VERSION=$(grep -oP '<version>\K[^<]+' "$SCRIPT_DIR/appinfo/info.xml")
echo "=== chamade-nctalk publish ==="
echo "Source: $MQSR_VERSION  Current: $CURRENT_VERSION"

# ── Step 2: Copy and rebrand files ──
rebrand() {
    sed \
        -e 's/MaquisardTalk/ChamadeTalk/g' \
        -e 's/maquisard_talk/chamade_talk/g' \
        -e 's/maquisard-/chamade-/g' \
        -e 's/Maquisard/Chamade/g' \
        "$1" > "$2"
    # `maquisard-` covers both the app-id-style slug (maquisard-talk) and
    # the CSS class prefix convention (maquisard-note, maquisard-field, …)
    # used in templates/settings.php and similar files. Mirrors the rule
    # in build-appstore.sh.
    #
    # The sed above renames X-Maquisard-* headers too, but they use string
    # concatenation ('X-Maquis' . 'ard-') which survives the replacement.
}

echo "Syncing from maquisard..."

# Files copied with branding only (no Chamade-specific content changes).
#
# As of v2.5.0 the admin surface converged between maquisard and
# chamade: both use the inverse OAuth flow with a diagnostic-only
# settings page, so settings.php / routes.php / AdminSettings /
# SettingsController / js/settings.js / ConnectController are now
# rebrand-identical and can be auto-synced. Before 2.5.0 these
# files had to be maintained locally because chamade-nctalk stored
# callback_url in admin config while the maquisard source did not.
REBRAND_FILES=(
    "lib/AppInfo/Application.php"
    "lib/Controller/AuthorizeController.php"
    "lib/Controller/BotUserController.php"
    "lib/Controller/ConfigController.php"
    "lib/Controller/ConnectController.php"
    "lib/Controller/E2eeAdminController.php"
    "lib/Controller/MessageController.php"
    "lib/Controller/SettingsController.php"
    "lib/Listener/AttendeesListener.php"
    "lib/Listener/CallStateListener.php"
    "lib/Service/BackendWebhookClient.php"
    "lib/Service/BotService.php"
    "lib/Service/E2eeService.php"
    "lib/Service/TalkApiService.php"
    "lib/Traits/Gateway.php"
    "lib/Traits/HmacVerification.php"
    "lib/Migration/InstallStep.php"
    "lib/Migration/UninstallStep.php"
    "lib/Migration/UpdateStep.php"
    "lib/Settings/AdminSettings.php"
    "templates/settings.php"
    "appinfo/routes.php"
    "js/settings.js"
)
# NOT copied from maquisard (maintained locally in this repo):
#   templates/authorize.php  — l10n keys differ from maquisard version
#   l10n/*.json              — Chamade-specific strings
#   appinfo/info.xml         — Chamade description/URLs (marketing copy, MCP
#                              pitch, platforms list, early-access mention).
#                              Only <version> is synced from maquisard below.
#                              When the addon identity evolves (name, summary,
#                              categories, major feature add), align BY HAND
#                              between this repo and maquisard's info.xml.
#   CHANGELOG.md

for f in "${REBRAND_FILES[@]}"; do
    if [[ -f "$MQSR_SRC/$f" ]]; then
        mkdir -p "$SCRIPT_DIR/$(dirname "$f")"
        rebrand "$MQSR_SRC/$f" "$SCRIPT_DIR/$f"
    else
        echo "  WARNING: $f not found in source"
    fi
done

# Binary files
cp "$MQSR_SRC/img/app.png" "$SCRIPT_DIR/img/app.png" 2>/dev/null || true

# Application.php: strip the comment line that references the private
# maquisard source tree ("... paired with `/srv/apps/maquisard-...").
# The information is useful for maquisard devs but leaks a private path
# in the public repo and makes the branding validator fail.
sed -i '/paired with the .hamade-side/,/inline constants in nctalk_probe.py/c\     * Used by ChatListener to detect an incoming event-dispatch probe\n     * (posted by the backend into a dedicated solo-bot room). The bracketed\n     * brand placeholder is filled in at match time. Any change to the nonce\n     * character set, length bounds, or surrounding literal must be mirrored\n     * on the Python side in the backend or probe round-trips break silently.' \
    "$SCRIPT_DIR/lib/AppInfo/Application.php"

# ── Step 3: Patch files that need Chamade-specific modifications ──
# ChatListener: rebrand + remove BridgeService
TMP=$(mktemp)
rebrand "$MQSR_SRC/lib/Listener/ChatListener.php" "$TMP"
sed -i '/use OCA\\ChamadeTalk\\Service\\BridgeService;/d' "$TMP"
sed -i '/private BridgeService \$bridgeService,/d' "$TMP"
sed -i '/Check for \/bridge commands/,/^        }/d' "$TMP"
sed -i 's/Handles \/bridge commands locally (via BridgeService)/Handles \/activate and \/deactivate commands (room authorization)/' "$TMP"
sed -i 's/2\. Handles \/activate/1. Handles \/activate/' "$TMP"
sed -i 's/3\. Forwards/2. Forwards/' "$TMP"
cp "$TMP" "$SCRIPT_DIR/lib/Listener/ChatListener.php"
rm "$TMP"

# ── Step 4: Remove Escouade-only files ──
for f in lib/Controller/PairController.php lib/Controller/BridgeController.php \
         lib/Service/BridgeService.php lib/Service/ProvisionService.php \
         lib/Listener/UserCreatedListener.php; do
    [[ -f "$SCRIPT_DIR/$f" ]] && rm "$SCRIPT_DIR/$f" && echo "  Removed $f"
done

# ── Step 5: Sync version ──
if [[ "$CURRENT_VERSION" != "$MQSR_VERSION" ]]; then
    echo "Version bump: $CURRENT_VERSION → $MQSR_VERSION"
    sed -i "s|<version>$CURRENT_VERSION</version>|<version>$MQSR_VERSION</version>|" "$SCRIPT_DIR/appinfo/info.xml"
fi

# ── Step 6: Validate ──
ERRORS=0
LEAKS=$(grep -rn "maquisard\|Maquisard" "$SCRIPT_DIR" \
    --include="*.php" --include="*.xml" --include="*.js" --include="*.json" --include="*.md" \
    | grep -v "X-Maquis" | grep -v "publish.sh" | grep -v ".git/" || true)
[[ -n "$LEAKS" ]] && echo "ERROR: Maquisard branding: $LEAKS" && ERRORS=$((ERRORS + 1))

DEAD=$(grep -rn "PairController\|BridgeController\|BridgeService\|ProvisionService\|UserCreatedListener" \
    "$SCRIPT_DIR" --include="*.php" --include="*.xml" | grep -v "publish.sh" | grep -v ".git/" || true)
[[ -n "$DEAD" ]] && echo "ERROR: Dead code: $DEAD" && ERRORS=$((ERRORS + 1))

PRIVATE=$(grep -rnE "codeberg.org/skilpa/(maquisard|chamade)|github.com/Nafis-Chamade/(maquisard|chamade)([^-]|$)" "$SCRIPT_DIR" \
    --include="*.php" --include="*.xml" --include="*.json" | grep -v "publish.sh" | grep -v ".git/" || true)
[[ -n "$PRIVATE" ]] && echo "ERROR: Private URLs: $PRIVATE" && ERRORS=$((ERRORS + 1))

# Every OCA\ChamadeTalk class referenced by the package must ship in it
# (3.0.0–3.0.2 went out without E2eeService, E2eeAdminController and
# MessageController), and every route must have its controller.
MISSING=$(cd "$SCRIPT_DIR" && python3 -I - <<'PY'
import glob, os, re
refs = set()
for f in glob.glob('lib/**/*.php', recursive=True) + glob.glob('templates/*.php') + ['appinfo/routes.php', 'appinfo/info.xml']:
    src = open(f).read()
    refs |= set(re.findall(r'OCA\\ChamadeTalk\\((?:[A-Za-z0-9]+\\)*[A-Z][A-Za-z0-9]*)\b', src))
    for name in re.findall(r"'name'\s*=>\s*'([A-Za-z0-9_]+)#", src):
        refs.add('Controller\\' + name[0].upper() + name[1:] + 'Controller')
for ref in sorted(refs):
    path = 'lib/' + ref.replace('\\', '/')
    if not os.path.isfile(path + '.php') and not os.path.isdir(path):
        print(ref)
PY
)
[[ -n "$MISSING" ]] && echo "ERROR: Classes referenced but not packaged: $MISSING" && ERRORS=$((ERRORS + 1))

# A repair step that info.xml (kept by hand) does not name would never run, without any error.
for f in "$SCRIPT_DIR"/lib/Migration/*.php; do
    step=$(basename "$f" .php)
    grep -q "<step>OCA\\\\ChamadeTalk\\\\Migration\\\\$step</step>" "$SCRIPT_DIR/appinfo/info.xml" \
        || { echo "ERROR: info.xml does not run $step"; ERRORS=$((ERRORS + 1)); }
done

if [[ $ERRORS -gt 0 ]]; then
    echo "FAILED: $ERRORS validation error(s)."
    exit 1
fi
echo "Validation OK ✓"

# ── Step 7: Check for changes ──
cd "$SCRIPT_DIR"
if git diff --quiet HEAD 2>/dev/null; then
    echo "No changes in addon source."
fi

if $DRY_RUN; then
    git diff --stat 2>/dev/null || true
    echo "(dry-run — stopping here)"
    exit 0
fi

# ── Step 8: Commit ──
if [[ -n "$(git status --porcelain)" ]]; then
    git add -A
    git -c user.name="Skilpa" -c user.email="contact@nafis.io" \
        commit -m "Update chamade_talk to v${MQSR_VERSION}" -m "Synced from the Maquisard addon source."
fi
TAG="v${MQSR_VERSION}"
TARBALL="$DIST_DIR/chamade_talk-${MQSR_VERSION}.tar.gz"
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

# ── Step 9: Build the App Store archive from the commit ──
# The NC App Store validator requires exactly one top-level directory inside the archive: the app id.
# The same commit always gives the same bytes, so `--push` can prove that it publishes what was tried.
git archive --format=tar --prefix=chamade_talk/ HEAD -- . ':!publish.sh' | gzip -n > "$WORK/built.tar.gz"
if [[ -e "$TARBALL" ]]; then
    cmp "$WORK/built.tar.gz" "$TARBALL" || { echo "ERROR: $TARBALL is not this commit; a published version is never rebuilt"; exit 1; }
else
    mkdir -p "$DIST_DIR"
    cp "$WORK/built.tar.gz" "$TARBALL"
    openssl dgst -sha512 -sign "$CERT_DIR/chamade_talk.key" "$TARBALL" | openssl base64 -A > "$TARBALL.sig"
fi
openssl base64 -d -A -in "$TARBALL.sig" > "$WORK/sig.bin"
openssl x509 -pubkey -noout -in "$CERT_DIR/chamade_talk.crt" > "$WORK/pub.pem"
openssl dgst -sha512 -verify "$WORK/pub.pem" -signature "$WORK/sig.bin" "$TARBALL"
echo "  Commit:    $(git rev-parse HEAD)"
echo "  Archive:   $TARBALL (sha256 $(sha256sum "$TARBALL" | cut -d' ' -f1))"
echo "  Signature: $TARBALL.sig"

if ! $PUSH; then
    echo "Nothing published. Try this archive on a Nextcloud, then run:"
    echo "  NCTALK_SOURCE=$MQSR_SRC ./publish.sh --push"
    exit 0
fi

# ── Step 10: Tag + push the public mirror ──
if git rev-parse -q --verify "refs/tags/$TAG" >/dev/null; then
    [[ "$(git rev-list -n1 "$TAG")" == "$(git rev-parse HEAD)" ]] \
        || { echo "ERROR: tag $TAG already exists on another commit — bump the version"; exit 1; }
else
    git -c user.name="Skilpa" -c user.email="contact@nafis.io" \
        tag -a "$TAG" -m "chamade_talk $TAG"
fi
GIT_SSH_COMMAND="ssh -i ~/.ssh/github_nctalk -o IdentitiesOnly=yes" git push origin HEAD "$TAG"
echo "Pushed main + $TAG: https://github.com/Nafis-Chamade/chamade-nctalk/tree/$TAG"
echo ""
echo "Manual steps:"
echo "  1. Host the archive at its public download URL, byte for byte (never overwrite a published URL)."
echo "  2. Submit at https://apps.nextcloud.com/developer/apps/releases/new with that URL and the signature."
