<?php
namespace MoneyPulse;

class Payment
{
    private MoneyPulseClient $client;
    public function __construct(MoneyPulseClient $client) { $this->client = $client; }

    /**
     * POST /api/v1/payments/initiate. Clé d'idempotence générée automatiquement
     * (ou fournie via 'idempotencyKey' / 'idempotency_key') et réutilisée à chaque nouvelle tentative.
     */
    public function create(array $params): array
    {
        $idempotencyKey = $this->client->takeIdempotencyKey($params);
        return $this->client->request('POST', '/api/v1/payments/initiate', $params, $idempotencyKey);
    }

    /** Statut d'un paiement (GET /api/v1/payments/{id}/status). */
    public function retrieve(string $id): array
    {
        return $this->client->request('GET', '/api/v1/payments/' . MoneyPulseClient::segment($id) . '/status');
    }

    /** Liste des paiements (filtres : page, limit, status). */
    public function all(array $filters = []): array
    {
        return $this->client->request('GET', '/api/v1/payments', $filters);
    }
}
