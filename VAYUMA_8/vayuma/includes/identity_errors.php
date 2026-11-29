<?php
/** Only the MySQL duplicate-key code means duplicate; SQLSTATE 23000 also covers foreign keys. */
function vayuma_is_duplicate_key(Throwable $error): bool
{
    return $error instanceof mysqli_sql_exception && (int)$error->getCode() === 1062;
}

/** Unknown column/table is a schema-contract failure, not a user error. */
function vayuma_is_identity_schema_error(Throwable $error): bool
{
    return $error instanceof mysqli_sql_exception
        && in_array((int)$error->getCode(), [1054, 1146], true);
}
