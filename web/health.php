<?php
/**
 * Health check for hosting platforms: answers "ok" without a password so a
 * load balancer can tell the app is running. Reveals nothing else.
 */
header('Content-Type: text/plain');
header('Cache-Control: no-store');
echo "ok\n";
