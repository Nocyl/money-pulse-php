<?php
namespace MoneyPulse;

class Payout
{
    private MoneyPulseClient $client;
    public function __construct(MoneyPulseClient $client) { $this->client = $client; }

    /**
     * POST /api/v1/payments/payouts/initiate (route qui lit bien `recipient`).
     * recipient : phone, firstName, lastName (ou email, accountNumber, bankCode).
     */
    public function create(array $params): array
    {
        $idempotencyKey = $this->client->takeIdempotencyKey($params);
        return $this->client->request('POST', '/api/v1/payments/payouts/initiate', $params, $idempotencyKey);
    }

    /** Statut d'un virement (GET /api/v1/payouts/{id}/status). */
    public function retrieve(string $id): array
    {
        return $this->client->request('GET', '/api/v1/payouts/' . MoneyPulseClient::segment($id) . '/status');
    }

    public function all(array $filters = []): array
    {
        return $this->client->request('GET', '/api/v1/payouts', $filters);
    }
}
