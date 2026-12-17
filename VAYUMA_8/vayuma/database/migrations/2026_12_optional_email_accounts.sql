-- Allow phone/password accounts to omit email. Existing addresses and the
-- unique email identity index remain unchanged; MySQL permits multiple NULLs
-- in a unique index. Apply through the reviewed deployment migration process.
ALTER TABLE users MODIFY COLUMN email VARCHAR(190) NULL DEFAULT NULL;
