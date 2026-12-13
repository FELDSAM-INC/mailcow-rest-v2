// scripts/ci/release-image.sh against a stand-in registry: a `skopeo` on PATH that serves and
// records manifests from a JSON file, and a real Git checkout whose origin/main is a local
// repository. No network and no real registry are used.
import assert from 'node:assert/strict'
import { execFileSync, spawnSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { chmodSync, mkdtempSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { after, test } from 'node:test'
import { fileURLToPath } from 'node:url'

const SCRIPT = fileURLToPath(new URL('./release-image.sh', import.meta.url))
const IMAGE = 'ghcr.io/example/app'
const digestOf = (manifest) => 'sha256:' + createHash('sha256').update(manifest).digest('hex')

// `skopeo inspect --raw`, `skopeo inspect --format` and `skopeo copy`, on the registry file.
const SKOPEO = `#!/usr/bin/env node
const assert = require('node:assert/strict')
const { createHash } = require('node:crypto')
const { readFileSync, writeFileSync } = require('node:fs')
const file = process.env.FAKE_REGISTRY
const registry = JSON.parse(readFileSync(file, 'utf8'))
const args = process.argv.slice(2)
const digestOf = (manifest) => 'sha256:' + createHash('sha256').update(manifest).digest('hex')
const strip = (reference) => reference.replace(/^docker:\\/\\//, '')
function find(reference) {
  if (registry.errors.includes(reference)) {
    console.error('pinging container registry: connection refused')
    process.exit(1)
  }
  const [name, digest] = reference.split('@')
  const entry = digest
    ? Object.entries(registry.tags).find(([tag, value]) => tag.startsWith(name + ':') && digestOf(value.manifest) === digest)?.[1]
    : registry.tags[reference]
  if (!entry) {
    console.error('reading manifest: manifest unknown')
    process.exit(1)
  }
  return entry
}
if (args[0] === 'inspect' && args[1] === '--raw') {
  process.stdout.write(find(strip(args[2])).manifest)
} else if (args[0] === 'inspect') {
  const arch = args[args.indexOf('--override-arch') + 1]
  console.log(find(strip(args.at(-1))).revisions[arch] ?? '')
} else if (args[0] === 'copy') {
  assert.deepEqual(args.slice(1, 3), ['--all', '--preserve-digests'])
  const [source, target] = args.slice(3).map(strip)
  registry.tags[target] = registry.copyAs ?? find(source)
  registry.copies.push([source, target])
  writeFileSync(file, JSON.stringify(registry))
} else {
  console.error('unexpected skopeo call: ' + args.join(' '))
  process.exit(2)
}
`

const roots = []
after(() => roots.forEach((root) => rmSync(root, { recursive: true, force: true })))

/** A checkout with origin/main, the commit to tag, and a registry holding the given tags. */
function fixture({ onMain = true, packageVersion = null } = {}) {
  const root = mkdtempSync(join(tmpdir(), 'release-image-'))
  roots.push(root)
  const git = (cwd, ...args) =>
    execFileSync('git', ['-c', 'user.name=Test', '-c', 'user.email=test@example.org', '-c', 'init.defaultBranch=main', ...args], { cwd, encoding: 'utf8' }).trim()
  const origin = join(root, 'origin')
  const checkout = join(root, 'checkout')
  mkdirSync(origin)
  git(origin, 'init', '--quiet')
  writeFileSync(join(origin, 'package.json'), JSON.stringify({ version: packageVersion ?? '0.0.0' }))
  git(origin, 'add', 'package.json')
  git(origin, 'commit', '--quiet', '-m', 'Release')
  git(root, 'clone', '--quiet', origin, checkout)
  if (!onMain) {
    writeFileSync(join(checkout, 'extra'), 'not on main')
    git(checkout, 'add', 'extra')
    git(checkout, 'commit', '--quiet', '-m', 'Elsewhere')
  }
  const commit = git(checkout, 'rev-parse', 'HEAD')
  const bin = join(root, 'bin')
  mkdirSync(bin)
  writeFileSync(join(bin, 'skopeo'), SKOPEO)
  chmodSync(join(bin, 'skopeo'), 0o755)
  const registryFile = join(root, 'registry.json')
  const output = join(root, 'output')
  writeFileSync(output, '')
  const manifest = JSON.stringify({ schemaVersion: 2, manifests: [commit] }) + '\n'
  const state = { tags: {}, errors: [], copies: [] }
  const save = () => writeFileSync(registryFile, JSON.stringify(state))
  save()
  return {
    commit,
    manifest,
    digest: digestOf(manifest),
    /** Publishes the tested image of the commit, as CI on main does. */
    publish(revisions = { amd64: commit, arm64: commit }) {
      state.tags[`${IMAGE}:sha-${commit}`] = { manifest, revisions }
      save()
    },
    set(change) {
      change(state)
      save()
    },
    registry: () => JSON.parse(readFileSync(registryFile, 'utf8')),
    outputs: () => Object.fromEntries(readFileSync(output, 'utf8').trim().split('\n').filter(Boolean).map((line) => line.split(/=(.*)/s).slice(0, 2))),
    run(command, env = {}) {
      return spawnSync('bash', [SCRIPT, command], {
        cwd: checkout,
        encoding: 'utf8',
        env: { PATH: `${bin}:${process.env.PATH}`, HOME: root, IMAGE, FAKE_REGISTRY: registryFile, GITHUB_OUTPUT: output, ...env },
      })
    },
  }
}

test('resolve finds the tested image of the tagged commit and reports its digest', () => {
  const f = fixture()
  f.publish()
  const result = f.run('resolve', { GITHUB_REF_NAME: 'v1.2.3' })
  assert.equal(result.status, 0, result.stderr)
  assert.deepEqual(f.outputs(), { version: '1.2.3', commit: f.commit, digest: f.digest, reference: `${IMAGE}@${f.digest}` })
  assert.deepEqual(f.registry().copies, [])
})

test('resolve accepts preview tags and refuses every other tag name', () => {
  const f = fixture()
  f.publish()
  assert.equal(f.run('resolve', { GITHUB_REF_NAME: 'v0.1.0-preview.7' }).status, 0)
  for (const tag of ['1.2.3', 'v1.2', 'v1.2.3-rc.1', 'v01.2.3', 'vlatest', 'v1.2.3-preview.0']) {
    const result = f.run('resolve', { GITHUB_REF_NAME: tag })
    assert.equal(result.status, 1, tag)
    assert.match(result.stderr, /is not a release tag/)
  }
})

test('resolve refuses a commit that is not on main', () => {
  const f = fixture({ onMain: false })
  f.publish()
  const result = f.run('resolve', { GITHUB_REF_NAME: 'v1.2.3' })
  assert.equal(result.status, 1)
  assert.match(result.stderr, /is not on main/)
})

test('resolve refuses a commit that CI has not published and a registry it cannot read', () => {
  const f = fixture()
  const missing = f.run('resolve', { GITHUB_REF_NAME: 'v1.2.3' })
  assert.equal(missing.status, 1)
  assert.match(missing.stderr, /CI has not published .*:sha-/)
  f.set((state) => state.errors.push(`${IMAGE}:sha-${f.commit}`))
  const unreadable = f.run('resolve', { GITHUB_REF_NAME: 'v1.2.3' })
  assert.equal(unreadable.status, 1)
  assert.match(unreadable.stderr, /could not be read/)
  assert.doesNotMatch(unreadable.stderr, /has not published/)
  assert.deepEqual(f.outputs(), {})
})

test('resolve refuses an image whose architectures were built from another revision', () => {
  for (const revisions of [{ amd64: 'a'.repeat(40), arm64: null }, { amd64: null, arm64: '' }]) {
    const f = fixture()
    f.publish({ amd64: revisions.amd64 ?? f.commit, arm64: revisions.arm64 ?? f.commit })
    const result = f.run('resolve', { GITHUB_REF_NAME: 'v1.2.3' })
    assert.equal(result.status, 1)
    assert.match(result.stderr, /not from the tagged commit/)
    assert.deepEqual(f.outputs(), {})
  }
})

test('resolve requires the tag to match the version the image shows, when a version file is named', () => {
  const f = fixture({ packageVersion: '1.2.3' })
  f.publish()
  assert.equal(f.run('resolve', { GITHUB_REF_NAME: 'v1.2.3', RELEASE_VERSION_FILE: 'package.json' }).status, 0)
  const other = f.run('resolve', { GITHUB_REF_NAME: 'v1.2.4', RELEASE_VERSION_FILE: 'package.json' })
  assert.equal(other.status, 1)
  assert.match(other.stderr, /package\.json of the tagged commit says 1\.2\.3/)
})

test('promote gives the tested index its version tag and reads it back', () => {
  const f = fixture()
  f.publish()
  const result = f.run('promote', { IMAGE_DIGEST: f.digest, IMAGE_VERSION: '1.2.3' })
  assert.equal(result.status, 0, result.stderr)
  assert.deepEqual(f.registry().copies, [[`${IMAGE}@${f.digest}`, `${IMAGE}:1.2.3`]])
  assert.equal(f.registry().tags[`${IMAGE}:1.2.3`].manifest, f.manifest)
})

test('promote leaves an identical version tag alone and never moves a different one', () => {
  const f = fixture()
  f.publish()
  f.set((state) => (state.tags[`${IMAGE}:1.2.3`] = { manifest: f.manifest, revisions: {} }))
  const same = f.run('promote', { IMAGE_DIGEST: f.digest, IMAGE_VERSION: '1.2.3' })
  assert.equal(same.status, 0, same.stderr)
  f.set((state) => (state.tags[`${IMAGE}:1.2.3`] = { manifest: 'another image', revisions: {} }))
  const moved = f.run('promote', { IMAGE_DIGEST: f.digest, IMAGE_VERSION: '1.2.3' })
  assert.equal(moved.status, 1)
  assert.match(moved.stderr, /Version tags are never moved/)
  assert.deepEqual(f.registry().copies, [])
})

test('promote does not copy when the registry cannot say whether the version tag exists', () => {
  const f = fixture()
  f.publish()
  f.set((state) => state.errors.push(`${IMAGE}:1.2.3`))
  const result = f.run('promote', { IMAGE_DIGEST: f.digest, IMAGE_VERSION: '1.2.3' })
  assert.equal(result.status, 1)
  assert.deepEqual(f.registry().copies, [])
})

test('promote fails when the version tag does not carry the tested digest after the copy', () => {
  const f = fixture()
  f.publish()
  f.set((state) => (state.copyAs = { manifest: 'rewritten index', revisions: {} }))
  const result = f.run('promote', { IMAGE_DIGEST: f.digest, IMAGE_VERSION: '1.2.3' })
  assert.equal(result.status, 1)
  assert.match(result.stderr, /not the tested/)
})

test('promote refuses anything but a release version and an image digest', () => {
  const f = fixture()
  f.publish()
  assert.equal(f.run('promote', { IMAGE_DIGEST: f.digest, IMAGE_VERSION: 'latest' }).status, 1)
  assert.equal(f.run('promote', { IMAGE_DIGEST: 'sha-' + f.commit, IMAGE_VERSION: '1.2.3' }).status, 1)
  assert.deepEqual(f.registry().copies, [])
})
