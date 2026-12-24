<?php
/**
 * POST one XML file as multipart field "file", plus "attributes=1" to export
 * XML attributes as columns. Converts it and responds with JSON describing
 * the generated CSVs, including the first few rows of each for previewing:
 *   { id, source, files: [{ name, tag, count, size, preview: [[...], ...] }] }
 * preview[0] is the header row.
 */

require __DIR__ . '/bootstrap.php';

const PREVIEW_ROWS = 5;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => 'POST an XML file to this endpoint.'], 405);
}

cleanupOldJobs();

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

[$id, $dir] = createJob();

try {
    set_time_limit(0);
    $results = convertXmlToCsv($upload['tmp_name'], $dir, $base, !empty($_POST['attributes']));
} catch (RuntimeException $e) {
    deleteDir($dir);
    jsonResponse(['error' => $e->getMessage()], 422);
} finally {
    @unlink($upload['tmp_name']);
}

if (empty($results)) {
    deleteDir($dir);
    jsonResponse(['error' => 'No repeating records were found in this XML, so there was nothing to convert.'], 422);
}

$files = [];
foreach ($results as $tag => $result) {
    $files[] = [
        'name'    => basename($result['path']),
        'tag'     => $tag,
        'count'   => $result['count'],
        'size'    => filesize($result['path']),
        'preview' => readPreview($result['path'], PREVIEW_ROWS + 1),
    ];
}

jsonResponse(['id' => $id, 'source' => $originalName, 'files' => $files]);

/** Returns the first $lines rows of a CSV (header included). */
function readPreview(string $path, int $lines): array
{
    $rows = [];
    $fh = fopen($path, 'r');
    while (count($rows) < $lines && ($row = fgetcsv($fh, 0, ',', '"', '\\')) !== false) {
        $rows[] = $row;
    }
    fclose($fh);
    return $rows;
}
