
<?php
require_once __DIR__ . '/functions.php';

try {
    app_key();
    echo "APP KEY: WORKING";
} catch (Throwable $e) {
    echo "APP KEY: FAILED";
    error_log($e->getMessage());
}
