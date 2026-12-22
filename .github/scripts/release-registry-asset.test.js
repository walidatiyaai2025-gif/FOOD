'use strict';

const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { validateRegistry } = require('./release-registry');

const LIMIT = 95 * 1024 * 1024;

function fixture({ pointer = true, stalePackage = false, pointerOverrides = {} } = {}) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'foodex-asset-'));
  const digest = crypto.createHash('sha256').update('package').digest('hex');
  fs.mkdirSync(path.join(root, 'Release/Updates'), { recursive: true });
  fs.mkdirSync(path.join(root, 'docs/release'), { recursive: true });
  fs.writeFileSync(path.join(root, 'VERSION'), '1.0.129\n');
  fs.writeFileSync(path.join(root, 'docs/release/UPDATE_NOTES_1.0.129.md'), 'notes\n');
  fs.writeFileSync(path.join(root, 'Release/Updates/FOODEX-Update.json'),
    JSON.stringify({ target_version: '1.0.129', package: 'FOODEX-Update.zip', sha256: digest }));
  fs.writeFileSync(path.join(root, 'Release/Updates/FOODEX-Update.sha256.txt'), digest + '  FOODEX-Update.zip\n');
  fs.writeFileSync(path.join(root, 'Release/Updates/FOODEX-Update.files.txt'), 'VERSION\n');
  if (stalePackage) fs.writeFileSync(path.join(root, 'Release/Updates/FOODEX-Update.zip'), 'old');
  fs.writeFileSync(path.join(root, 'Release/Updates/FOODEX-Update.zip.release-asset.json'), JSON.stringify({
    schema: 1, storage: 'github-release-asset', tag: 'v1.0.129', name: 'FOODEX-Update.zip',
    bytes: LIMIT + 1, sha256: digest, ...pointerOverrides,
  }));
  const registry = {
    schema_version: 1,
    policy: 'main-authoritative-append-only',
    current_version: '1.0.129',
    releases: [{
      version: '1.0.129',
      state: 'published',
      release_notes: 'docs/release/UPDATE_NOTES_1.0.129.md',
      dashboard_update_manifest: 'Release/Updates/FOODEX-Update.json',
      dashboard_update_package: pointer
        ? 'Release/Updates/FOODEX-Update.zip.release-asset.json'
        : 'Release/Updates/FOODEX-Update.zip',
      dashboard_update_checksum: 'Release/Updates/FOODEX-Update.sha256.txt',
      dashboard_update_file_list: 'Release/Updates/FOODEX-Update.files.txt',
      dashboard_update_sha256: digest,
    }],
  };
  return { root, registry, digest };
}

test('GH001: a release-asset pointer registers a package above the Git blob limit', () => {
  const { root, registry, digest } = fixture();
  assert.deepEqual(validateRegistry(root, registry), { version: '1.0.129', digest });
});

test('pointer digest mismatch fails closed', () => {
  const { root, registry } = fixture({ pointerOverrides: { sha256: '0'.repeat(64) } });
  assert.throws(() => validateRegistry(root, registry), /SHA-256/);
});

test('pointer for a Git-storable package or wrong tag is rejected', () => {
  let f = fixture({ pointerOverrides: { bytes: 10 } });
  assert.throws(() => validateRegistry(f.root, f.registry), /Git blob limit/);
  f = fixture({ pointerOverrides: { tag: 'v1.0.128' } });
  assert.throws(() => validateRegistry(f.root, f.registry), /tag/);
});

test('stale package next to its pointer is rejected', () => {
  const { root, registry } = fixture({ stalePackage: true });
  assert.throws(() => validateRegistry(root, registry), /stale/);
});

test('in-Git packages are still hashed byte-for-byte', () => {
  const { root, registry } = fixture({ pointer: false, stalePackage: true });
  assert.throws(() => validateRegistry(root, registry), /does not match package bytes/);
});
