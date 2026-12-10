<?php
// Tests du SDK PHP Money-Pulse avec un faux transport HTTP (aucun appel réseau).

use MoneyPulse\MoneyPulseClient;
use MoneyPulse\MoneyPulseException;
use MoneyPulse\Webhook;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    const SK = 'mp_test_sk_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    const PK = 'mp_test_pk_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @var array */
    private $calls = [];
    /** @var array */
    private $replies = [];

    private function client(array $options = []): MoneyPulseClient
    {
        $self = $this;
        $options += [
            'retry_delay_ms' => 0,
            'transport' => function (string $method, string $url, array $headers, ?string $body, array $opts) use ($self) {
                $self->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body === null ? null : json_decode($body, true), 'opts' => $opts];
                $next = array_shift($self->replies);
                if ($next instanceof \Throwable) {
                    throw $next;
                }
                return $next;
            },
        ];
        return new MoneyPulseClient(self::SK, 'https://api.money-pulse.org', $options);
    }

    private function header(array $call, string $name): ?string
    {
        foreach ($call['headers'] as $h) {
            if (stripos($h, $name . ':') === 0) {
                return trim(substr($h, strlen($name) + 1));
            }
        }
        return null;
    }

    public function testClePubliqueRefusee(): void
    {
        try {
            new MoneyPulseClient(self::PK);
            $this->fail('clé publique acceptée');
        } catch (MoneyPulseException $e) {
            $this->assertSame('secret_key_required', $e->getErrorCode());
        }
    }

    public function testHttpsObligatoire(): void
    {
        $this->expectException(MoneyPulseException::class);
        new MoneyPulseClient(self::SK, 'http://api.example.com');
    }

    public function testLocalhostAutoriseEnHttp(): void
    {
        $this->assertInstanceOf(MoneyPulseClient::class, new MoneyPulseClient(self::SK, 'http://localhost:3000'));
    }

    public function testPaiementIdempotenceReutiliseeSurNouvelleTentative(): void
    {
        $this->replies = [[502, '<html>x</html>'], [201, '{"success":true,"data":{"transactionId":"tx_1"}}']];
        $r = $this->client()->payments->create(['amount' => 1000, 'currency' => 'XOF', 'customer' => ['phone' => '+2250700000000']]);
        $this->assertSame('tx_1', $r['transactionId']);
        $this->assertCount(2, $this->calls);
        $k = $this->header($this->calls[0], 'Idempotency-Key');
        $this->assertNotEmpty($k);
        $this->assertSame($k, $this->header($this->calls[1], 'Idempotency-Key'));
    }

    public function testCleIdempotenceDocumenteeEnSnakeCase(): void
    {
        $this->replies = [[201, '{"success":true,"data":{}}']];
        $this->client()->payments->create(['amount' => 1000, 'currency' => 'XOF', 'customer' => ['phone' => '+2250700000000'], 'idempotency_key' => 'order-4521']);
        $this->assertSame('order-4521', $this->header($this->calls[0], 'Idempotency-Key'));
        $this->assertArrayNotHasKey('idempotency_key', $this->calls[0]['body']);
    }

    public function testRemboursementJamaisRelanceEtChampPaymentId(): void
    {
        $this->replies = [[500, '{"success":false,"error":"Internal error."}'], [201, '{}']];
        try {
            $this->client()->refunds->create(['payment_id' => 'tx_1', 'amount' => 500]);
            $this->fail('pas d\'erreur');
        } catch (MoneyPulseException $e) {
            $this->assertSame(500, $e->getHttpCode());
        }
        $this->assertCount(1, $this->calls);
        $this->assertSame('tx_1', $this->calls[0]['body']['paymentId']);
    }

    public function testCodeErreurApiConserve(): void
    {
        $this->replies = [[403, '{"success":false,"error":"Account email is not verified.","errorCode":"EMAIL_NOT_VERIFIED"}']];
        try {
            $this->client()->payments->retrieve('tx_1');
            $this->fail('pas d\'erreur');
        } catch (MoneyPulseException $e) {
            $this->assertSame('EMAIL_NOT_VERIFIED', $e->getErrorCode());
            $this->assertSame(403, $e->getHttpCode());
        }
    }

    public function testReponseNonJson(): void
    {
        $this->replies = [[502, '<html>x</html>']];
        try {
            $this->client(['max_retries' => 0])->payments->retrieve('tx_1');
            $this->fail('pas d\'erreur');
        } catch (MoneyPulseException $e) {
            $this->assertSame(502, $e->getHttpCode());
        }
    }

    public function testErreurReseauSansCle(): void
    {
        $this->replies = [new \RuntimeException('cURL error 7 ' . self::SK)];
        try {
            $this->client(['max_retries' => 0])->payments->retrieve('tx_1');
            $this->fail('pas d\'erreur');
        } catch (MoneyPulseException $e) {
            $this->assertStringNotContainsString(self::SK, $e->getMessage());
            $this->assertSame('network_error', $e->getErrorCode());
        }
    }

    public function testSessionsDePaiement(): void
    {
        $this->replies = [[201, '{"success":true,"data":{"id":"cs_aaaaaaaaaaaaaaaaaaaaaaaa","url":"u"}}']];
        $s = $this->client()->checkoutSessions->create(['amount' => 1000, 'currency' => 'XOF']);
        $this->assertSame('POST', $this->calls[0]['method']);
        $this->assertStringEndsWith('/api/v1/checkout-sessions', $this->calls[0]['url']);
        $this->assertStringStartsWith('cs_', $s['id']);
    }

    public function testStatutVirementEtIdentifiantEncode(): void
    {
        $this->replies = [[200, '{"success":true,"data":{"status":"completed"}}'], [200, '{"success":true,"data":{}}']];
        $c = $this->client();
        $c->payouts->retrieve('po_1');
        $this->assertStringEndsWith('/api/v1/payouts/po_1/status', $this->calls[0]['url']);
        $c->payments->retrieve('../admin');
        $this->assertStringNotContainsString('/../', $this->calls[1]['url']);
    }

    public function testIdentifiantPointRefuseSansAppel(): void
    {
        $c = $this->client();
        foreach (['.', '..', ''] as $bad) {
            try {
                $c->payouts->retrieve($bad);
                $this->fail('identifiant accepté : ' . var_export($bad, true));
            } catch (MoneyPulseException $e) {
                $this->assertSame('validation_error', $e->getErrorCode());
            }
        }
        $this->assertCount(0, $this->calls);
    }

    public function testSuccesVideRefuse(): void
    {
        $this->replies = [[200, '']];
        $this->expectException(MoneyPulseException::class);
        $this->expectExceptionMessage('Invalid JSON');
        $this->client()->payouts->retrieve('po_1');
    }

    public function testDelaisInvalidesRefuses(): void
    {
        foreach ([['timeout' => 0], ['timeout' => -1], ['connect_timeout' => 0], ['connect_timeout' => -5]] as $bad) {
            try {
                new MoneyPulseClient(self::SK, 'https://api.money-pulse.org', $bad);
                $this->fail('délai accepté : ' . json_encode($bad));
            } catch (MoneyPulseException $e) {
                $this->assertSame('invalid_option', $e->getErrorCode());
            }
        }
    }

    public function testReadmeBlocsDeCodeFermesEtRedirectionArretee(): void
    {
        $readme = file_get_contents(__DIR__ . '/../README.md');
        $this->assertSame(0, substr_count($readme, "```") % 2, 'bloc de code non fermé');
        $this->assertMatchesRegularExpression('/header\(\'Location: \' \. \$session\[\'url\'\]\);\s*exit;/', $readme);
        // Le gestionnaire de webhook WooCommerce doit charger le SDK lui-même.
        $plugin = substr($readme, strpos($readme, 'Plugin Name:'));
        $this->assertLessThan(strpos($plugin, "add_action('init'"), strpos($plugin, "require_once __DIR__ . '/vendor/autoload.php';"));
    }

    public function testListeAvecParametres(): void
    {
        $this->replies = [[200, '{"success":true,"data":[]}']];
        $this->client()->payments->all(['page' => 2, 'status' => 'completed']);
        $this->assertSame('GET', $this->calls[0]['method']);
        $this->assertStringEndsWith('/api/v1/payments?page=2&status=completed', $this->calls[0]['url']);
    }

    public function testEntetesVersionEtTls(): void
    {
        $this->replies = [[200, '{"success":true,"data":{}}']];
        $this->client()->payments->retrieve('tx_1');
        $this->assertSame('money-pulse-php/' . MoneyPulseClient::VERSION, $this->header($this->calls[0], 'X-SDK'));
        $this->assertSame('2.2.1', MoneyPulseClient::VERSION);
    }

    public function testWebhookSignature(): void
    {
        $body = '{"event":"payment.succeeded","created":1,"data":{"transactionId":"tx_1"}}';
        $sig = hash_hmac('sha256', $body, 'whsec');
        $this->assertTrue(Webhook::verifySignature($body, $sig, 'whsec'));
        $this->assertFalse(Webhook::verifySignature($body, $sig, 'autre'));
        $this->assertFalse(Webhook::verifySignature($body, 'zz', 'whsec'));
        $this->assertFalse(Webhook::verifySignature($body, $sig, ''));
        $this->assertFalse(Webhook::verifySignature($body, null, 'whsec'));
        $ev = Webhook::constructEvent($body, $sig, 'whsec');
        $this->assertSame('tx_1', $ev['data']['transactionId']);
        try {
            Webhook::constructEvent($body, 'bad', 'whsec');
            $this->fail('signature acceptée');
        } catch (MoneyPulseException $e) {
            $this->assertSame('invalid_signature', $e->getErrorCode());
        }
    }

    public function testReadmeSansCheckoutUrlInexistant(): void
    {
        $readme = file_get_contents(__DIR__ . '/../README.md');
        $this->assertStringNotContainsString("\$payment['checkout_url']", $readme);
    }
}
