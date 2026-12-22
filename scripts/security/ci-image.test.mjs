import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { runInNewContext } from 'node:vm'

const workflow = readFileSync(new URL('../../.github/workflows/ci.yml', import.meta.url), 'utf8')
const release = readFileSync(new URL('../../.github/workflows/release.yml', import.meta.url), 'utf8')
const script = readFileSync(new URL('../ci/release-image.sh', import.meta.url), 'utf8')
function job(name) {
  const block = workflow.split(`\n  ${name}:\n`)[1]?.split(/\n  [a-z][a-z-]*:\n/)[0]
  assert.ok(block, `Missing ${name} job`)
  return block
}
function enabled(event, ref, overrides = {}) {
  const publish = job('publish')
  const condition = publish.match(/^    if: >-\n((?:      .*\n)+)/m)?.[1].trim()
  assert.ok(condition)
  const required = publish.match(/needs: \[([^\]]+)\]/)[1].split(', ')
  const needs = Object.fromEntries(required.map((name) => [name, { result: overrides[name] ?? 'success' }]))
  return runInNewContext(
    `(${condition})`,
    { github: { event_name: event, ref }, needs, cancelled: () => false, startsWith: (v, p) => v.startsWith(p) },
    { timeout: 100 },
  )
}

test('all native builds have read-only permissions and preserve per-platform caches', () => {
  const native = job('image')
  assert.equal(native.split('    permissions:\n')[1].split('    strategy:')[0].trim(), 'contents: read')
  assert.doesNotMatch(native, /login-action|packages: write|push: true|type=registry/)
  assert.match(native, /type=oci,dest=/)
  assert.match(native, /type=docker/)
  assert.match(native, /cache-to: type=gha,scope=[^\n]+matrix.arch/)
  assert.ok(native.indexOf('Scan the platform image') < native.indexOf('Retain the tested OCI archive'))
  assert.match(native, /if-no-files-found: error/)
  assert.equal(workflow.match(/packages: write/g)?.length, 1)
})

test('only trusted main events can publish packages', () => {
  for (const event of ['pull_request', 'pull_request_target', 'schedule']) {
    for (const ref of ['refs/pull/1/merge', 'refs/heads/main', 'refs/tags/v0.1.0-preview.5']) {
      assert.equal(enabled(event, ref), false)
    }
  }
  for (const event of ['push', 'workflow_dispatch']) {
    assert.equal(enabled(event, 'refs/heads/contributor'), false)
    assert.equal(enabled(event, 'refs/heads/main'), true)
    assert.equal(enabled(event, 'refs/tags/v0.1.0-preview.5'), false)
  }
})

test('the sole package writer scans the assembled index before logging into GHCR', () => {
  const publish = job('publish')
  assert.match(publish, /packages: write/)
  assert.match(publish, /127\.0\.0\.1:5000:5000/)
  assert.doesNotMatch(publish, /build-push-action|:scan-/)
  const scan = publish.indexOf('--platform linux/arm64')
  assert.ok(scan > publish.indexOf('--platform linux/amd64'))
  assert.ok(publish.indexOf('docker/login-action@') > scan)
  assert.match(publish, /skopeo copy --all --preserve-digests --src-tls-verify=false "docker:\/\/\$IMAGE_REFERENCE" "docker:\/\/\$tag"/)
})

test('publication depends on successful contract, quality, schema tests, image and security jobs', () => {
  assert.match(job('publish'), /needs: \[contract, quality, tests, tests-complete, image, security\]/)
  const condition = job('publish').match(/^    if: >-\n((?:      .*\n)+)/m)[1]
  assert.doesNotMatch(condition, /always\(\)|!cancelled\(\)/)
})

