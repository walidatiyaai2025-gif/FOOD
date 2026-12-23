'use strict';

const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');

const {
  assertAppendOnly,
  compareVersions,
  validateRegistry,
  validationVersionForCandidate,
  isDashboardUpdateCandidateBranch,
} = require('./release-registry.js');

function fixture(version = '1.0.40') {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'foodex-release-registry-'));
  fs.mkdirSync(path.join(root, 'docs/release'), { recursive: true });
  fs.mkdirSync(path.join(root, 'Release/Updates'), { recursive: true });
  fs.writeFileSync(path.join(root, 'VERSION'), version + '\n');
  fs.writeFileSync(path.join(root, 'docs/release/UPDATE_NOTES_' + version + '.md'), '# notes\n');

  const packagePath = path.join(root, 'Release/Updates/FOODEX-Update.zip');
  fs.writeFileSync(packagePath, 'deterministic-test-package');
  const digest = crypto.createHash('sha256').update(fs.readFileSync(packagePath)).digest('hex');

  fs.writeFileSync(
    path.join(root, 'Release/Updates/FOODEX-Update.json'),
    JSON.stringify({ package: 'FOODEX-Update.zip', target_version: version, sha256: digest }),
  );
  fs.writeFileSync(
    path.join(root, 'Release/Updates/FOODEX-Update.sha256.txt'),
    digest + '  FOODEX-Update.zip\n',
  );
  fs.writeFileSync(path.join(root, 'Release/Updates/FOODEX-Update.files.txt'), 'VERSION\n');

  const entry = {
    version,
    state: 'published',
    registration: 'test',
    release_notes: 'docs/release/UPDATE_NOTES_' + version + '.md',
    dashboard_update_manifest: 'Release/Updates/FOODEX-Update.json',
    dashboard_update_package: 'Release/Updates/FOODEX-Update.zip',
    dashboard_update_checksum: 'Release/Updates/FOODEX-Update.sha256.txt',
    dashboard_update_file_list: 'Release/Updates/FOODEX-Update.files.txt',
    dashboard_update_sha256: digest,
  };
  const registry = {
    schema_version: 1,
    policy: 'main-authoritative-append-only',
    current_version: version,
    releases: [entry],
  };

  return { root, registry, digest };
}

test('semantic versions compare numerically', () => {
  assert.ok(compareVersions('1.0.41', '1.0.40') > 0);
  assert.ok(compareVersions('1.10.0', '1.9.9') > 0);
});

test('registry validates VERSION, manifest and package checksum together', () => {
  const { root, registry, digest } = fixture();
  const result = validateRegistry(root, registry);
  assert.equal(result.version, '1.0.40');
  assert.equal(result.digest, digest);
});

test('registry rejects package bytes that do not match registered SHA', () => {
  const { root, registry } = fixture();
  fs.appendFileSync(path.join(root, 'Release/Updates/FOODEX-Update.zip'), 'tampered');
  assert.throws(() => validateRegistry(root, registry), /SHA-256/);
});

test('published entries are immutable and a release appends exactly one higher version', () => {
  const { registry: base } = fixture();
  const nextEntry = {
    ...base.releases[0],
    version: '1.0.41',
    release_notes: 'docs/release/UPDATE_NOTES_1.0.41.md',
  };
  const head = {
    ...base,
    current_version: '1.0.41',
    releases: [...base.releases, nextEntry],
  };
  assert.doesNotThrow(() => assertAppendOnly(base, head));

  const mutated = JSON.parse(JSON.stringify(head));
  mutated.releases[0].note = 'rewritten history';
  assert.throws(() => assertAppendOnly(base, mutated), /immutable/);
});



test('release branch validation may accept only its current final release-candidate entry', () => {
  const { root, registry } = fixture('1.0.58');
  registry.releases[0].state = 'release-candidate';

  assert.throws(
    () => validateRegistry(root, registry),
    /must be registered as published/,
  );
  assert.doesNotThrow(() => validateRegistry(
    root,
    registry,
    null,
    { allowReleaseCandidate: true },
  ));
});

test('release-candidate exception never permits historical candidate entries', () => {
  const { root, registry } = fixture('1.0.57');
  const first = registry.releases[0];
  first.state = 'release-candidate';

  fs.writeFileSync(path.join(root, 'docs/release/UPDATE_NOTES_1.0.58.md'), '# notes\n');
  const packagePath = path.join(root, 'Release/Updates/FOODEX-Update.zip');
  const digest = crypto.createHash('sha256').update(fs.readFileSync(packagePath)).digest('hex');
  registry.current_version = '1.0.58';
  registry.releases.push({
    ...first,
    version: '1.0.58',
    state: 'published',
    release_notes: 'docs/release/UPDATE_NOTES_1.0.58.md',
    dashboard_update_sha256: digest,
  });
  fs.writeFileSync(path.join(root, 'VERSION'), '1.0.58\n');
  fs.writeFileSync(
    path.join(root, 'Release/Updates/FOODEX-Update.json'),
    JSON.stringify({ package: 'FOODEX-Update.zip', target_version: '1.0.58', sha256: digest }),
  );

  assert.throws(
    () => validateRegistry(root, registry, null, { allowReleaseCandidate: true }),
    /Release 1.0.57 must be registered as published/,
  );
});

