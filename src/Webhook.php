<?php
namespace MoneyPulse;

/**
 * Vérification des webhooks Money-Pulse.
 *
 * En-tête X-MoneyPulse-Signature = HMAC-SHA256 hexadécimal du corps BRUT
 * (file_get_contents('php://input')) avec le secret du webhook. Pour ignorer une
 * livraison déjà traitée, mémorisez l'en-tête X-MoneyPulse-Delivery-Id.
 */
final class Webhook
{
    public static function verifySignature(string $payload, ?string $signature, string $secret): bool
    {
        if ($secret === '' || $signature === null) {
            return false;
        }
        $signature = strtolower(trim($signature));
        if (!preg_match('/^[0-9a-f]{64}$/', $signature)) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $payload, $secret), $signature);
    }

    /** Vérifie la signature puis renvoie l'événement ['event' => …, 'created' => …, 'data' => […]]. */
    public static function constructEvent(string $payload, ?string $signature, string $secret): array
    {
        if (!self::verifySignature($payload, $signature, $secret)) {
            throw new MoneyPulseException('Invalid webhook signature.', 400, 'invalid_signature');
        }
        $event = json_decode($payload, true);
        if (!is_array($event)) {
            throw new MoneyPulseException('Invalid webhook payload.', 400, 'invalid_payload');
        }
        return $event;
    }
}
