<?php
/**
 * GET ?id=<job>&file=<name.csv>  -> download one CSV
 * GET ?id=<job>&all=1            -> download every CSV in the job as a .zip
 * GET ?id=<job>&xlsx=1           -> download the Excel workbook
 * POST ?id=<job>&delete=1        -> delete the job's files now
 */

require __DIR__ . '/bootstrap.php';

$dir = jobDir($_GET['id'] ?? '');
if ($dir === null) {
    http_response_code(404);
    exit('This download has expired or does not exist. Please convert the file again.');
}

if (isset($_GET['delete']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    deleteDir($dir);
    jsonResponse(['deleted' => true]);
}

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (isset($_GET['all'])) {
    if (!class_exists('ZipArchive')) {
        http_response_code(501);
        exit('Zip downloads need PHP\'s zip extension. Download the CSVs one at a time instead.');
    }
    $csvs = glob($dir . '/*.csv') ?: [];
    $zipPath = $dir . '/all.zip';
    if (!is_file($zipPath)) {
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($csvs as $csv) {
            $zip->addFile($csv, basename($csv));
        }
        $zip->close();
    }
    $zipName = preg_replace('/\.[^.]+\.csv$/', '', basename($csvs[0] ?? 'converted')) . '.csv.zip';
    sendFile($zipPath, $zipName, 'application/zip');
}

if (isset($_GET['xlsx'])) {
    $workbooks = glob($dir . '/*.xlsx') ?: [];
    if (empty($workbooks)) {
        http_response_code(404);
        exit('There is no Excel file for this conversion.');
    }
    sendFile($workbooks[0], basename($workbooks[0]), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
}

$name = basename($_GET['file'] ?? '');
$path = $dir . '/' . $name;
if ($name === '' || substr($name, -4) !== '.csv' || !is_file($path)) {
    http_response_code(404);
    exit('File not found.');
}
sendFile($path, $name, 'text/csv');

function sendFile(string $path, string $downloadName, string $type)
{
    header('Content-Type: ' . $type);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . addcslashes($downloadName, '"\\') . '"');
    readfile($path);
    exit;
}
