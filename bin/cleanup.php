<?php
// Deletes converted files older than the retention period (RETENTION_MINUTES,
// default 60). The web interface also cleans up on every request; run this on
// a schedule so files go on time even when nobody visits, for example every
// five minutes from cron:
//
//   */5 * * * * php /path/to/project/bin/cleanup.php
//
// The Docker image runs it every minute by itself. Add --verbose to print
// how many folders were deleted.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../lib/app.php';

$deleted = cleanupOldJobs();
if (in_array('--verbose', $argv, true) || in_array('-v', $argv, true)) {
    echo "Deleted $deleted expired job(s) older than " . describeRetention() . ".\n";
}
