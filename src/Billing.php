<?php
namespace MoneyPulse;

/**
 * Facturation récurrente : abonnements + usage pour les utilisateurs finaux
 * de votre propre application (ex. les vendeurs qui utilisent votre
 * plateforme) -- pas pour Money-Pulse lui-même.
 */
class Billing
{
    private MoneyPulseClient $client;
    public function __construct(MoneyPulseClient $client) { $this->client = $client; }

    public function createPlan(array $params): array
    {
        return $this->client->request('POST', '/api/v1/billing/plans', $params);
    }

    public function listPlans(bool $includeInactive = false): array
    {
        return $this->client->request('GET', '/api/v1/billing/plans', $includeInactive ? ['includeInactive' => 'true'] : []);
    }

    public function deactivatePlan(string $id): array
    {
        return $this->client->request('DELETE', '/api/v1/billing/plans/' . MoneyPulseClient::segment($id));
    }

    public function upsertCustomer(array $params): array
    {
        return $this->client->request('POST', '/api/v1/billing/customers', $params);
    }

    /** Retourne ['subscription' => ..., 'invoice' => ..., 'checkoutUrl' => ...] -- checkoutUrl est le lien de paiement hébergé à présenter à l'utilisateur final (aucun débit automatique n'existe côté Money-Pulse). */
    public function createSubscription(string $billingCustomerId, string $planCode): array
    {
        return $this->client->request('POST', '/api/v1/billing/subscriptions', [
            'billingCustomerId' => $billingCustomerId,
            'planCode' => $planCode,
        ]);
    }

    public function cancelSubscription(string $id, bool $atPeriodEnd = true, ?string $reason = null): array
    {
        return $this->client->request('POST', '/api/v1/billing/subscriptions/' . MoneyPulseClient::segment($id) . '/cancel', [
            'atPeriodEnd' => $atPeriodEnd,
            'reason' => $reason,
        ]);
    }

    /** Enregistre un relevé d'usage (ex. commission sur une vente), agrégé à la prochaine facture de l'abonnement concerné. */
    public function recordUsage(array $params): array
    {
        return $this->client->request('POST', '/api/v1/billing/usage', $params);
    }
}
