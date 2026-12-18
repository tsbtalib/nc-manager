<?php
// CLI only: never expose deployment controls through Apache.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../phpseclib/autoload.php';
require_once __DIR__ . '/lib.php';

try {
    ncmMain(array_slice($argv, 1));
} catch (Throwable $e) {
    fwrite(STDERR, 'FAILED: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
