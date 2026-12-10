<?php
namespace MoneyPulse;

/** Remboursements. Jamais relancés automatiquement (pas d'idempotence côté API sur cette route). */
class Refund
{
    private MoneyPulseClient $client;
    public function __construct(MoneyPulseClient $client) { $this->client = $client; }

    /** @param array $params paymentId (ou payment_id / transactionId), amount?, reason? */
    public function create(array $params): array
    {
        $paymentId = $params['paymentId'] ?? $params['payment_id'] ?? $params['transactionId'] ?? null;
        if ($paymentId === null || $paymentId === '') {
            throw new MoneyPulseException('paymentId is required.', 400, 'validation_error');
        }
        $body = ['paymentId' => (string) $paymentId];
        if (isset($params['amount'])) {
            $body['amount'] = $params['amount'];
        }
        if (isset($params['reason'])) {
            $body['reason'] = $params['reason'];
        }
        return $this->client->request('POST', '/api/v1/refunds', $body);
    }

    public function retrieve(string $id): array
    {
        return $this->client->request('GET', '/api/v1/refunds/' . MoneyPulseClient::segment($id));
    }

    public function all(array $filters = []): array
    {
        return $this->client->request('GET', '/api/v1/refunds', $filters);
    }
}
