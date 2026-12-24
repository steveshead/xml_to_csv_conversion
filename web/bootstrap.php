<?php
/**
 * Shared setup for every web page and endpoint: access control, security
 * headers, and cleanup of expired converted files (see lib/app.php).
 *
 * Access: if a password is configured, every request must supply it (HTTP
 * Basic auth; any username). Without one, only requests from this machine
 * are served, unless public access is explicitly turned on. See DEPLOY.md.
 */

require __DIR__ . '/../lib/converter.php';
require __DIR__ . '/../lib/app.php';

sendSecurityHeaders();
enforceAccess();
cleanupOldJobs();

function enforceAccess(): void
{
    $config = appConfig();

    if ($config['password'] !== '') {
        if (!hash_equals($config['password'], suppliedPassword())) {
            if (suppliedPassword() !== '') {
                usleep(500000); // slow down password guessing
            }
            header('WWW-Authenticate: Basic realm="XML to CSV Converter", charset="UTF-8"');
            denyAccess(401, 'Password required.');
        }
        return;
    }

    if ($config['public_access'] || isLocalRequest()) {
        return;
    }

    denyAccess(503, 'This converter is not configured for web access yet. '
        . 'Set the APP_PASSWORD environment variable (or PUBLIC_ACCESS=true to allow anyone). See DEPLOY.md.');
}

/** Reads the Basic auth password, including where CGI/FastCGI hides it. */
function suppliedPassword(): string
{
    if (isset($_SERVER['PHP_AUTH_PW'])) {
        return (string)$_SERVER['PHP_AUTH_PW'];
    }
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
        if (!empty($_SERVER[$key]) && stripos($_SERVER[$key], 'basic ') === 0) {
            $decoded = base64_decode(substr($_SERVER[$key], 6), true);
            if ($decoded !== false && strpos($decoded, ':') !== false) {
                return (string)substr($decoded, strpos($decoded, ':') + 1);
            }
        }
    }
    return '';
}

/**
 * True for a request made directly from this machine. A request relayed by
 * a proxy on this machine carries forwarding headers and doesn't count,
 * since the real visitor could be anywhere.
 */
function isLocalRequest(): bool
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!in_array($remote, ['127.0.0.1', '::1'], true)) {
        return false;
    }
    foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_X_REAL_IP'] as $header) {
        if (!empty($_SERVER[$header])) {
            return false;
        }
    }
    return true;
}

function denyAccess(int $status, string $message): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        jsonResponse(['error' => $message], $status);
    }
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message, "\n";
    exit;
}

function sendSecurityHeaders(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; "
        . "style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'");
}

function jsonResponse(array $data, int $status = 200)
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}
