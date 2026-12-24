<?php
/**
 * POST one XML file as multipart field "file". Optional fields, each "1" to
 * turn on: "attributes", "nested", "protect_formulas" (see convertXml()).
 *
 * Converts it and responds with JSON describing the generated files,
 * including the first few rows of each CSV for previewing:
 *   { id, source, files: [{ name, tag, count, size, preview: [[...], ...] }],
 *     xlsx: { name, size } | null, warnings: [...], expires_in_minutes }
 * preview[0] is the header row. An Excel workbook is made whenever PHP's
 * zip extension is available.
 *
 * The uploaded XML is deleted as soon as conversion finishes, successful or
 * not. The converted files are deleted after the retention period.
 */

require __DIR__ . '/bootstrap.php';

const PREVIEW_ROWS = 5;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'POST an XML file to this endpoint.'], 405);
}

// When the body exceeds post_max_size PHP silently drops it, leaving $_FILES empty.
if (empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    jsonResponse(['error' => 'File is larger than the server allows (post_max_size = '
        . ini_get('post_max_size') . ').'], 413);
}

$upload = $_FILES['file'] ?? null;
if ($upload === null || is_array($upload['error'])) {
    jsonResponse(['error' => 'No file uploaded.'], 400);
}

$uploadErrors = [
    UPLOAD_ERR_INI_SIZE   => 'File is larger than the server allows (upload_max_filesize = ' . ini_get('upload_max_filesize') . ').',
    UPLOAD_ERR_FORM_SIZE  => 'File is too large.',
    UPLOAD_ERR_PARTIAL    => 'The upload was interrupted. Please try again.',
    UPLOAD_ERR_NO_FILE    => 'No file uploaded.',
    UPLOAD_ERR_NO_TMP_DIR => 'Server is missing a temp folder.',
    UPLOAD_ERR_CANT_WRITE => 'Server could not save the upload.',
];
if ($upload['error'] !== UPLOAD_ERR_OK) {
    jsonResponse(['error' => $uploadErrors[$upload['error']] ?? 'Upload failed.'], 400);
}

$originalName = basename($upload['name']);
$base = preg_replace('/[^A-Za-z0-9._-]/', '_', pathinfo($originalName, PATHINFO_FILENAME)) ?: 'converted';

$options = [
    'attributes'       => !empty($_POST['attributes']),
    'nested'           => !empty($_POST['nested']),
    'protect_formulas' => !empty($_POST['protect_formulas']),
    'xlsx'             => class_exists('ZipArchive'),
];

$dir = null;
$error = null;
try {
    set_time_limit(0);
    list($id, $dir) = createJob();
    $result = convertXml($upload['tmp_name'], $dir, $base, $options);
    if (empty($result['tables'])) {
        $error = 'No repeating records were found in this XML, so there was nothing to convert.';
    }
} catch (RuntimeException $e) {
    $error = $e->getMessage();
}

// Never keep the uploaded XML. (PHP would also remove it when the request
// ends, but there's no reason to wait.)
@unlink($upload['tmp_name']);

if ($error !== null) {
    if ($dir !== null) {
        deleteDir($dir);
    }
    jsonResponse(['error' => $error], 422);
}

$files = [];
foreach ($result['tables'] as $tag => $table) {
    $files[] = [
        'name'    => basename($table['path']),
        'tag'     => $tag,
        'count'   => $table['count'],
        'size'    => filesize($table['path']),
        'preview' => readPreview($table['path'], PREVIEW_ROWS + 1),
    ];
}

jsonResponse([
    'id'                 => $id,
    'source'             => $originalName,
    'files'              => $files,
    'xlsx'               => $result['xlsx'] === null ? null
        : ['name' => basename($result['xlsx']), 'size' => filesize($result['xlsx'])],
    'warnings'           => $result['warnings'],
    'expires_in_minutes' => appConfig()['retention_minutes'],
]);

/** Returns the first $lines rows of a CSV (header included). */
function readPreview(string $path, int $lines): array
{
    $rows = [];
    $fh = fopen($path, 'r');
    while (count($rows) < $lines && ($row = fgetcsv($fh, 0, ',', '"', CSV_ESCAPE)) !== false) {
        $rows[] = $row;
    }
    fclose($fh);
    return $rows;
}
