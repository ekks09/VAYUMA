# Account signup, login identity and farmer profile encryption hotfix

**Status:** prepared for operator execution. The code and SQL are reviewed and tested locally. The TiDB migration has **not** been executed against hosted TiDB in this workspace. Run the preflight and postflight queries in the target TiDB database before declaring the incident resolved.

## 1. Incident summary

Real users could not complete signup. The PHP registration, login and farmer-profile paths depend on schema objects that were not present in the deployed/fresh database:

| Required object | Used by | Was it in the deployed/fresh schema? |
| --- | --- | --- |
| `users.phone_identity` | registration duplicate check, login, profile, recovery | No |
| `users.email_identity` | registration duplicate check, login, profile, recovery | No |
| `uq_users_phone_identity` | race-safe uniqueness | No |
| `uq_users_email_identity` | race-safe uniqueness | No |
| `farmer_profiles.farmer_id_ciphertext` | farmer profile read/write | No |
| `onboarding_records`, `onboarding_phone_locks`, `onboarding_unlock_limits` | staff onboarding, claims, profile locking | Only in review SQL |

The only prior identity DDL was `staging/sql/08_tidb_identity_REVIEW.sql`. It was a manual candidate with no duplicate preflight, no idempotent checks and no dot normalization. A database that had not applied it exactly failed at the first `phone_identity` query.

## 2. Root cause

1. **Schema-contract break.** PHP queries generated identity columns before checking that they exist. A missing column raises a driver error, so registration rolls back and login returns HTTP 503.
2. **Incomplete farmer schema.** `farmer_profiles.farmer_id_ciphertext` existed only in the review-only `farmer_identity_and_monthly_access.sql`. Profile setup selected it and profile save updated it, so farmer onboarding failed after account creation.
3. **Too narrow key configuration.** `includes/farmer_identity.php` required only `VAYUMA_FARMER_ID_KEY`. The Render blueprint does not define that key, and the free Render filesystem is ephemeral. A missing key made profile save fail even when a stable application secret existed.
4. **Onboarding tables were optional in practice but mandatory in some code paths.** Registration and profile edits use them when onboarding/staff access is enabled. They were absent from `fresh_start.sql`.
5. **Normalization drift.** PHP removes dots and all ASCII whitespace from phone numbers. The old TiDB candidate did not remove dots. That allowed dot-form duplicates to bypass the unique index and made login ambiguous.
6. **Poor diagnosis.** Missing columns were logged as generic query failures, so the incident looked like a transient database outage.

## 3. What changed

- `staging/sql/15_account_signup_tidb_READY.sql` is the single reviewed migration for identity, farmer encryption and onboarding schema. It is idempotent, TiDB-oriented and has a duplicate gate before unique indexes.
- `staging/sql/04_identity_audit_READ_ONLY.sql` is a read-only audit for the same normalization and objects.
- `staging/sql/08_tidb_identity_REVIEW.sql` and `staging/sql/12_onboarding_REVIEW.sql` are now non-executable pointers to 15. Do not run the old files.
- `database/fresh_start.sql` now creates the same generated columns, unique indexes, farmer column and onboarding tables for a new install.
- `includes/farmer_identity.php` now uses a documented key hierarchy:
  1. `VAYUMA_FARMER_ID_KEY` (base64 32 bytes) if already configured;
  2. HKDF-SHA256 from `VAYUMA_APP_SECRET` (32+ bytes);
  3. `VAYUMA_FARMER_ID_KEY_FILE` (absolute path, base64 32-byte key, mode 0600, persistent disk).
- Decryption tries every configured key, so old ciphertext remains readable during a controlled rotation.
- Registration, login, profile, recovery and claim paths now use shared phone/email normalization and categorical schema diagnostics. They still return generic user-facing messages.
- Duplicate-key races are handled as `identity_in_use`; missing identity schema is handled as `identity_schema_missing`.

No role list, payment gate, subscription logic, session policy or password hashing rule was changed.

## 4. Schema contract

### Generated identities

```sql
phone_identity VARCHAR(30)
  GENERATED ALWAYS AS (
    CASE
      WHEN phone IS NULL OR <cleaned-phone> = '' THEN NULL
      WHEN LEFT(<cleaned-phone>, 4) = '+254' AND CHAR_LENGTH(<cleaned-phone>) = 13
        THEN CONCAT('0', SUBSTRING(<cleaned-phone>, 5))
      WHEN LEFT(<cleaned-phone>, 3) = '254' AND CHAR_LENGTH(<cleaned-phone>) = 12
        THEN CONCAT('0', SUBSTRING(<cleaned-phone>, 4))
      ELSE <cleaned-phone>
    END
  ) VIRTUAL
```

