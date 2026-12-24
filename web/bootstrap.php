<?php
/**
 * Shared setup for the web endpoints: job storage and cleanup.
 *
 * Each upload becomes a "job": a random-ID directory under the system temp
 * dir holding the generated CSVs. Jobs are deleted after JOB_TTL_SECONDS,
 * since the output may contain sensitive member data.
 */

require __DIR__ . '/../lib/converter.php';

const JOB_TTL_SECONDS = 3600;

function jobsRoot(): string
{
    $root = sys_get_temp_dir() . '/xml-to-csv-jobs';
    if (!is_dir($root)) {
        mkdir($root, 0700, true);
    }
    return $root;
}

/** Returns the job directory for a valid ID, or null. */
function jobDir(string $id): ?string
{
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
        return null;
    }
    $dir = jobsRoot() . '/' . $id;
    return is_dir($dir) ? $dir : null;
}

function createJob(): array
{
    $id = bin2hex(random_bytes(16));
    $dir = jobsRoot() . '/' . $id;
    mkdir($dir, 0700);
    return [$id, $dir];
}

function deleteDir(string $dir): void
{
    foreach (glob($dir . '/*') ?: [] as $file) {
        is_dir($file) ? deleteDir($file) : unlink($file);
    }
    @rmdir($dir);
}

function cleanupOldJobs(): void
{
    foreach (glob(jobsRoot() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (filemtime($dir) < time() - JOB_TTL_SECONDS) {
            deleteDir($dir);
        }
    }
}

function jsonResponse(array $data, int $status = 200)
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}
