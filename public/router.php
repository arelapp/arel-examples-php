<?php

declare(strict_types=1);

/**
 * Routeur pour le serveur intégré PHP :
 *   php -S localhost:4242 -t public public/router.php
 */

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($uri === '/webhooks/arel' || $uri === '/health') {
    require __DIR__ . '/webhook.php';
    return true;
}

http_response_code(404);
echo 'Not found';
return true;
