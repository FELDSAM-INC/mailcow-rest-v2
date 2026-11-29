import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { runInNewContext } from 'node:vm'

const workflow = readFileSync(new URL('../../.github/workflows/ci.yml', import.meta.url), 'utf8')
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

test('only trusted main and release events can publish packages', () => {
  for (const event of ['pull_request', 'pull_request_target', 'schedule']) {
    for (const ref of ['refs/pull/1/merge', 'refs/heads/main', 'refs/tags/v0.1.0-preview.5']) {
      assert.equal(enabled(event, ref), false)
    }
  }
  for (const event of ['push', 'workflow_dispatch']) {
    assert.equal(enabled(event, 'refs/heads/contributor'), false)
    assert.equal(enabled(event, 'refs/heads/main'), true)
    assert.equal(enabled(event, 'refs/tags/v0.1.0-preview.5'), true)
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
  assert.match(job('publish'), /needs: \[contract, quality, tests, image, security\]/)
  const condition = job('publish').match(/^    if: >-\n((?:      .*\n)+)/m)[1]
  assert.doesNotMatch(condition, /always\(\)|!cancelled\(\)/)
})