`<cleaned-phone>` removes space, dot, hyphen, parentheses, tab, LF, VT, FF and CR, and trims the input. This matches `vayuma_identity_phone()` in `includes/login_identity.php`.

```sql
email_identity VARCHAR(190)
  GENERATED ALWAYS AS (
    CASE WHEN email IS NULL OR TRIM(email) = '' THEN NULL
         ELSE LOWER(TRIM(email)) END
  ) VIRTUAL
```

`VIRTUAL` is required because TiDB does not support adding stored generated columns with `ALTER TABLE`. The unique indexes allow multiple `NULL` values, which is intentional for accounts without an email.

### Farmer and onboarding

- `farmer_profiles.farmer_id_ciphertext VARCHAR(255) NULL`
- `onboarding_records.farmer_id_ciphertext VARCHAR(255) NULL`
- `onboarding_records.farmer_location VARCHAR(255) NULL`
- `onboarding_phone_locks.phone_key CHAR(64) ASCII BINARY` primary key
- `onboarding_unlock_limits.user_id` primary key with `failures` and `window_started_at`

## 5. Production runbook

### 5.1 Before starting

1. Take a TiDB snapshot or verified backup. Record the snapshot ID and time.
2. Confirm the selected database:

   ```sql
   SELECT DATABASE(), VERSION();
   ```

3. Confirm the operator account can run `ALTER`, `CREATE TABLE` and `CREATE INDEX`.
4. Stop deploys or writes that could create accounts while the schema is partially applied.
5. Keep the duplicate report private. It contains account identifiers.

### 5.2 Read-only audit

Run `staging/sql/04_identity_audit_READ_ONLY.sql` in the TiDB SQL editor. Save the output privately. It reports:

- null/blank phone and email counts;
- legacy dot-form phone rows;
- duplicate normalized phone/email groups with user IDs;
- existing generated columns and definitions;
- existing identity indexes;
- farmer encryption and onboarding objects;
- a ready/not-ready summary.

If the audit shows duplicate groups, resolve them through the account-ownership process in section 6 **before** running the unique-index section.

### 5.3 Apply migration 15

Run `staging/sql/15_account_signup_tidb_READY.sql` section by section.

1. **Section 1 - preflight.** Confirm the database and current objects.
2. **Section 2 - generated columns.** Adds `phone_identity` and `email_identity` as `VIRTUAL`.
3. **Section 3 - farmer/onboarding.** Adds `farmer_id_ciphertext`, creates/completes the onboarding tables and indexes.
4. **Section 4 - duplicate gate.** **Stop if any query returns a row.** It covers normalized users and onboarding phone/claim collisions. Do not create the unique indexes yet.
5. **Section 5 - unique indexes.** Run only after every section 4 query returns zero rows.
6. **Section 6 - postflight.** All readiness values must be `1`; `onboarding_tables_ready` must be `3`.

TiDB DDL is not one rollbackable transaction. If a statement fails, stop and inspect the exact object. The migration uses `IF NOT EXISTS`, so a resumed run is safe for objects already created. It does not repair an existing generated column with a different expression; section 6 detects that case.

### 5.4 Deploy the PHP changes

Deploy the code only after the identity indexes exist. The code fails closed if the schema is missing; it does not create accounts without the unique contract.

### 5.5 Smoke test

Use a test account and a test farmer ID, never a real person's data:

1. Register with a local phone and an international phone form.
2. Confirm the account is created once and the password is hashed.
3. Sign in with the email, the local phone, the `254...` form and the `+254...` form.
4. Sign in with a dot-form phone only if legacy data exists.
5. Complete a farmer profile with a test national ID.
6. Confirm the database stores ciphertext in `farmer_profiles.farmer_id_ciphertext`, not the plaintext ID.
7. Confirm a duplicate phone or email returns the generic message and does not create a second account.
8. Confirm a second farmer profile save updates the existing row.

## 6. Duplicate identity resolution

Do not delete, merge or rewrite accounts to force the index through. For each duplicate group:

1. Record the user IDs from the audit.
2. Inspect each account's role, profile, orders, subscriptions and last activity through the approved admin/support process.
3. Ask the person to verify ownership through a channel that does not rely only on the duplicated phone or email.
4. Decide which account is authoritative. Preserve financial, order and profile history.
5. Use an approved support procedure to correct or retire the duplicate. Do not run ad-hoc `DELETE` statements.
6. Re-run the section 4 duplicate queries.
7. Only a zero-row result permits the unique indexes.

