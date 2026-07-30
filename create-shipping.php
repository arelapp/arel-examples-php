<?php

declare(strict_types=1);

/**
 * Parcours complet : vérifier le compte → devis → créer → télécharger le PDF.
 *
 * Usage :
 *   cp .env.example .env
 *   composer install
 *   php create-shipping.php
 *
 * Attention : pas de sandbox. Un appel réussi crée un bordereau réel.
 */

require __DIR__ . '/vendor/autoload.php';

use Arel\ArelApiError;
use Arel\ArelRetryableError;
use Arel\Client;
use Dotenv\Dotenv;

$dotenv = Dotenv::createImmutable(__DIR__);
$dotenv->safeLoad();
$dotenv->required(['AREL_API_KEY', 'AREL_CLIENT_ID']);

$client = new Client($_ENV['AREL_API_KEY'], $_ENV['AREL_CLIENT_ID']);

function withRetry(callable $fn, int $attempts = 3, int $delayMs = 1000): mixed
{
    $last = null;
    for ($i = 0; $i < $attempts; $i++) {
        try {
            return $fn();
        } catch (ArelRetryableError $err) {
            $last = $err;
            fwrite(STDERR, 'Tentative ' . ($i + 1) . "/{$attempts} échouée ({$err->getMessage()}), nouvel essai…\n");
            usleep($delayMs * 1000 * ($i + 1));
        }
    }
    throw $last;
}

function handleCreateError(ArelApiError $err): never
{
    $slug = $err->error;
    match ($slug) {
        'PICKUP_ADDRESS_REQUIRED' => throw new RuntimeException(
            '403 PICKUP_ADDRESS_REQUIRED — PUT /shipping/pickup-address puis rejouez.'
        ),
        'CLIENT_TYPE_REQUIRED', 'CONTRACT_SIGNATURE_REQUIRED', 'ACCOUNT_SUSPENDED' => throw new RuntimeException(
            "403 {$slug} — blocage compte, action humaine au dashboard."
        ),
        'INSUFFICIENT_BALANCE' => throw new RuntimeException(
            '403 INSUFFICIENT_BALANCE — solde ' . ($err->body['currentBalance'] ?? '?') . ' EUR.'
        ),
        'IDEMPOTENCY_KEY_CONFLICT' => throw new RuntimeException(
            '409 IDEMPOTENCY_KEY_CONFLICT — régénérez une clé UUIDv4.'
        ),
        default => throw isset($err->body['errors']) && is_array($err->body['errors'])
            ? new RuntimeException('400 champs invalides : ' . json_encode($err->body['errors']))
            : $err,
    };
}

try {
    // 1. Vérifier le compte
    $accountRes = $client->getAccount();
    $account = $accountRes['data']['account'];

    echo "Compte : {$account['company']} ({$account['clientId']})\n";
    echo 'Contrat signé : ' . (($account['contractStatus']['signed'] ?? false) ? 'true' : 'false') . "\n";
    echo 'Adresse d\'enlèvement : ' . (($account['pickupAddressConfigured'] ?? false) ? 'true' : 'false') . "\n";
    echo "Statut : {$account['accountStatus']}\n";

    if (!Client::isAccountReady($account)) {
        $code = $account['contractStatus']['code'] ?? null;
        if (in_array($code, ['CLIENT_TYPE_REQUIRED', 'CONTRACT_SIGNATURE_REQUIRED'], true)) {
            throw new RuntimeException("{$code} — action humaine requise sur partner.arelpro.com.");
        }
        if (!($account['pickupAddressConfigured'] ?? false)) {
            echo "Adresse d'enlèvement absente — configuration via l'API…\n";
            $client->setPickupAddress([
                'street' => '10 Rue du Depot',
                'city' => 'Paris',
                'postalCode' => '75011',
                'country' => 'France',
            ]);
            echo "Adresse configurée.\n";
        } elseif (($account['accountStatus'] ?? '') === 'suspended') {
            throw new RuntimeException('ACCOUNT_SUSPENDED — régularisation via le dashboard.');
        }
    }

    // 2. Devis
    $rate = $client->getRates(2.5)['data']['rate'];
    echo "Tarif pour 2,5 kg : {$rate['price']} {$rate['currency']}\n";

    // 3. Clé d'idempotence — générée UNE FOIS, persistée AVANT l'appel en prod
    $idempotencyKey = sprintf(
        '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        random_int(0, 0xffff),
        random_int(0, 0xffff),
        random_int(0, 0xffff),
        random_int(0, 0x0fff) | 0x4000,
        random_int(0, 0x3fff) | 0x8000,
        random_int(0, 0xffff),
        random_int(0, 0xffff),
        random_int(0, 0xffff),
    );
    echo "Clé d'idempotence : {$idempotencyKey}\n";

    $payload = [
        'deliveryAddress' => [
            'recipientName' => 'Jean Dupont',
            'street' => '123 Rue de la République',
            'city' => 'Paris',
            'postalCode' => '75001',
            'phoneNumber' => '+33612345678',
        ],
        'parcelDetails' => [
            'weight' => 2.5,
            'nature' => 'Vêtements',
        ],
        'externalReference' => [
            'orderId' => 'CMD-DEMO-' . (int) (microtime(true) * 1000),
        ],
    ];

    // 4. Création — accepter 200 (rejeu) et 201 (créé)
    try {
        $created = withRetry(fn () => $client->createShipping($payload, $idempotencyKey));
    } catch (ArelApiError $err) {
        handleCreateError($err);
    }

    $shipping = $created['data']['shipping'];
    $replay = $created['status'] === 200 || ($created['data']['idempotent'] ?? false) === true;

    echo $replay ? "Bordereau déjà existant (rejeu idempotent)\n" : "Bordereau créé\n";
    echo "  Référence : {$shipping['referenceNumber']}\n";
    echo "  ID        : {$shipping['_id']}\n";
    echo "  Statut    : {$shipping['status']}\n";
    echo "  Prix      : {$shipping['price']} EUR\n";

    // 5. PDF — suivre downloadUrl VERBATIM
    $link = $client->downloadLink($shipping['_id'])['data'];
    echo "PDF : {$link['downloadUrl']}\n";
    echo "Nom d'affichage : {$link['filename']}\n";

    $pdf = file_get_contents($link['downloadUrl']);
    if ($pdf === false) {
        throw new RuntimeException('Téléchargement PDF échoué.');
    }

    $filename = $link['filename'] ?? "bordereau_{$shipping['referenceNumber']}.pdf";
    file_put_contents($filename, $pdf);
    echo "Étiquette enregistrée : {$filename}\n";

    echo "\nPour annuler ce test :\n";
    echo "  curl -X PUT \"https://api.arelpro.com/pro/api/v1/shipping/{$shipping['_id']}/cancel\" \\\n";
    echo "    -H \"Authorization: Bearer \$AREL_API_KEY\" \\\n";
    echo "    -H \"X-Client-Id: \$AREL_CLIENT_ID\"\n";
} catch (Throwable $err) {
    fwrite(STDERR, "\nErreur : {$err->getMessage()}\n");
    exit(1);
}
