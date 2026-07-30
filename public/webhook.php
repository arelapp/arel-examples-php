<?php

declare(strict_types=1);

/**
 * Endpoint webhook Arel Pro — vérification de signature type Stripe.
 *
 * signature = HMAC_SHA256(secret, X-Arel-Timestamp + "." + corps_brut)
 *
 * Points critiques :
 * 1. Signer le corps brut (php://input), avant tout parsing JSON
 * 2. Utiliser l'en-tête X-Arel-Timestamp, PAS le champ timestamp du JSON
 * 3. Répondre 200 AVANT de traiter (timeout Arel = 5 s)
 * 4. Dédupliquer sur data.id + event, JAMAIS sur la signature
 *
 * Usage :
 *   composer install && cp .env.example .env
 *   php -S localhost:4242 -t public
 *   # ngrok http 4242
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Dotenv\Dotenv;

$dotenv = Dotenv::createImmutable(dirname(__DIR__));
$dotenv->safeLoad();

$secret = $_ENV['AREL_WEBHOOK_SECRET'] ?? '';
if ($secret === '') {
    http_response_code(500);
    echo 'AREL_WEBHOOK_SECRET manquant';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_SERVER['REQUEST_URI'] ?? '') === '/health') {
    header('Content-Type: application/json');
    echo json_encode(['ok' => true]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

$rawBody = file_get_contents('php://input');
if ($rawBody === false) {
    http_response_code(400);
    exit;
}

$timestamp = $_SERVER['HTTP_X_AREL_TIMESTAMP'] ?? '';
$signature = $_SERVER['HTTP_X_AREL_SIGNATURE'] ?? '';

if (!verifyArelSignature($rawBody, $timestamp, $signature, $secret)) {
    error_log('Signature invalide');
    http_response_code(401);
    exit;
}

// Accusé de réception immédiat
http_response_code(200);
header('Content-Length: 0');
// Flush la réponse avant le traitement
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    ignore_user_abort(true);
    if (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
}

$event = json_decode($rawBody, true);
if (!is_array($event)) {
    error_log('Corps illisible');
    exit;
}

// Déduplication fichier (remplacez par Redis / DB en production)
$dedupeDir = sys_get_temp_dir() . '/arel-webhooks';
if (!is_dir($dedupeDir)) {
    mkdir($dedupeDir, 0700, true);
}
$dedupeKey = ($event['data']['id'] ?? '') . ':' . ($event['event'] ?? '');
$dedupeFile = $dedupeDir . '/' . hash('sha256', $dedupeKey);
if (file_exists($dedupeFile)) {
    error_log('Doublon ignoré : ' . $dedupeKey);
    exit;
}
touch($dedupeFile);

$data = $event['data'] ?? [];
$name = $event['event'] ?? '';

switch ($name) {
    case 'shipping.created':
        error_log('Créé : ' . ($data['referenceNumber'] ?? '') . ' → ' . ($data['status'] ?? ''));
        break;
    case 'shipping.assigned':
        // deliverer.name / phoneNumber sont toujours null dans les webhooks
        error_log('Assigné : ' . ($data['referenceNumber'] ?? '') . ' livreur ' . ($data['deliverer']['id'] ?? ''));
        break;
    case 'shipping.picked_up':
        error_log('Enlevé : ' . ($data['referenceNumber'] ?? ''));
        break;
    case 'shipping.delivered':
        error_log('Livré : ' . ($data['referenceNumber'] ?? '') . ' order ' . ($data['externalReference']['orderId'] ?? ''));
        break;
    case 'shipping.cancelled':
        error_log('Annulé : ' . ($data['referenceNumber'] ?? ''));
        break;
    default:
        error_log('Événement : ' . $name);
}

function verifyArelSignature(string $rawBody, string $timestamp, string $signature, string $secret): bool
{
    if ($timestamp === '' || $signature === '') {
        return false;
    }

    $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    $received = str_starts_with($signature, 'sha256=')
        ? substr($signature, 7)
        : $signature;

    return hash_equals($expected, $received);
}