The migration itself never changes account rows.

## 7. Encryption key configuration

### Preferred: stable application secret

Set a stable `VAYUMA_APP_SECRET` of at least 32 bytes in the hosting secret manager. The farmer key is derived with HKDF-SHA256 and the context `vayuma:farmer-id:v1`; it is not the application secret itself.

### Existing explicit key

If `VAYUMA_FARMER_ID_KEY` was already used, keep it configured until all existing `farmer_id_ciphertext` values have been re-encrypted. Removing it makes old ciphertext unreadable. The code tries all configured keys for decryption, but encryption uses the first configured key.

### Persistent key file

Use `VAYUMA_FARMER_ID_KEY_FILE` only when the deployment has a confirmed persistent disk. The path must be absolute, the file must be a regular file (not a symlink), and mode must be `0600`.

Generate the key once on a trusted machine:

```bash
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;' > /secure/persistent/vayuma-farmer-id.key
chmod 600 /secure/persistent/vayuma-farmer-id.key
```

Do not use the Render free plan's ephemeral filesystem for this file. Do not commit the key. The code never creates a random key at request time and never falls back to an unconfigured key.

### Rotation

The stored format is unchanged: `base64(nonce || secretbox(ciphertext))`. To rotate:

1. Keep the old key and add the new key as a configured decryption candidate.
2. Re-encrypt every non-null `farmer_id_ciphertext` with the new primary key in a controlled maintenance job.
3. Verify decryptability with the new key.
4. Remove the old key only after all rows are re-encrypted and verified.

Do not rotate by deleting the only configured key.

## 8. Render notes

`render.yaml` does not define `VAYUMA_FARMER_ID_KEY`, `VAYUMA_APP_SECRET` or `VAYUMA_FARMER_ID_KEY_FILE`. Add the chosen secret in the Render dashboard. The free plan's local filesystem is ephemeral, so a key file is not durable there. Prefer a stable `VAYUMA_APP_SECRET` stored as a Render secret, or attach a persistent disk and use a key file on it.

## 9. Verification performed in this workspace

- PHP syntax checks passed for all changed PHP files.
- New key tests passed: explicit key, derived key, persistent key file, unsafe permissions, missing/invalid configuration, fixed-format ciphertext compatibility and rotation fallback.
- New registration tests passed: normalization, optional empty email, duplicate phone/email, duplicate-key race, missing-schema fail-closed.
- Existing registration, login, staff-onboarding, claim, farmer profile and export tests passed after updating fixtures for the shared identity helper.
- Static migration tests passed: required objects, dot/whitespace normalization, duplicate gate before indexes, idempotent DDL, read-only audit, deprecated 08, fresh-install parity.
- A disposable MariaDB 11.8 instance was used for SQL logic:
  - dirty fixture: migration failed at the phone unique index and created no unique index;
  - clean fixture: migration ran twice successfully;
  - duplicate local/international/dot phone and duplicate email were rejected;
  - multiple `NULL`/blank phone and email rows were accepted;
  - `fresh_start.sql` created the generated columns, farmer column and onboarding tables.
- **Live hosted TiDB was not available in this workspace.** The TiDB-specific syntax (`ADD COLUMN IF NOT EXISTS`, `CREATE INDEX IF NOT EXISTS`, `VIRTUAL` generated columns) was checked against TiDB parser/docs, but the operator must still run section 1, section 4 and section 6 on the target TiDB database.

## 10. Rollback

- **Preferred:** restore the pre-migration TiDB snapshot if the migration causes an unexpected schema problem.
- **Code rollback:** revert the deployment. The old code still needs the identity columns; do not drop them while the old code is running.
- **Targeted schema rollback:** only with explicit approval. Dropping the unique indexes reintroduces duplicate-identity risk and does not fix signup. Do not drop `farmer_id_ciphertext` or onboarding tables that contain data.
- If migration 15 stopped at the unique-index section, fix the duplicate and resume; do not restart from scratch.

## 11. Support script

Use neutral wording:

> We are fixing an account signup issue. If you already tried to register, please do not create another account. Contact support with the phone number or email you used, and we will confirm whether an account was created. Never send your password or national ID by chat or email.

Do not tell the user which identity matched an existing account. Do not ask for a password, one-time code, or full national ID in support chat.
