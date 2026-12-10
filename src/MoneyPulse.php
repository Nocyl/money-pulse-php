<?php
/**
 * Point d'entrée historique du SDK, gardé pour ceux qui l'incluent à la main
 * (ex. extension WordPress sans Composer : require 'src/MoneyPulse.php').
 * Avec Composer, les classes sont chargées automatiquement (PSR-4) : ce fichier
 * n'est pas nécessaire.
 */
require_once __DIR__ . '/MoneyPulseException.php';
require_once __DIR__ . '/MoneyPulseClient.php';
require_once __DIR__ . '/Payment.php';
require_once __DIR__ . '/Payout.php';
require_once __DIR__ . '/Billing.php';
require_once __DIR__ . '/CheckoutSession.php';
require_once __DIR__ . '/Refund.php';
require_once __DIR__ . '/Webhook.php';
