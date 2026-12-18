#!/usr/bin/env bash
#
# Writes tests/fixtures/legacy/service-setting-types/<tag>.json (feature 015): what upstream's own
# code answers for every case of the parity table next to it (cases.php).
#
#  - data/web/inc/lib/mailcow/ServiceSettings/Types.php of the tag, run by
#    scripts/legacy/harness/service-setting-types.php in the tag's php-fpm image: `normalize`,
#    `choices`, `credentialKeys`, `unknownNames` and `misfits`;
#  - data/Dockerfiles/pm/mailcow_pm/Types.py of the tag, run by
#    scripts/legacy/harness/service-setting-types.py in the tag's acme image: whether mailcow-pm
#    takes each value the PHP code accepts (`pmAccepts`).
#
# tests/Unit/ServiceSettings/SettingTypesParityTest.php compares the API's port
# (App\Services\ServiceSettings\SettingTypes) with the file and names the tag it expects.
#
#   scripts/legacy/generate-service-setting-type-goldens.sh 2026-12a
#
# MAILCOW_REPO is a mailcow-dockerized checkout (default ./source_code). Only tags are accepted.
# PHPFPM_IMAGE and ACME_IMAGE override the images (default: those the tag's docker-compose.yml
# names). Runs on the host with Docker; the containers get no network.

set -euo pipefail

TAG="${1:-}"
if [[ -z "$TAG" ]]; then
    echo "usage: $0 <upstream tag>" >&2
    exit 64
fi

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
MAILCOW_REPO="${MAILCOW_REPO:-$ROOT/source_code}"
TYPES_PHP="data/web/inc/lib/mailcow/ServiceSettings/Types.php"
TYPES_PY="data/Dockerfiles/pm/mailcow_pm/Types.py"
FIXTURES="$ROOT/tests/fixtures/legacy/service-setting-types"
HARNESS="$ROOT/scripts/legacy/harness"

if ! git -C "$MAILCOW_REPO" rev-parse -q --verify "refs/tags/$TAG" >/dev/null; then
    echo "error: '$TAG' is not a tag of $MAILCOW_REPO (branches and commits are refused)" >&2
    exit 65
fi

image() {
    git -C "$MAILCOW_REPO" show "$TAG:docker-compose.yml" | sed -n "s/^ *image: *\(ghcr.io\/mailcow\/$1:[^ ]*\).*/\1/p" | head -1
}
PHP_IMAGE="${PHPFPM_IMAGE:-$(image phpfpm)}"
PM_IMAGE="${ACME_IMAGE:-$(image acme)}"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
mkdir -p "$WORK/php" "$WORK/pm/mailcow_pm"
git -C "$MAILCOW_REPO" show "$TAG:$TYPES_PHP" >"$WORK/php/Types.php"
git -C "$MAILCOW_REPO" show "$TAG:$TYPES_PY" >"$WORK/pm/mailcow_pm/Types.py"
PHP_SHA="$(sha256sum "$WORK/php/Types.php" | cut -d' ' -f1)"
PY_SHA="$(sha256sum "$WORK/pm/mailcow_pm/Types.py" | cut -d' ' -f1)"
chmod -R a+rX "$WORK"

docker run --rm --network none --user 82:82 --entrypoint php \
    -v "$WORK/php:/legacy/php:ro" \
    -v "$HARNESS/service-setting-types.php:/legacy/harness.php:ro" \
    -v "$FIXTURES:/legacy/fixtures:ro" \
    "$PHP_IMAGE" -d error_reporting=0 /legacy/harness.php /legacy/php/Types.php /legacy/fixtures/cases.php >"$WORK/php.json"

# The definitions of the table, for mailcow-pm's check; they hold no value of a case.
docker run --rm --network none --user 82:82 --entrypoint php \
    -v "$FIXTURES:/legacy/fixtures:ro" \
    "$PHP_IMAGE" -r 'echo json_encode(array_map(fn (array $d): object => (object) $d, array_column(require "/legacy/fixtures/cases.php", "definition", "id")), JSON_THROW_ON_ERROR);' >"$WORK/definitions.json"

python3 -I - "$WORK/php.json" "$WORK/definitions.json" "$TAG" "$TYPES_PHP" "$PHP_SHA" "$TYPES_PY" "$PY_SHA" "$PHP_IMAGE" "$PM_IMAGE" >"$WORK/merged.json" <<'PY'
import json
import sys

results, definitions, tag, php_source, php_sha, py_source, py_sha, php_image, pm_image = sys.argv[1:10]
with open(results, encoding='utf-8') as f:
    document = json.load(f)
with open(definitions, encoding='utf-8') as f:
    document['definitions'] = json.load(f)
document['tag'] = tag
document['sources'] = {php_source: php_sha, py_source: py_sha}
document['images'] = {'php': php_image, 'pm': pm_image}
document['generator'] = 'scripts/legacy/generate-service-setting-type-goldens.sh ' + tag + ' (do not edit: regenerate)'
json.dump(document, sys.stdout, ensure_ascii=False)
PY

docker run --rm -i --network none --entrypoint python3 \
    -v "$WORK/pm:/legacy/pm:ro" \
    -v "$HARNESS/service-setting-types.py:/legacy/harness.py:ro" \
    "$PM_IMAGE" -I /legacy/harness.py /legacy/pm <"$WORK/merged.json" >"$WORK/out.json"

mkdir -p "$FIXTURES"
cp "$WORK/out.json" "$FIXTURES/$TAG.json"
echo "Wrote $(python3 -I -c 'import json,sys; print(len(json.load(open(sys.argv[1]))["results"]))' "$FIXTURES/$TAG.json") cases to ${FIXTURES#"$ROOT/"}/$TAG.json"
