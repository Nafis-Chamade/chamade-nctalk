#!/bin/bash
# Publish chamade-nctalk from the Maquisard addon source.
#
# Without option, nothing leaves this machine:
#   1. Take the addon folders from the Maquisard source, under the Chamade name
#   2. Validate (branding leaks, private URLs, missing classes, changelog)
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

# ── Step 2: Take the addon as the source holds it ──
# Whole folders: a file the source gains or loses is gained or lost here. Only README.md, CHANGELOG.md, the
# screenshot and this script are kept by hand in this repository.
echo "Syncing from maquisard..."
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
mkdir "$WORK/addon"
for part in appinfo lib templates l10n js; do
    [[ ! -d "$MQSR_SRC/$part" ]] || cp -r "$MQSR_SRC/$part" "$WORK/addon/"
done
bash "$MQSR_SRC/brand.sh" "$WORK/addon" chamade
for part in appinfo lib templates l10n js; do
    mkdir -p "$WORK/addon/$part" "$SCRIPT_DIR/$part"
    rsync -rc --delete "$WORK/addon/$part/" "$SCRIPT_DIR/$part/"
    rmdir --ignore-fail-on-non-empty "$SCRIPT_DIR/$part"
done
cp "$MQSR_SRC/img/app.png" "$SCRIPT_DIR/img/app.png"

# ── Step 3: Validate ──
ERRORS=0
LEAKS=$(grep -rn "maquisard\|Maquisard" "$SCRIPT_DIR" \
    --include="*.php" --include="*.xml" --include="*.js" --include="*.json" --include="*.md" \
    | grep -v "X-Maquisard-" | grep -v "publish.sh" | grep -v ".git/" || true)
[[ -n "$LEAKS" ]] && echo "ERROR: Maquisard branding: $LEAKS" && ERRORS=$((ERRORS + 1))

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

# A repair step that info.xml does not name would never run, without any error.
for f in "$SCRIPT_DIR"/lib/Migration/*.php; do
    step=$(basename "$f" .php)
    grep -q "<step>OCA\\\\ChamadeTalk\\\\Migration\\\\$step</step>" "$SCRIPT_DIR/appinfo/info.xml" \
        || { echo "ERROR: info.xml does not run $step"; ERRORS=$((ERRORS + 1)); }
done

grep -q "<screenshot" "$SCRIPT_DIR/appinfo/info.xml" \
    || { echo "ERROR: info.xml names no picture for the App Store"; ERRORS=$((ERRORS + 1)); }

grep -q "^## \[$MQSR_VERSION\]" "$SCRIPT_DIR/CHANGELOG.md" \
    || { echo "ERROR: CHANGELOG.md says nothing of $MQSR_VERSION"; ERRORS=$((ERRORS + 1)); }

if [[ $ERRORS -gt 0 ]]; then
    echo "FAILED: $ERRORS validation error(s)."
    exit 1
fi
echo "Validation OK ✓"

# ── Step 4: Check for changes ──
cd "$SCRIPT_DIR"
if git diff --quiet HEAD 2>/dev/null; then
    echo "No changes in addon source."
fi

if $DRY_RUN; then
    git diff --stat 2>/dev/null || true
    echo "(dry-run — stopping here)"
    exit 0
fi

# ── Step 5: Commit ──
if [[ -n "$(git status --porcelain)" ]]; then
    git add -A
    git -c user.name="Nafis" -c user.email="contact@chamade.io" \
        commit -m "Update chamade_talk to v${MQSR_VERSION}" -m "Synced from the Maquisard addon source."
fi
TAG="v${MQSR_VERSION}"
TARBALL="$DIST_DIR/chamade_talk-${MQSR_VERSION}.tar.gz"

# ── Step 6: Build the App Store archive from the commit ──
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

# ── Step 7: Tag + push the public mirror ──
if git rev-parse -q --verify "refs/tags/$TAG" >/dev/null; then
    [[ "$(git rev-list -n1 "$TAG")" == "$(git rev-parse HEAD)" ]] \
        || { echo "ERROR: tag $TAG already exists on another commit — bump the version"; exit 1; }
else
    git -c user.name="Nafis" -c user.email="contact@chamade.io" \
        tag -a "$TAG" -m "chamade_talk $TAG"
fi
GIT_SSH_COMMAND="ssh -i ~/.ssh/github_nctalk -o IdentitiesOnly=yes" git push origin HEAD "$TAG"
echo "Pushed main + $TAG: https://github.com/Nafis-Chamade/chamade-nctalk/tree/$TAG"
echo ""
echo "Manual steps:"
echo "  1. Host the archive at its public download URL, byte for byte (never overwrite a published URL)."
echo "  2. Submit at https://apps.nextcloud.com/developer/apps/releases/new with that URL and the signature."
