<?php
// Command-line only: never run from the browser.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;

function normalizeHeader(string $value): string {
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9]+/', '_', $value);
    $value = trim($value, '_');
    return $value;
}

function toRole(?string $value): string {
    return 'user';
}

$file = $argv[1] ?? __DIR__ . '/users_list.xlsx';
if (!is_file($file)) {
    fwrite(STDERR, "File not found: {$file}\n");
    exit(1);
}

try {
    $spreadsheet = IOFactory::load($file);
    $sheet = $spreadsheet->getActiveSheet();
    $rows = $sheet->toArray(null, true, true, true);
} catch (Throwable $e) {
    fwrite(STDERR, "Unable to read Excel file: " . $e->getMessage() . "\n");
    exit(1);
}

if (empty($rows)) {
    fwrite(STDERR, "No rows found in the spreadsheet.\n");
    exit(1);
}

$headerRow = array_shift($rows);
$headerMap = [];
foreach ($headerRow as $index => $header) {
    $key = normalizeHeader((string) $header);
    if ($key !== '') {
        $headerMap[$key] = $index;
    }
}

$required = ['name', 'login'];
foreach ($required as $field) {
    if (!isset($headerMap[$field])) {
        fwrite(STDERR, "Required column missing: {$field}. Expected columns: name, login, password, role.\n");
        exit(1);
    }
}

$created = 0;
$skipped = 0;
$errors = [];

foreach ($rows as $rowNumber => $row) {
    $name = trim((string) ($row[$headerMap['name']] ?? ''));
    $login = trim((string) ($row[$headerMap['login']] ?? ''));
    if ($name === '' || $login === '') {
        $skipped++;
        continue;
    }

    $password = trim((string) ($row[$headerMap['password']] ?? ''));
    if ($password === '') {
        $errors[] = "Row " . ($rowNumber + 2) . ": {$login} has no password value and was skipped.";
        $skipped++;
        continue;
    }

    $role = toRole(null);

    try {
        db()->prepare("INSERT INTO users (name, login, password, role, active) VALUES (?, ?, ?, ?, 1)")
            ->execute([
                $name,
                $login,
                password_hash($password, PASSWORD_DEFAULT),
                $role,
            ]);
        $created++;
    } catch (Throwable $e) {
        $errors[] = "Row " . ($rowNumber + 2) . ": {$login} ({$e->getMessage()})";
    }
}

fwrite(STDOUT, "Created {$created} users. Skipped {$skipped} empty rows.\n");
if ($errors) {
    fwrite(STDOUT, "Errors:\n");
    foreach ($errors as $msg) {
        fwrite(STDOUT, "- {$msg}\n");
    }
}