test('unpublished PR candidate may advance VERSION while published registry stays immutable', () => {
  const { root, registry } = fixture('1.0.57');
  fs.writeFileSync(path.join(root, 'VERSION'), '1.0.58\n');

  const validationVersion = validationVersionForCandidate(
    '1.0.58',
    registry,
    JSON.parse(JSON.stringify(registry)),
  );

  assert.equal(validationVersion, '1.0.57');
  assert.doesNotThrow(() => validateRegistry(root, registry, validationVersion));
});

test('dashboard update PR head is recognized when base is main', () => {
  assert.equal(
    isDashboardUpdateCandidateBranch('main', '2425/merge', 'release/1.0.115-update'),
    true,
  );
  assert.equal(
    isDashboardUpdateCandidateBranch('release/1.0.115-update', 'main', ''),
    true,
  );
  assert.equal(
    isDashboardUpdateCandidateBranch('main', '2425/merge', 'fix/2425-something'),
    false,
  );
});

test('dashboard-only candidate may defer stale generated artifact validation until release workflow', () => {
  const { root, registry } = fixture('1.0.57');
  fs.writeFileSync(path.join(root, 'VERSION'), '1.0.58\n');
  fs.writeFileSync(
    path.join(root, 'Release/Updates/FOODEX-Update.json'),
    JSON.stringify({ package: 'FOODEX-Update.zip', target_version: '1.0.99', sha256: 'stale' }),
  );

  const validationVersion = validationVersionForCandidate(
    '1.0.58',
    registry,
    JSON.parse(JSON.stringify(registry)),
  );

  assert.throws(() => validateRegistry(root, registry, validationVersion), /target_version/);
  assert.doesNotThrow(() => validateRegistry(
    root,
    registry,
    validationVersion,
    { deferDashboardArtifactValidation: true },
  ));
});

test('unpublished PR candidate cannot rewrite published registry history', () => {
  const { registry: base } = fixture('1.0.57');
  const mutated = JSON.parse(JSON.stringify(base));
  mutated.releases[0].note = 'rewritten';

  assert.throws(
    () => validationVersionForCandidate('1.0.58', mutated, base),
    /may not mutate the published release registry/,
  );
});


test('published 128-130 catch-up accepts only the exact verified frozen ledger entries', () => {
  const { registry: base } = fixture('1.0.127');
  const records = [
    ['1.0.128', 'ed11ebda5143238214972eddec362bdc322fedb64d4b9fd67572fbd4a11d722f', '1bb14f5463d0de822564c7fe1d30905a686850e9'],
    ['1.0.129', 'e29b020a9b3dbeb13d72d7f39fa85a42313f73068df85742c35427eb45544589', 'efd61b71521aa8827c80338fde2115c7345c8941'],
    ['1.0.130', '9700259a2f02718d036777ab645f61e1cb6e3cb6cdb4d92c2139cd5b9b30e74b', '9651bb12d88fcb3f6b5e245098c2e99290b21f32'],
  ];
  const head = structuredClone(base);
  head.current_version = '1.0.130';
  for (const [version, digest, commit] of records) {
    head.releases.push({
      ...base.releases[0],
      version,
      state: 'published',
      registration: 'generated-release',
      release_notes: 'docs/release/UPDATE_NOTES_' + version + '.md',
      dashboard_update_sha256: digest,
      note: 'Registry recovery from published GitHub release v' + version
        + '; manifest and published asset digest verified; source ' + commit,
    });
  }
  assert.doesNotThrow(() => assertAppendOnly(base, head));
  const candidate131 = validationVersionForCandidate('1.0.131', head, base);
  assert.equal(candidate131, '1.0.130');
  const altered = structuredClone(head);
  altered.releases[2].dashboard_update_sha256 = 'f'.repeat(64);
  assert.throws(() => assertAppendOnly(base, altered), /exactly one new version/);
  const substituted = structuredClone(head);
  substituted.releases[3].note = 'unverified source';
  assert.throws(() => assertAppendOnly(base, substituted), /exactly one new version/);
  const forgedBase = structuredClone(base);
  forgedBase.current_version = '1.0.126';
  assert.throws(() => assertAppendOnly(forgedBase, head), /exactly one new version/);
  const appended = structuredClone(head);
  appended.releases.push({ ...head.releases[3], version: '1.0.131' });
  appended.current_version = '1.0.131';
  assert.throws(() => assertAppendOnly(base, appended), /exactly one new version/);
});
