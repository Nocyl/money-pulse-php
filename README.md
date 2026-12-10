# Money-Pulse PHP SDK

Official PHP SDK for [Money-Pulse](https://money-pulse.org). Compatible with **PHP 7.4+**, Laravel, Symfony, WordPress / WooCommerce.

> **Serveur uniquement.** Le client utilise votre clé **secrète** (`mp_live_sk_…` en production, `mp_test_sk_…` en test). Ne la mettez jamais dans une page web, dans du JavaScript ni dans une application mobile. La clé publique (`mp_…_pk_…`) sert seulement à la page de paiement et est refusée ici.

## Installation

```bash
composer require money-pulse/money-pulse-php
```

## Quick Start

```php
<?php
require 'vendor/autoload.php';

use MoneyPulse\MoneyPulseClient;

$client = new MoneyPulseClient(getenv('MP_SECRET_KEY'));

// Recommandé : session de paiement hébergée. Le montant reste sur votre serveur,
// l'adresse ne contient que l'identifiant cs_….
$session = $client->checkoutSessions->create([
    'amount'    => 10000,
    'currency'  => 'XOF',
    'reference' => 'CMD-4521',
    'returnUrl' => 'https://votre-site.com/merci', // domaine déclaré dans votre application
]);
header('Location: ' . $session['url']);
exit; // header() n'arrête pas le script

// Ou paiement direct
$payment = $client->payments->create([
    'amount'       => 10000,
    'currency'     => 'XOF',
    'country'      => 'CI',
    'customer'     => ['email' => 'client@email.com', 'phone' => '+22507000000'],
    'callback_url' => 'https://votre-site.com/webhook',
]);

// $payment['transactionId'] : à enregistrer avec votre commande
// $payment['checkoutUrl']   : page de paiement, si la méthode en utilise une
if (!empty($payment['checkoutUrl'])) {
    header('Location: ' . $payment['checkoutUrl']);
}
```

## Payouts (transferts sortants)

```php
$payout = $client->payouts->create([
    'amount'    => 50000,
    'currency'  => 'XOF',
    'country'   => 'CI',
    'recipient' => [
        'phone'     => '+22507000000',
        'firstName' => 'Jean',
        'lastName'  => 'Kouassi',
    ],
    'methodCode'  => 'orange_ci',
    'description' => 'Retrait marchand #4521',
]);

$status = $client->payouts->retrieve($payout['payoutId']); // GET /payouts/{id}/status
```

## Remboursements

```php
$client->refunds->create(['paymentId' => 'tx_…', 'amount' => 5000, 'reason' => 'Article retourné']);
```

Les remboursements ne sont **jamais** relancés automatiquement : après une erreur réseau, vérifiez avec `$client->refunds->all()` avant de réessayer.

## Idempotence

Chaque appel à `payments->create()` ou `payouts->create()` génère automatiquement
une clé d'idempotence, réutilisée par les nouvelles tentatives **automatiques** du SDK
pendant cet appel. Un **nouvel** appel de votre part génère une **nouvelle** clé : si
la première opération a été acceptée mais que la réponse s'est perdue, vous en créeriez
une seconde. Avant de relancer vous-même après `network_error`, soit vous réutilisez la
même clé (enregistrée avec votre commande), soit vous vérifiez d'abord l'état de la
première opération (`payments->all()`, `payouts->all()`). Pour fournir cette clé,
passez `idempotency_key` (ou `idempotencyKey`) ; elle est envoyée dans l'en-tête `Idempotency-Key`, jamais dans le corps :

```php
$payment = $client->payments->create([
    'amount'          => 10000,
    'currency'        => 'XOF',
    'country'         => 'CI',
    'customer'        => ['phone' => '+22507000000'],
    'idempotency_key' => 'order-4521-attempt-1',
]);
```

## Webhooks — vérification de signature (HMAC SHA-256)

Money-Pulse signe chaque webhook avec votre `webhook_secret` (visible dans le dashboard).
**Toujours vérifier la signature** avant de traiter le payload.

Le payload reçu a la forme suivante :
```json
{
  "event": "payment.succeeded",
  "created": 1755000000000,
  "data": {
    "transactionId": "tx_xxx",
    "status": "completed",
    "amount": 10000,
    "currency": "XOF",
    "netAmount": 9800,
    "fee": 200
  }
}
```

```php
<?php
use MoneyPulse\Webhook;
use MoneyPulse\MoneyPulseException;

$payload   = file_get_contents('php://input');           // corps BRUT
$signature = $_SERVER['HTTP_X_MONEYPULSE_SIGNATURE'] ?? null;

try {
    // Refuse aussi un secret vide (sinon n'importe qui pourrait signer).
    $event = Webhook::constructEvent($payload, $signature, getenv('MP_WEBHOOK_SECRET'));
} catch (MoneyPulseException $e) {
    http_response_code(401);
    exit('Signature invalide');
}
// Ignorez une livraison déjà traitée : $_SERVER['HTTP_X_MONEYPULSE_DELIVERY_ID']

switch ($event['event']) {
    case 'payment.succeeded':
        $transactionId = $event['data']['transactionId'];
        // → retrouver la commande par $transactionId, vérifier montant ET devise, puis la marquer payée
        break;
    case 'payment.failed':
        // → notifier le client
        break;
}
http_response_code(200);
echo 'OK';
```

Le webhook ne transmet que `transactionId` pour identifier l'opération — associez-le
à votre commande dès la création du paiement, plutôt que de compter sur des métadonnées
en retour.

## Exemple Laravel (route + middleware + controller)

**`routes/api.php`**

```php
use App\Http\Controllers\MoneyPulseWebhookController;

Route::post('/webhooks/money-pulse', [MoneyPulseWebhookController::class, 'handle'])
     ->middleware('moneypulse.signature');
```

**`app/Http/Middleware/VerifyMoneyPulseSignature.php`**

```php
<?php
namespace App\Http\Middleware;

use Closure;

class VerifyMoneyPulseSignature
{
    public function handle($request, Closure $next)
    {
        $ok = \MoneyPulse\Webhook::verifySignature(
            $request->getContent(),
            $request->header('X-MoneyPulse-Signature'),
            (string) config('services.moneypulse.webhook_secret')
        );

        if (!$ok) {
            abort(401, 'Invalid Money-Pulse signature');
        }
        return $next($request);
    }
}
```

**`app/Http/Controllers/MoneyPulseWebhookController.php`**

```php
<?php
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Order;

class MoneyPulseWebhookController extends Controller
{
    public function handle(Request $request)
    {
        $event = $request->json()->all();

        if ($event['event'] === 'payment.succeeded') {
            $transactionId = $event['data']['transactionId'];
            // Vérifiez aussi que montant et devise correspondent à la commande.
            Order::where('money_pulse_transaction_id', $transactionId)->update([
                'status'      => 'paid',
                'paid_amount' => $event['data']['amount'],
                'paid_at'     => now(),
            ]);
        }

        return response()->json(['received' => true]);
    }
}
```

**Initier un paiement depuis un controller Laravel :**

```php
use MoneyPulse\MoneyPulseClient;

public function checkout(Order $order)
{
    $client = new MoneyPulseClient(config('services.moneypulse.secret_key'));
    $payment = $client->payments->create([
        'amount'       => $order->total,
        'currency'     => 'XOF',
        'country'      => 'CI',
        'customer'     => ['email' => $order->customer_email, 'phone' => $order->customer_phone],
        'callback_url' => route('webhooks.moneypulse'),
        'return_url'   => route('orders.success', $order),
    ]);

    $order->update(['money_pulse_transaction_id' => $payment['transactionId']]);

    return redirect($payment['checkoutUrl']);
}
```

## Exemple WordPress / WooCommerce

Créez `wp-content/plugins/money-pulse/money-pulse.php` :

```php
<?php
/*
Plugin Name: Money-Pulse for WooCommerce
*/
defined('ABSPATH') || exit;

// Chargé ici (portée du plugin) : le gestionnaire de webhook en a besoin aussi.
require_once __DIR__ . '/vendor/autoload.php';

add_action('plugins_loaded', function () {
    if (!class_exists('WC_Payment_Gateway')) return;

    class WC_MoneyPulse_Gateway extends WC_Payment_Gateway {
        public function __construct() {
            $this->id = 'moneypulse';
            $this->method_title = 'Money-Pulse';
            $this->title = 'Mobile Money & Cartes';
            $this->has_fields = false;
            $this->init_form_fields();
            $this->init_settings();
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        }

        public function init_form_fields() {
            $this->form_fields = [
                'enabled'        => ['title' => 'Activer', 'type' => 'checkbox', 'default' => 'yes'],
                'api_key'        => ['title' => 'Clé API secrète (mp_live_sk_…)', 'type' => 'password'],
                'webhook_secret' => ['title' => 'Webhook secret', 'type' => 'password'],
            ];
        }

        public function process_payment($order_id) {
            $order = wc_get_order($order_id);
            $client = new \MoneyPulse\MoneyPulseClient($this->get_option('api_key'));
            $payment = $client->payments->create([
                'amount'       => $order->get_total(),
                'currency'     => $order->get_currency(),
                'country'      => $order->get_billing_country(),
                'customer'     => [
                    'email' => $order->get_billing_email(),
                    'phone' => $order->get_billing_phone(),
                ],
                'callback_url' => home_url('/?moneypulse_webhook=1'),
                'return_url'   => $this->get_return_url($order),
            ]);
            $order->update_meta_data('_moneypulse_payment_id', $payment['transactionId']);
            $order->save();
            return ['result' => 'success', 'redirect' => $payment['checkoutUrl']];
        }
    }

    add_filter('woocommerce_payment_gateways', function ($gw) {
        $gw[] = 'WC_MoneyPulse_Gateway';
        return $gw;
    });
});

// Webhook handler
add_action('init', function () {
    if (!isset($_GET['moneypulse_webhook'])) return;
    $payload = file_get_contents('php://input');
    $signature = $_SERVER['HTTP_X_MONEYPULSE_SIGNATURE'] ?? null;
    $settings = get_option('woocommerce_moneypulse_settings');
    // Webhook::verifySignature refuse un secret vide : sans secret configuré, rien n'est accepté.
    if (!\MoneyPulse\Webhook::verifySignature($payload, $signature, (string) ($settings['webhook_secret'] ?? ''))) {
        status_header(401); exit('bad signature');
    }
    $event = json_decode($payload, true);
    if ($event['event'] === 'payment.succeeded') {
        $transactionId = $event['data']['transactionId'];
        $orders = wc_get_orders([
            'meta_key'   => '_moneypulse_payment_id',
            'meta_value' => $transactionId,
            'limit'      => 1,
        ]);
        if (!empty($orders)
            && (float) $orders[0]->get_total() === (float) $event['data']['amount']
            && $orders[0]->get_currency() === $event['data']['currency']) {
            $orders[0]->payment_complete($transactionId);
        }
    }
    status_header(200); echo 'ok'; exit;
});
```

## Erreurs courantes

```php
try {
    $payment = $client->payments->create([...]);
} catch (\MoneyPulse\MoneyPulseException $e) {
    echo $e->getMessage();      // description lisible
    echo $e->getErrorCode();    // code renvoyé par l'API, ex: 'EMAIL_NOT_VERIFIED'
    echo $e->getHttpCode();     // 400, 401, 403...
}
```

| Code | Cause | Action |
|---|---|---|
| `invalid_api_key` | Clé absente ou révoquée | Régénérer dans le dashboard |
| `invalid_signature` | Webhook mal signé | Vérifier `webhook_secret` |
| `insufficient_balance` | Solde marchand insuffisant pour payout | Recharger compte |
| `gateway_unavailable` | Aucune passerelle dispo | Réessayer (failover auto côté MP) |
| `validation_error` | Champ manquant ou invalide | Vérifier le détail dans `error.fields` |
| `EMAIL_NOT_VERIFIED` | E-mail du compte propriétaire de la clé non vérifié | Vérifier l'e-mail depuis le tableau de bord |
| `secret_key_required` | Clé publique donnée au client serveur | Utiliser la clé secrète |
| `network_error` | Pas de réponse (réseau, délai) | Réessayer avec la **même** `idempotency_key`, ou vérifier l'opération avant (voir Idempotence) |

## Tests sans argent réel

Utilisez vos clés de test (`mp_test_sk_…`). Un champ `simulate` placé à la racine de la requête est ignoré par l'API.

## Apparence de la page de paiement

Le SDK ne transporte aucune couleur : la page applique la charte Money-Pulse (bleu et noir) ou la couleur de votre marque, réglée dans le tableau de bord.

## Développement

```bash
composer install
composer test   # PHPUnit, faux transport HTTP, aucun appel réseau
```

## Liens

- Docs complètes : <https://money-pulse.org/documentation>
- Dashboard : <https://app.money-pulse.org>
- Support : <support@money-pulse.org>

## License

MIT © NOCYL-PULSE
