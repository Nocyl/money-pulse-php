# Changelog — money-pulse/money-pulse-php

Format : [Keep a Changelog](https://keepachangelog.com/fr/1.1.0/), versions : [SemVer](https://semver.org/lang/fr/).

## 2.2.1 — 2026-12-10

Corrections après relecture de la 2.2.0 (non publiée seule : publiez directement la 2.2.1). Aucune méthode retirée.

### Corrigé
- `timeout` ou `connect_timeout` inférieur à 1 seconde refusé (`invalid_option`) : curl pouvait ignorer les options suivantes et envoyer un POST sans corps. Le transport curl s'arrête aussi si une option est refusée.
- README : `exit` après la redirection vers la session ; bloc de code des virements fermé ; plugin WooCommerce qui charge le SDK pour le gestionnaire de webhook ; relance manuelle après `network_error` = même `idempotency_key` ou vérification préalable.

## 2.2.0 — 2026-12-10

Aucune méthode retirée, PHP 7.4 minimum conservé. La 2.1.0 n'a jamais été publiée : son contenu (`$client->billing`) est inclus ici.

### Sécurité
- TLS imposé explicitement (`CURLOPT_SSL_VERIFYPEER`, `CURLOPT_SSL_VERIFYHOST = 2`), protocoles limités à HTTP(S), redirections jamais suivies (la clé ne part pas vers un autre hôte), délai de connexion de 10 s.
- `baseUrl` en HTTPS obligatoire (http seulement pour localhost).
- Clé publique (`mp_…_pk_…`) refusée à la construction (code `secret_key_required`).
- Identifiants encodés dans les adresses (`rawurlencode`).
- La clé n'apparaît plus dans `var_dump` / `print_r` du client ni dans les messages d'erreur réseau.
- `Webhook::verifySignature` refuse un secret vide : les exemples du README calculaient `hash_hmac` avec le secret tel quel ; s'il n'était pas configuré (WooCommerce), n'importe qui pouvait signer un faux « paiement réussi ».

### Corrigé
- Un identifiant vide, `.` ou `..` est refusé (`validation_error`) sans appel : curl retirait ces segments et l'appel visait une autre route.
- Un succès au corps vide lève `invalid_response` au lieu de renvoyer un tableau vide.
- `'idempotency_key'` (forme documentée dans le README) était envoyée dans le corps et ignorée : une nouvelle clé était générée à chaque fois. Les deux formes `idempotency_key` / `idempotencyKey` sont maintenant lues et envoyées dans l'en-tête.
- Réponse non JSON (page 502 d'un proxy) : `MoneyPulseException` avec le statut HTTP, au lieu d'un `TypeError` PHP.
- Code d'erreur de l'API (`errorCode`, ex. `EMAIL_NOT_VERIFIED`) conservé dans `getErrorCode()` (avant : « unknown »).
- Paramètres de requête GET pris en compte, PUT géré.
- README : `checkout_url` / `transaction_id` / `payout_id` n'existent pas dans les réponses de l'API : remplacés par `checkoutUrl` / `transactionId`.

### Ajouté
- `$client->checkoutSessions->create()` : sessions de paiement hébergées (clé secrète, le montant ne passe plus par le navigateur).
- `$client->payouts->retrieve()` (GET /payouts/{id}/status) et `all()`, `$client->payments->all()`.
- `$client->refunds->create()` (champ `paymentId` lu par l'API), `retrieve()`, `all()` ; jamais relancé automatiquement.
- `MoneyPulse\Webhook::verifySignature()` / `constructEvent()` (comparaison à temps constant).
- Nouvelles tentatives automatiques sur erreur réseau ou 5xx, **seulement** pour les lectures et les écritures avec clé d'idempotence (paiements, virements). Options `timeout`, `connect_timeout`, `max_retries`, `retry_delay_ms` (3e paramètre du constructeur).
- Une classe par fichier (PSR-4). `src/MoneyPulse.php` reste et charge tout, pour ceux qui l'incluent sans Composer.
- 15 tests PHPUnit (`composer test`), constante `MoneyPulseClient::VERSION`.

## 2.0.3

Dernière version publiée avant celle-ci.
