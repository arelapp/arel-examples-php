<?php

declare(strict_types=1);

namespace Arel;

/**
 * Client HTTP minimal pour l'API Arel Pro.
 *
 * - Authentification : Bearer + X-Client-Id
 * - 5xx et 429 = erreurs rejouables
 * - Branchement sur le slug `error`, jamais sur `message`
 *
 * Doc : https://arelpro.com/docs
 */
final class Client
{
    private const BASE_URL = 'https://api.arelpro.com/pro/api/v1';

    public function __construct(
        private readonly string $apiKey,
        private readonly string $clientId,
    ) {
        if ($apiKey === '' || $clientId === '') {
            throw new \InvalidArgumentException('AREL_API_KEY et AREL_CLIENT_ID sont requis.');
        }
    }

    /**
     * @return array{ok: true, status: int, data: array<string, mixed>}
     */
    public function request(
        string $method,
        string $path,
        ?array $body = null,
        ?string $idempotencyKey = null,
    ): array {
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'X-Client-Id: ' . $this->clientId,
            'Accept: application/json',
        ];

        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($idempotencyKey !== null) {
            $headers[] = 'X-Idempotency-Key: ' . $idempotencyKey;
        }

        $ch = curl_init(self::BASE_URL . $path);
        if ($ch === false) {
            throw new \RuntimeException('Impossible d\'initialiser cURL.');
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HEADER => true,
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new ArelRetryableError('Erreur réseau : ' . $err);
        }

        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $responseBody = substr((string) $raw, $headerSize);

        if ($status >= 500) {
            throw new ArelRetryableError("HTTP {$status} — panne serveur");
        }

        if ($status === 429) {
            $quota = json_decode($responseBody, true) ?: [];
            $window = $quota['window'] ?? 'inconnu';
            throw new ArelRetryableError("429 — quota {$window} atteint");
        }

        /** @var array<string, mixed> $data */
        $data = json_decode($responseBody, true) ?: [];

        // 200 et 201 sont tous deux des succès
        if ($status >= 200 && $status < 300) {
            return ['ok' => true, 'status' => $status, 'data' => $data];
        }

        throw new ArelApiError($status, $data);
    }

    public function getAccount(): array
    {
        return $this->request('GET', '/account');
    }

    public function getRates(float $weight): array
    {
        return $this->request('POST', '/rates', ['weight' => $weight]);
    }

    public function setPickupAddress(array $address): array
    {
        return $this->request('PUT', '/shipping/pickup-address', $address);
    }

    public function createShipping(array $payload, string $idempotencyKey): array
    {
        return $this->request('POST', '/shipping', $payload, $idempotencyKey);
    }

    public function downloadLink(string $id): array
    {
        return $this->request('POST', "/shipping/{$id}/download-link");
    }

    public function cancelShipping(string $id): array
    {
        return $this->request('PUT', "/shipping/{$id}/cancel");
    }

    /** @param array<string, mixed> $account */
    public static function isAccountReady(array $account): bool
    {
        $contract = $account['contractStatus'] ?? [];
        return ($contract['signed'] ?? false) === true
            && ($account['pickupAddressConfigured'] ?? false) === true
            && ($account['accountStatus'] ?? '') !== 'suspended';
    }
}

final class ArelRetryableError extends \RuntimeException
{
}

final class ArelApiError extends \RuntimeException
{
    public readonly ?string $error;

    /** @param array<string, mixed> $body */
    public function __construct(
        public readonly int $status,
        public readonly array $body,
    ) {
        parent::__construct((string) ($body['message'] ?? "HTTP {$status}"));
        $this->error = isset($body['error']) ? (string) $body['error'] : null;
    }
}
