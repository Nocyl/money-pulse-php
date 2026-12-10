<?php
namespace MoneyPulse;

/**
 * Client officiel Money-Pulse — SERVEUR UNIQUEMENT.
 *
 * Il s'authentifie avec votre clé SECRÈTE (mp_live_sk_… / mp_test_sk_…). Ne la
 * mettez jamais dans une page web ni dans une application mobile.
 */
class MoneyPulseClient
{
    const VERSION = '2.2.1';

    private string $secretKey;
    private string $baseUrl;
    private int $timeout;
    private int $connectTimeout;
    private int $maxRetries;
    private int $retryDelayMs;
    /** @var callable */
    private $transport;

    public Payment $payments;
    public Payout $payouts;
    public Billing $billing;
    public CheckoutSession $checkoutSessions;
    public Refund $refunds;

    /**
     * @param array $options timeout (s, défaut 30), connect_timeout (s, défaut 10),
     *                       max_retries (défaut 2), retry_delay_ms (défaut 1000),
     *                       transport (callable, pour les tests).
     */
    public function __construct(string $secretKey, string $baseUrl = 'https://api.money-pulse.org', array $options = [])
    {
        if ($secretKey === '') {
            throw new MoneyPulseException('A secret key is required.', 0, 'authentication_error');
        }
        if (preg_match('/^mp_(live|test)_pk_/', $secretKey)) {
            throw new MoneyPulseException(
                'This client needs your SECRET key (mp_live_sk_… / mp_test_sk_…). The public key is only for the hosted checkout page.',
                0,
                'secret_key_required'
            );
        }
        $parts = parse_url($baseUrl);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        $local = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if (!($scheme === 'https' || ($scheme === 'http' && $local))) {
            throw new MoneyPulseException('baseUrl must use https (http is only allowed for localhost).', 0, 'invalid_base_url');
        }

        $this->secretKey = $secretKey;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = (int) ($options['timeout'] ?? 30);
        $this->connectTimeout = (int) ($options['connect_timeout'] ?? 10);
        if ($this->timeout < 1 || $this->connectTimeout < 1) {
            throw new MoneyPulseException('timeout and connect_timeout must be at least 1 second.', 0, 'invalid_option');
        }
        $this->maxRetries = max(0, (int) ($options['max_retries'] ?? 2));
        $this->retryDelayMs = max(0, (int) ($options['retry_delay_ms'] ?? 1000));
        $this->transport = $options['transport'] ?? [$this, 'curlTransport'];

        $this->payments = new Payment($this);
        $this->payouts = new Payout($this);
        $this->billing = new Billing($this);
        $this->checkoutSessions = new CheckoutSession($this);
        $this->refunds = new Refund($this);
    }

    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl]; // jamais la clé dans var_dump / print_r
    }

    /** UUID v4, sans dépendance externe -- utilisé comme clé d'idempotence par défaut. */
    public function generateIdempotencyKey(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Retire la clé d'idempotence des paramètres (formes idempotencyKey ou idempotency_key)
     * et la renvoie, ou en génère une.
     */
    public function takeIdempotencyKey(array &$params): string
    {
        $key = $params['idempotencyKey'] ?? $params['idempotency_key'] ?? null;
        unset($params['idempotencyKey'], $params['idempotency_key']);
        return ($key !== null && $key !== '') ? (string) $key : $this->generateIdempotencyKey();
    }

    /** Encode un identifiant placé dans une adresse. */
    public static function segment(string $id): string
    {
        // « . » et « .. » restent tels quels une fois encodés et curl les retire de
        // l'adresse : l'appel viserait une autre route. Identifiant vide refusé aussi.
        if ($id === '' || $id === '.' || $id === '..') {
            throw new MoneyPulseException('Invalid identifier.', 0, 'validation_error');
        }
        return rawurlencode($id);
    }

    public function request(string $method, string $path, array $data = [], ?string $idempotencyKey = null): array
    {
        $method = strtoupper($method);
        $url = $this->baseUrl . $path;
        $body = null;
        if ($method === 'GET' || $method === 'DELETE') {
            if (!empty($data)) {
                $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($data, '', '&', PHP_QUERY_RFC3986);
            }
        } elseif (!empty($data)) {
            $body = json_encode($data);
            if ($body === false) {
                throw new MoneyPulseException('Request data could not be encoded as JSON.', 0, 'invalid_request');
            }
        }

        $headers = [
            'X-Api-Key: ' . $this->secretKey,
            'Content-Type: application/json',
            'Accept: application/json',
            'X-SDK: money-pulse-php/' . self::VERSION,
            'User-Agent: money-pulse-php/' . self::VERSION,
        ];
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }

        // Une écriture n'est relancée que si elle porte une clé d'idempotence
        // (sinon risque de 2e remboursement, 2e client...).
        $attempts = 1 + (($method === 'GET' || $idempotencyKey !== null) ? $this->maxRetries : 0);
        $last = null;
        for ($i = 0; $i < $attempts; $i++) {
            if ($i > 0 && $this->retryDelayMs > 0) {
                usleep((int) min($this->retryDelayMs * (2 ** ($i - 1)), 10000) * 1000);
            }
            try {
                [$status, $raw] = call_user_func($this->transport, $method, $url, $headers, $body, [
                    'timeout' => $this->timeout,
                    'connect_timeout' => $this->connectTimeout,
                ]);
            } catch (\Throwable $e) {
                // Message générique : le message d'origine peut contenir l'adresse ou des en-têtes.
                $last = new MoneyPulseException('Network error while calling Money-Pulse.', 0, 'network_error');
                continue;
            }
            $status = (int) $status;
            // Corps vide = pas de JSON : un succès vide est refusé plus bas (invalid_response).
            $decoded = ($raw === '' || $raw === null) ? null : json_decode((string) $raw, true);
            $isJson = is_array($decoded);

            if ($status >= 500) {
                $last = new MoneyPulseException(self::message($decoded) ?? "HTTP {$status}", $status, self::code($decoded) ?? ($isJson ? 'server_error' : 'invalid_response'));
                continue;
            }
            if ($status >= 300 && $status < 400) {
                throw new MoneyPulseException("Unexpected redirect (HTTP {$status}).", $status, 'unexpected_redirect');
            }
            if ($status >= 400) {
                throw new MoneyPulseException(self::message($decoded) ?? "HTTP {$status}", $status, self::code($decoded) ?? 'unknown');
            }
            if (!$isJson) {
                throw new MoneyPulseException('Invalid JSON response from Money-Pulse.', $status, 'invalid_response');
            }
            $result = array_key_exists('data', $decoded) ? $decoded['data'] : $decoded;
            return is_array($result) ? $result : ['value' => $result];
        }
        throw $last ?? new MoneyPulseException('Request failed.', 0, 'network_error');
    }

    /** @param mixed $decoded */
    private static function message($decoded): ?string
    {
        if (!is_array($decoded)) {
            return null;
        }
        $err = $decoded['error'] ?? null;
        if (is_string($err)) {
            return $err;
        }
        if (is_array($err) && isset($err['message']) && is_string($err['message'])) {
            return $err['message'];
        }
        return (isset($decoded['message']) && is_string($decoded['message'])) ? $decoded['message'] : null;
    }

    /** @param mixed $decoded */
    private static function code($decoded): ?string
    {
        if (!is_array($decoded)) {
            return null;
        }
        if (isset($decoded['errorCode']) && is_string($decoded['errorCode'])) {
            return $decoded['errorCode'];
        }
        $err = $decoded['error'] ?? null;
        if (is_array($err) && isset($err['code']) && is_string($err['code'])) {
            return $err['code'];
        }
        return (isset($decoded['code']) && is_string($decoded['code'])) ? $decoded['code'] : null;
    }

    /**
     * Transport cURL par défaut. TLS toujours vérifié, HTTPS seulement (http pour localhost),
     * jamais de redirection suivie (la clé ne part pas vers un autre hôte).
     *
     * @internal
     * @return array{0:int,1:string}
     */
    public function curlTransport(string $method, string $url, array $headers, ?string $body, array $opts): array
    {
        $ch = curl_init();
        $protocols = defined('CURLPROTO_HTTPS') ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : null;
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $opts['timeout'],
            CURLOPT_CONNECTTIMEOUT => $opts['connect_timeout'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($protocols !== null) {
            $options[CURLOPT_PROTOCOLS] = $protocols;
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        // Une option refusée (ex. CURLOPT_POSTFIELDS sauté) ne doit jamais partir telle quelle.
        if (curl_setopt_array($ch, $options) !== true) {
            curl_close($ch);
            throw new \RuntimeException('cURL option setup failed');
        }
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($response === false || $errno !== 0) {
            throw new \RuntimeException('cURL error ' . $errno);
        }
        return [$status, (string) $response];
    }
}
