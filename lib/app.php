<?php
/**
 * Settings and converted-file storage for the web interface, shared by the
 * web pages (web/) and the scheduled cleanup script (bin/cleanup.php).
 *
 * Each upload becomes a "job": a random-ID folder in the system temp folder
 * holding the generated CSVs and Excel file. The uploaded XML itself is never
 * kept: it's deleted as soon as conversion finishes. Jobs are deleted once
 * they're older than the retention period, and can't be downloaded after
 * that even if the cleanup hasn't run yet.
 */

const DEFAULT_RETENTION_MINUTES = 60;
const MAX_RETENTION_MINUTES = 1440;

/**
 * Settings come from environment variables, or from config.php in the
 * project root for hosts where environment variables are awkward to set.
 * Environment variables win.
 *
 *   APP_PASSWORD / password                   password visitors must enter
 *   PUBLIC_ACCESS / public_access             allow anyone without a password
 *   RETENTION_MINUTES / retention_minutes     how long converted files are kept
 */
function appConfig(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $file = __DIR__ . '/../config.php';
    $fromFile = is_file($file) ? (array)(require $file) : [];

    $password = envValue('APP_PASSWORD');
    $public = envValue('PUBLIC_ACCESS');
    $retention = envValue('RETENTION_MINUTES') ?? ($fromFile['retention_minutes'] ?? DEFAULT_RETENTION_MINUTES);

    $config = [
        'password'          => (string)($password ?? ($fromFile['password'] ?? '')),
        'public_access'     => filter_var($public ?? ($fromFile['public_access'] ?? false), FILTER_VALIDATE_BOOLEAN),
        'retention_minutes' => max(1, min(MAX_RETENTION_MINUTES, (int)$retention ?: DEFAULT_RETENTION_MINUTES)),
    ];
    return $config;
}

function envValue(string $name): ?string
{
    $value = getenv($name);
    if ($value === false && isset($_SERVER[$name])) {
        $value = $_SERVER[$name];
    }
    return ($value === false || $value === '') ? null : (string)$value;
}

function retentionSeconds(): int
{
    return appConfig()['retention_minutes'] * 60;
}

/** "1 hour", "15 minutes", "1 day 2 hours" — for showing the retention period. */
function describeRetention(): string
{
    $minutes = appConfig()['retention_minutes'];
    $parts = [];
    foreach (['day' => 1440, 'hour' => 60, 'minute' => 1] as $unit => $size) {
        $n = intdiv($minutes, $size);
        $minutes %= $size;
        if ($n > 0) {
            $parts[] = $n . ' ' . $unit . ($n === 1 ? '' : 's');
        }
    }
    return implode(' ', $parts);
}

/**
 * The folder holding every job. Only the web server creates it (when the
 * first job starts), so that it belongs to the web server's user: if the
 * cleanup script, which may run as a different user such as root, created
 * it, the web server couldn't add jobs to it.
 */
function jobsRoot(bool $create = false): string
{
    $root = sys_get_temp_dir() . '/xml-to-csv-jobs';
    if ($create && !is_dir($root)) {
        @mkdir($root, 0700, true);
    }
    return $root;
}

function createJob(): array
{
    $id = bin2hex(random_bytes(16));
    $dir = jobsRoot(true) . '/' . $id;
    if (!@mkdir($dir, 0700)) {
        throw new RuntimeException('Could not create a folder for the converted files.');
    }
    // Remember when the job started: the folder's own modification time
    // changes whenever a file is added, e.g. when a zip is built later.
    file_put_contents($dir . '/.created', (string)time());
    return [$id, $dir];
}

/** Returns the folder for a valid, unexpired job ID, or null. */
function jobDir(string $id): ?string
{
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) {
        return null;
    }
    $dir = jobsRoot() . '/' . $id;
    if (!is_dir($dir)) {
        return null;
    }
    if (jobExpired($dir)) {
        deleteDir($dir);
        return null;
    }
    return $dir;
}

function jobExpired(string $dir): bool
{
    $created = trim((string)@file_get_contents($dir . '/.created'));
    $started = ctype_digit((string)$created) ? (int)$created : (int)@filemtime($dir);
    return $started < time() - retentionSeconds();
}

/** Deletes a folder and everything in it, dotfiles included. */
function deleteDir(string $dir)
{
    foreach (@scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        is_dir($path) && !is_link($path) ? deleteDir($path) : @unlink($path);
    }
    @rmdir($dir);
}

/** Deletes every expired job. Returns how many were deleted. */
function cleanupOldJobs(): int
{
    $deleted = 0;
    foreach (glob(jobsRoot() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (preg_match('/^[a-f0-9]{32}$/', basename($dir)) && jobExpired($dir)) {
            deleteDir($dir);
            $deleted++;
        }
    }
    return $deleted;
}
