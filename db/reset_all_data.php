<?php
// Command-line only: never run from the browser.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config.php';

$db = db();
$sql = file_get_contents(__DIR__ . '/reset_all_data.sql');
if ($sql === false) {
    fwrite(STDERR, "Unable to read reset_all_data.sql\n");
    exit(1);
}

try {
    $db->exec($sql);
    echo "Reset complete: operational data cleared.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "Reset failed: " . $e->getMessage() . "\n");
    exit(1);
}
