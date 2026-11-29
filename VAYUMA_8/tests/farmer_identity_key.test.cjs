const {test} = require('node:test');
const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const php = process.env.VAYUMA_PHP || 'php';
const root = path.resolve(__dirname, '../vayuma');
const identity = path.join(root, 'includes/farmer_identity.php');
const key = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';
const fixedCiphertext = 'PdHrOECGRCiRuhAw4sbvaiSryyQK+xUOP+ObvnZmVXzggFjWO5lL9Kem1L4rCZA9';
const secret = 'test-application-secret-32-bytes-minimum';

function env(overrides = {}) {
  const result = {...process.env};
  for (const name of ['VAYUMA_FARMER_ID_KEY', 'VAYUMA_APP_SECRET', 'VAYUMA_FARMER_ID_KEY_FILE']) delete result[name];
  return {...result, ...overrides};
}

function runPhp(code, overrides = {}) {
  const result = spawnSync(php, ['-d', 'display_errors=0', '-r', code], {
    encoding: 'utf8',
    env: env(overrides),
  });
  assert.equal(result.status, 0, result.stderr);
  return JSON.parse(result.stdout);
}

function roundTrip(overrides = {}) {
  return runPhp(`require ${JSON.stringify(identity)};
    try {
      $cipher = vayuma_farmer_id_encrypt('12345678');
      echo json_encode(['cipher' => $cipher, 'plain' => vayuma_farmer_id_decrypt($cipher)]);
    } catch (Throwable $e) {
      echo json_encode(['error' => $e->getMessage()]);
    }`, overrides);
}

test('explicit base64 key encrypts and decrypts across separate PHP processes', () => {
  const first = roundTrip({VAYUMA_FARMER_ID_KEY: key});
  assert.equal(first.plain, '12345678');
  assert.doesNotMatch(first.cipher, /12345678/);
  const second = runPhp(`require ${JSON.stringify(identity)};
    try { echo json_encode(['plain' => vayuma_farmer_id_decrypt(getenv('TEST_CIPHER'))]); }
    catch (Throwable $e) { echo json_encode(['error' => $e->getMessage()]); }`, {
    VAYUMA_FARMER_ID_KEY: key,
    TEST_CIPHER: first.cipher,
  });
  assert.equal(second.plain, '12345678');
});

test('a fixed ciphertext from the existing nonce+secretbox format remains readable', () => {
  const result = runPhp(`require ${JSON.stringify(identity)};
    try { echo json_encode(['plain' => vayuma_farmer_id_decrypt(getenv('TEST_CIPHER'))]); }
    catch (Throwable $e) { echo json_encode(['error' => $e->getMessage()]); }`, {
    VAYUMA_FARMER_ID_KEY: key,
    TEST_CIPHER: fixedCiphertext,
  });
  assert.equal(result.plain, '12345678');
});

test('application-secret derivation is stable and distinct from a configured explicit key', () => {
  const first = roundTrip({VAYUMA_APP_SECRET: secret});
  assert.equal(first.plain, '12345678');
  const second = runPhp(`require ${JSON.stringify(identity)};
    try { echo json_encode(['plain' => vayuma_farmer_id_decrypt(getenv('TEST_CIPHER'))]); }
    catch (Throwable $e) { echo json_encode(['error' => $e->getMessage()]); }`, {
    VAYUMA_APP_SECRET: secret,
    TEST_CIPHER: first.cipher,
  });
  assert.equal(second.plain, '12345678');
  const wrong = runPhp(`require ${JSON.stringify(identity)};
    try { echo json_encode(['plain' => vayuma_farmer_id_decrypt(getenv('TEST_CIPHER'))]); }
    catch (Throwable $e) { echo json_encode(['error' => $e->getMessage()]); }`, {
    VAYUMA_APP_SECRET: 'different-application-secret-32-bytes!',
    TEST_CIPHER: first.cipher,
  });
  assert.match(wrong.error, /unavailable/i);
});

test('a 0600 persistent key file is accepted and unsafe permissions fail closed', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'vayuma-key-file-'));
  try {
    const file = path.join(dir, 'farmer-id.key');
    fs.writeFileSync(file, key + '\n', {mode: 0o600});
    fs.chmodSync(file, 0o600);
    const ok = roundTrip({VAYUMA_FARMER_ID_KEY_FILE: file});
    assert.equal(ok.plain, '12345678');
    fs.chmodSync(file, 0o644);
    const unsafe = roundTrip({VAYUMA_FARMER_ID_KEY_FILE: file});
    assert.match(unsafe.error, /permissions/i);
  } finally {
    fs.rmSync(dir, {recursive: true, force: true});
  }
});

test('missing or invalid key configuration fails closed without leaking secrets', () => {
  const missing = roundTrip();
  assert.match(missing.error, /not configured/i);
  assert.doesNotMatch(JSON.stringify(missing), /12345678/);

  const invalid = roundTrip({VAYUMA_FARMER_ID_KEY: 'not-a-32-byte-key'});
  assert.match(invalid.error, /invalid/i);
  assert.doesNotMatch(JSON.stringify(invalid), /not-a-32-byte-key|12345678/);

  const shortSecret = roundTrip({VAYUMA_APP_SECRET: 'too-short'});
  assert.match(shortSecret.error, /too short/i);
  assert.doesNotMatch(JSON.stringify(shortSecret), /too-short|12345678/);

  const missingFile = roundTrip({VAYUMA_FARMER_ID_KEY_FILE: path.join(os.tmpdir(), 'does-not-exist-farmer-id.key')});
  assert.match(missingFile.error, /unavailable/i);
});

test('decryption tries configured keys so a rotated primary does not orphan old ciphertext', () => {
  const derived = roundTrip({VAYUMA_APP_SECRET: secret});
  const rotated = runPhp(`require ${JSON.stringify(identity)};
    try { echo json_encode(['plain' => vayuma_farmer_id_decrypt(getenv('TEST_CIPHER'))]); }
    catch (Throwable $e) { echo json_encode(['error' => $e->getMessage()]); }`, {
    VAYUMA_FARMER_ID_KEY: key,
    VAYUMA_APP_SECRET: secret,
    TEST_CIPHER: derived.cipher,
  });
  assert.equal(rotated.plain, '12345678');
});
