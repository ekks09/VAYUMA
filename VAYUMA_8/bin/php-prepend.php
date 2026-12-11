<?php
/**
 * Test-harness polyfills for php-wasm builds that lack optional extensions.
 * Loaded via auto_prepend_file by bin/php. Defines nothing when the real
 * class already exists, so a system PHP is unaffected.
 */
if (!class_exists('mysqli_sql_exception', false)) {
    class mysqli_sql_exception extends RuntimeException
    {
        public function getSqlState(): string
        {
            return 'HY000';
        }
    }
}
