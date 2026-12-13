#!/usr/bin/env bash
# The registry steps of .github/workflows/release.yml: a release tag promotes the image that CI
# tested and published for the tagged commit on main. Nothing is built here.
#
#   release-image.sh resolve   Checks the tag and the commit, finds `$IMAGE:sha-<commit>`, checks
#                              that both architectures were built from that commit and writes
#                              version, commit, digest and reference to $GITHUB_OUTPUT.
#   release-image.sh promote   Gives `$IMAGE@$IMAGE_DIGEST` the tag `$IMAGE_VERSION` with its
#                              digest and attestations preserved, and reads the tag back. Needs a
#                              registry login. A version tag that exists is never moved.
#
# `resolve` runs in a full checkout of the tag (it needs origin/main). RELEASE_VERSION_FILE names
# a JSON file whose `version` the image shows; when set, the tag must equal `v<version>`.
set -euo pipefail

: "${IMAGE:?IMAGE is not set}"
readonly RELEASE='^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(-preview\.[1-9][0-9]*)?$'
readonly MISSING=3

fail() {
  echo "::error::$1" >&2
  exit 1
}

# Prints the digest of a reference's manifest as the registry stores it. Returns $MISSING when
# the registry has no such manifest; any other registry failure ends the script.
manifest_digest() {
  local raw errors
  raw="$(mktemp)"
  errors="$(mktemp)"
  if skopeo inspect --raw "docker://$1" > "$raw" 2> "$errors"; then
    echo "sha256:$(sha256sum < "$raw" | cut -d' ' -f1)"
    rm -f "$raw" "$errors"
    return 0
  fi
  if grep -qiE 'manifest unknown|name unknown|not found' "$errors"; then
    rm -f "$raw" "$errors"
    return "$MISSING"
  fi
  cat "$errors" >&2
  rm -f "$raw" "$errors"
  fail "The registry could not be read for $1."
}

resolve() {
  local tag="${GITHUB_REF_NAME:?GITHUB_REF_NAME is not set}" version commit digest status arch revision shown
  version="${tag#v}"
  [[ "$tag" == v* && "$version" =~ $RELEASE ]] ||
    fail "$tag is not a release tag (vX.Y.Z or vX.Y.Z-preview.N)."

  commit="$(git rev-parse 'HEAD^{commit}')"
  git merge-base --is-ancestor "$commit" origin/main ||
    fail "The tagged commit $commit is not on main."

  if [[ -n "${RELEASE_VERSION_FILE:-}" ]]; then
    shown="$(jq -er .version "$RELEASE_VERSION_FILE")"
    [[ "v$shown" == "$tag" ]] ||
      fail "$RELEASE_VERSION_FILE of the tagged commit says $shown, and its image shows that version. Tag the commit that sets $version."
  fi

  status=0
  digest="$(manifest_digest "$IMAGE:sha-$commit")" || status=$?
  if [[ "$status" -eq "$MISSING" ]]; then
    fail "CI has not published $IMAGE:sha-$commit. Wait for the CI run of this commit on main to publish it, then rerun this job."
  fi
  [[ "$status" -eq 0 ]] || exit "$status"

  for arch in amd64 arm64; do
    revision="$(skopeo inspect --override-os linux --override-arch "$arch" \
      --format '{{ index .Labels "org.opencontainers.image.revision" }}' "docker://$IMAGE@$digest")"
    [[ "$revision" == "$commit" ]] ||
      fail "The $arch image of $IMAGE:sha-$commit was built from ${revision:-an unlabelled revision}, not from the tagged commit."
  done

  {
    echo "version=$version"
    echo "commit=$commit"
    echo "digest=$digest"
    echo "reference=$IMAGE@$digest"
  } >> "${GITHUB_OUTPUT:?GITHUB_OUTPUT is not set}"
  echo "$IMAGE:sha-$commit is $digest, built from the tagged commit for both architectures."
}

promote() {
  local expected="${IMAGE_DIGEST:?IMAGE_DIGEST is not set}" version="${IMAGE_VERSION:?IMAGE_VERSION is not set}"
  local target current status
  [[ "$version" =~ $RELEASE ]] || fail "$version is not a release version."
  [[ "$expected" =~ ^sha256:[0-9a-f]{64}$ ]] || fail "$expected is not an image digest."
  target="$IMAGE:$version"

  status=0
  current="$(manifest_digest "$target")" || status=$?
  if [[ "$status" -eq 0 ]]; then
    if [[ "$current" == "$expected" ]]; then
      echo "$target already is $expected."
      return 0
    fi
    fail "$target already exists with digest $current. Version tags are never moved: release a new version instead."
  fi
  [[ "$status" -eq "$MISSING" ]] || exit "$status"

  skopeo copy --all --preserve-digests "docker://$IMAGE@$expected" "docker://$target"

  status=0
  current="$(manifest_digest "$target")" || status=$?
  [[ "$status" -eq 0 && "$current" == "$expected" ]] ||
    fail "$target has digest ${current:-none} after the copy, not the tested $expected."
  echo "$target is $expected."
}

case "${1:-}" in
  resolve) resolve ;;
  promote) promote ;;
  *)
    echo "usage: $0 resolve|promote" >&2
    exit 64
    ;;
esac
