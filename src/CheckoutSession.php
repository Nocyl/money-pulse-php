<?php
namespace MoneyPulse;

/**
 * Sessions de paiement hébergées (POST /api/v1/checkout-sessions, clé secrète).
 * Le montant reste sur votre serveur : redirigez l'acheteur vers $session['url'],
 * qui ne contient que l'identifiant cs_….
 */
class CheckoutSession
{
    private MoneyPulseClient $client;
    public function __construct(MoneyPulseClient $client) { $this->client = $client; }

    /**
     * @param array $params amount, currency, country?, reference?, description?, customer?,
     *                      merchantName?, merchantLogo?, returnUrl?, expiresInMinutes?
     */
    public function create(array $params): array
    {
        return $this->client->request('POST', '/api/v1/checkout-sessions', $params);
    }
}
