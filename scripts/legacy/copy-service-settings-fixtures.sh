#!/usr/bin/env bash
#
# Copies the mailcow files that feature 015 reads or that describe what the acme container
# publishes, from an upstream mailcow-dockerized tag, unmodified, into the test fixtures, with a
# SOURCE file per directory naming the tag and the SHA-256 of each file:
#
#   tests/fixtures/service-settings/mailcow-pm.json   data/Dockerfiles/acme/mailcow-pm.json
#   tests/fixtures/service-settings/dns-apis.json     data/conf/acme/dns-apis.json
#   tests/fixtures/mailcow-inc/lib/mailcow/ServiceSettings/AcmeProviders/*.json
#                                                     data/web/inc/lib/mailcow/ServiceSettings/AcmeProviders/*.json
#
# The tests build the description the container publishes (Redis `PM_SERVICES`) from the manifest
# and the DNS API list as mailcow-pm does (Tests\Support\ServiceSettings\ServiceSettingsFixtures).
#
#   scripts/legacy/copy-service-settings-fixtures.sh 2026-12a
#
# MAILCOW_REPO is a mailcow-dockerized checkout (default ./source_code). Only tags are accepted.

set -euo pipefail

TAG="${1:-}"
if [[ -z "$TAG" ]]; then
    echo "usage: $0 <upstream tag>" >&2
    exit 64
fi

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
MAILCOW_REPO="${MAILCOW_REPO:-$ROOT/source_code}"

if ! git -C "$MAILCOW_REPO" rev-parse -q --verify "refs/tags/$TAG" >/dev/null; then
    echo "error: '$TAG' is not a tag of $MAILCOW_REPO (branches and commits are refused)" >&2
    exit 65
fi

# copy <output directory> <path in the tag>...: copies the files and writes SOURCE anew.
copy() {
    local out="$ROOT/$1"
    shift
    mkdir -p "$out"
    {
        echo "Files of mailcow-dockerized, copied unmodified from tag $TAG"
        echo "by scripts/legacy/copy-service-settings-fixtures.sh $TAG. Do not edit: regenerate instead."
        echo "mailcow-dockerized is distributed under the GNU General Public License, version 3."
        echo
        echo "SHA-256 of each file:"
    } >"$out/SOURCE"

    local path name
    for path in "$@"; do
        name="$(basename "$path")"
        git -C "$MAILCOW_REPO" show "$TAG:$path" >"$out/$name"
        echo "$(sha256sum "$out/$name" | cut -d' ' -f1)  $name  ($path)" >>"$out/SOURCE"
    done
}

PROVIDERS="data/web/inc/lib/mailcow/ServiceSettings/AcmeProviders"
mapfile -t provider_files < <(git -C "$MAILCOW_REPO" ls-tree --name-only "$TAG" "$PROVIDERS/" | grep '\.json$')

copy tests/fixtures/service-settings data/Dockerfiles/acme/mailcow-pm.json data/conf/acme/dns-apis.json
copy tests/fixtures/mailcow-inc/lib/mailcow/ServiceSettings/AcmeProviders "${provider_files[@]}"

echo "Copied the service settings fixtures of $TAG"
