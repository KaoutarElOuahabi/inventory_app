<?php
// Command-line only: never run from the browser.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * Run once to import all label IDs from List.xlsx into the inventory_labels table.
 * Run from CLI: php import_labels.php
 */
require_once __DIR__.'/../config.php';

$inventory_id = (int)($argv[1] ?? 0);
if (!$inventory_id) {
    $inventory_id = (int)(db()->query("SELECT id FROM inventories WHERE status='active' ORDER BY id DESC LIMIT 1")->fetchColumn() ?: 0);
}
if (!$inventory_id) {
    die("ERROR: Create and activate an inventory before importing labels.\n");
}

$xlsx = __DIR__.'/List.xlsx';
if (!file_exists($xlsx)) {
    $xlsx = dirname(__DIR__).'/List.xlsx';
}
if (!file_exists($xlsx)) {
    die("ERROR: Place List.xlsx in the project root or db/ folder.\n");
}

require_once __DIR__.'/../vendor/autoload.php'; // PhpSpreadsheet via composer

use PhpOffice\PhpSpreadsheet\IOFactory;

$wb  = IOFactory::load($xlsx);
$total = 0;

foreach ($wb->getAllSheets() as $ws) {
    $title = trim($ws->getTitle());
    // Match area name — "Area  1" → "AREA_1"
    $area_code = strtoupper(preg_replace('/\s+/', '_', trim($title)));

    $st = db()->prepare("SELECT id FROM areas WHERE area_code=?");
    $st->execute([$area_code]);
    $area = $st->fetch();
    if (!$area) {
        echo "  SKIP: area '$area_code' not found in DB\n";
        continue;
    }

    $rows = $ws->toArray();
    array_shift($rows); // skip header

    $ins = db()->prepare("INSERT IGNORE INTO inventory_labels (inventory_id,label_id,area_id) VALUES (?,?,?)");
    $cnt = 0;
    foreach ($rows as $row) {
        $l1 = trim($row[2] ?? '');
        $l2 = trim($row[3] ?? '');
        if ($l1) { $ins->execute([$inventory_id, $l1, $area['id']]); $cnt++; }
        if ($l2) { $ins->execute([$inventory_id, $l2, $area['id']]); $cnt++; }
    }
    echo "  $title: $cnt labels imported\n";
    $total += $cnt;
}
echo "\nTotal: $total labels imported.\n";
