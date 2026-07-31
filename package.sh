#!/usr/bin/env bash
# Build a WordPress-installable zip of this plugin.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")" && pwd)"
cd "$ROOT"

PLUGIN_FILE="external-markdown.php"
SLUG="external-markdown"

if [[ ! -f "$PLUGIN_FILE" ]]; then
  echo "error: ${PLUGIN_FILE} not found in ${ROOT}" >&2
  exit 1
fi

VERSION="$(
  sed -nE 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*(.+)$/\1/p' "$PLUGIN_FILE" \
    | head -n1 \
    | tr -d '\r' \
    | sed -E 's/[[:space:]]+$//'
)"

if [[ -z "$VERSION" ]]; then
  echo "error: could not parse Version header from ${PLUGIN_FILE}" >&2
  exit 1
fi

DIST_DIR="${ROOT}/dist"
ZIP_NAME="${SLUG}-${VERSION}.zip"
ZIP_PATH="${DIST_DIR}/${ZIP_NAME}"
STAGE="$(mktemp -d "${TMPDIR:-/tmp}/${SLUG}-package.XXXXXX")"
DEST="${STAGE}/${SLUG}"

cleanup() {
  rm -rf "$STAGE"
}
trap cleanup EXIT

mkdir -p "$DEST" "$DIST_DIR"

cp "$PLUGIN_FILE" "$DEST/"
cp LICENSE "$DEST/"

rm -f "$ZIP_PATH"
(
  cd "$STAGE"
  zip -r "$ZIP_PATH" "$SLUG" >/dev/null
)

echo "Built ${ZIP_PATH}"
unzip -l "$ZIP_PATH"