test('the suite runs in parts on every schema, and one job per schema joins them', () => {
  const parts = job('tests')
  const complete = job('tests-complete')
  const schemas = "schema: ['2026-11', '2026-12a']"
  assert.ok(parts.includes(schemas) && complete.includes(schemas))
  assert.match(parts, /part: \[1, 2, 3, 4\]/)
  assert.match(parts, /PHPUNIT_SHARD: \$\{\{ matrix\.part \}\}\/4/)
  assert.match(parts, /composer test:shard/)
  // Every PHPUnit run rewrites the coverage report, so the part's report is kept before any other run.
  const kept = parts.indexOf('name: contract-coverage-${{ env.MAILCOW_SCHEMA }}-part-${{ matrix.part }}')
  assert.ok(kept > parts.indexOf('composer test:shard'))
  for (const later of ['composer test:performance', 'vendor/bin/phpunit --group idp']) {
    assert.ok(parts.indexOf(later) > kept, `${later} must run after the part's report is kept`)
  }
  // A failed part must fail the joining job instead of leaving it skipped, which counts as passed.
  assert.match(complete, /^    if: always\(\)$/m)
  assert.match(complete, /if: needs\.tests\.result != 'success'\n        run: \|\n(?:          .*\n)*?          exit 1/)
  // The same number of parts is expected when the coverage reports are joined.
  assert.match(complete, /-e PHPUNIT_SHARDS=4 /)
  assert.match(complete, /merge-contract-coverage\.php coverage-parts\/\*\/coverage\.json && php tests\/bin\/check-contract-coverage\.php/)
  assert.match(complete, /^    name: Tests \(schema \$\{\{ matrix\.schema \}\}\)$/m)
})

test('the package description is a label of each platform image and an annotation of the index', () => {
  const description = workflow
    .match(/\n {2}IMAGE_DESCRIPTION: >-\n((?: {4}\S.*\n)+)/)?.[1]
    .trim()
    .split(/\n\s+/)
    .join(' ')
  assert.ok(description, 'Missing IMAGE_DESCRIPTION')
  // GitHub shows at most 512 characters of plain text; the text is also a quoted shell argument.
  assert.ok(description.length <= 512)
  assert.doesNotMatch(description, /[<>"'`$\\\n]/)
  assert.match(description, /mailcow Modern UI/)

  const label = 'org.opencontainers.image.description=${{ env.IMAGE_DESCRIPTION }}'
  assert.ok(
    job('image').includes(
      `          labels: |\n            org.opencontainers.image.licenses=GPL-3.0-only\n            ${label}\n`,
    ),
  )

  // GitHub reads the description of an image for several platforms from its index.
  const publish = job('publish')
  assert.ok(
    publish.includes(
      'docker buildx imagetools create \\\n            --annotation "index:org.opencontainers.image.description=$IMAGE_DESCRIPTION" \\\n',
    ),
  )
  const checked = publish.indexOf(
    '[[ -n "$IMAGE_DESCRIPTION" && "$description" == "$IMAGE_DESCRIPTION" ]]',
  )
  assert.ok(checked > publish.indexOf('imagetools create'))
  assert.ok(checked < publish.indexOf('digest="$(skopeo inspect'))
  assert.ok(checked < publish.indexOf('docker/login-action@'))
})

test('release tags never run the pipeline again', () => {
  assert.doesNotMatch(workflow.split('\njobs:\n')[0], /tags:/)
  assert.doesNotMatch(workflow, /refs\/tags|type=match/)
})

test('a release tag only promotes the tested image, after a scan and without building', () => {
  assert.match(release, /^on:\n  push:\n    tags: \['v\*'\]\n\npermissions:\n  contents: read\n/m)
  assert.doesNotMatch(release, /pull_request|workflow_dispatch|schedule|branches:/)
  assert.doesNotMatch(release, /build-push-action|setup-buildx|docker build|npm |composer /)
  assert.equal(release.match(/packages: write/g)?.length, 1)
  assert.match(release, /persist-credentials: false/)
  const resolve = release.indexOf('scripts/ci/release-image.sh resolve')
  const scan = release.indexOf('--platform linux/arm64')
  const login = release.indexOf('docker/login-action@')
  const promote = release.indexOf('scripts/ci/release-image.sh promote')
  assert.ok(resolve > 0 && resolve < release.indexOf('--platform linux/amd64'))
  assert.ok(scan > release.indexOf('--platform linux/amd64') && login > scan && promote > login)
  assert.match(script, /skopeo copy --all --preserve-digests "docker:\/\/\$IMAGE@\$expected" "docker:\/\/\$target"/)
  assert.match(script, /git merge-base --is-ancestor "\$commit" origin\/main/)
})
