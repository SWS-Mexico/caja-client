<?php

namespace Sws\Caja\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Sws\Caja\CajaClient;
use Sws\Caja\Exceptions\AccountNotFound;
use Sws\Caja\Exceptions\AuthenticationFailed;
use Sws\Caja\Exceptions\CajaUnavailable;
use Sws\Caja\Exceptions\Forbidden;
use Sws\Caja\Exceptions\NotRefundable;
use Sws\Caja\Exceptions\PaymentNotFound;
use Sws\Caja\Exceptions\ProviderFailed;
use Sws\Caja\Exceptions\ReferenceConflict;
use Sws\Caja\Exceptions\ReferenceInProgress;
use Sws\Caja\Exceptions\ReferenceUsed;
use Sws\Caja\Exceptions\RefundInProgress;
use Sws\Caja\Exceptions\ValidationFailed;
use Sws\Caja\Signature;

class CajaClientTest extends TestCase
{
    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    public static function payment(array $overrides = []): array
    {
        return [
            'id' => '01JFPAGO', 'reference' => 'compra-1', 'account' => '01JFCUENTA', 'provider' => 'paypal',
            'status' => 'pending', 'amount' => 15000, 'amount_refunded' => 0, 'currency' => 'MXN',
            'description' => null, 'metadata' => ['user_id' => 42], 'checkout_url' => 'https://paypal.test/c/1',
            'expires_at' => '2026-12-08T23:00:00+00:00', 'paid_at' => null,
            'created_at' => '2026-12-08T22:00:00+00:00', 'updated_at' => '2026-12-08T22:00:00+00:00',
            ...$overrides,
        ];
    }

    private function client(Response|\Throwable ...$responses): CajaClient
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new CajaClient('https://caja.test/', 'rememberme', 'secreto', new Client(['handler' => $stack]));
    }

    private static function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body));
    }

    public function test_crea_un_pago_con_la_solicitud_firmada(): void
    {
        $payment = $this->client(self::json(201, self::payment()))->createPayment([
            'account' => '01JFCUENTA', 'provider' => 'paypal', 'amount' => 15000,
            'reference' => 'compra-1', 'return_url' => 'https://rm.test/compras/1',
        ]);

        $this->assertSame('01JFPAGO', $payment->id);
        $this->assertSame('https://paypal.test/c/1', $payment->checkoutUrl);
        $this->assertSame(15000, $payment->amount);
        $this->assertTrue($payment->isPending());

        /** @var Request $request */
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://caja.test/payments', (string) $request->getUri());
        $this->assertSame('rememberme', $request->getHeaderLine('X-Caja-System'));
        $this->assertTrue(Signature::verify(
            ['secreto'],
            $request->getHeaderLine('X-Caja-Signature'),
            $request->getHeaderLine('X-Caja-Timestamp'),
            'POST', '/payments', (string) $request->getBody(),
        ));
        $this->assertSame('https://rm.test/compras/1', json_decode((string) $request->getBody(), true)['return_url']);
    }

    public function test_consulta_un_pago_y_ping(): void
    {
        $client = $this->client(self::json(200, self::payment(['status' => 'paid', 'paid_at' => '2026-12-08T22:10:00+00:00'])), self::json(200, ['system' => 'rememberme']));

        $payment = $client->getPayment('01JFPAGO');
        $this->assertTrue($payment->isPaid());
        $this->assertNotNull($payment->paidAt);
        $this->assertSame('rememberme', $client->ping());

        $request = $this->history[0]['request'];
        $this->assertTrue(Signature::verify(['secreto'], $request->getHeaderLine('X-Caja-Signature'), $request->getHeaderLine('X-Caja-Timestamp'), 'GET', '/payments/01JFPAGO', ''));
    }

    /** @return iterable<string, array{Response, class-string}> */
    public static function errores(): iterable
    {
        yield '401' => [self::json(401, ['error' => 'invalid_signature']), AuthenticationFailed::class];
        yield '403' => [self::json(403, ['error' => 'forbidden']), Forbidden::class];
        yield '404' => [self::json(404, ['error' => 'not_found']), PaymentNotFound::class];
        yield '404 cuenta' => [self::json(404, ['error' => 'account_not_found']), AccountNotFound::class];
        yield '422' => [self::json(422, ['message' => 'x', 'errors' => ['amount' => ['mal']]]), ValidationFailed::class];
        yield 'conflict' => [self::json(409, ['error' => 'reference_conflict', 'payment' => self::payment()]), ReferenceConflict::class];
        yield 'used' => [self::json(409, ['error' => 'reference_used', 'payment' => self::payment(['status' => 'paid'])]), ReferenceUsed::class];
        yield 'in progress' => [self::json(409, ['error' => 'reference_in_progress']), ReferenceInProgress::class];
        yield 'provider' => [self::json(502, ['error' => 'provider_error', 'payment' => self::payment(['status' => 'failed'])]), ProviderFailed::class];
        yield '503' => [new Response(503, [], 'Mantenimiento'), CajaUnavailable::class];
    }

    /** @dataProvider errores */
    #[DataProvider('errores')]
    public function test_cada_error_tiene_su_excepcion(Response $response, string $class): void
    {
        $this->expectException($class);

        $this->client($response)->createPayment(['reference' => 'x']);
    }

    public function test_las_excepciones_traen_el_pago_y_los_errores(): void
    {
        try {
            $this->client(self::json(409, ['error' => 'reference_used', 'message' => 'Usa otra', 'payment' => self::payment(['status' => 'paid'])]))
                ->createPayment(['reference' => 'compra-1']);
            $this->fail('Debió lanzar ReferenceUsed.');
        } catch (ReferenceUsed $e) {
            $this->assertSame('paid', $e->payment->status);
            $this->assertSame('Usa otra', $e->getMessage());
            $this->assertSame(409, $e->status);
        }

        try {
            $this->client(self::json(422, ['errors' => ['amount' => ['El monto va en centavos.']]]))->createPayment([]);
        } catch (ValidationFailed $e) {
            $this->assertSame(['amount' => ['El monto va en centavos.']], $e->errors);
        }
    }

    public function test_error_de_red_es_caja_no_disponible(): void
    {
        $this->expectException(CajaUnavailable::class);

        $this->client(new ConnectException('timeout', new Request('GET', 'https://caja.test/ping')))->ping();
    }

    public function test_url_base_con_ruta(): void
    {
        $stack = HandlerStack::create(new MockHandler([self::json(200, ['system' => 'rememberme'])]));
        $stack->push(Middleware::history($this->history));
        (new CajaClient('https://sws.test/caja', 'rememberme', 'secreto', new Client(['handler' => $stack])))->ping();

        $request = $this->history[0]['request'];
        $this->assertTrue(Signature::verify(['secreto'], $request->getHeaderLine('X-Caja-Signature'), $request->getHeaderLine('X-Caja-Timestamp'), 'GET', '/caja/ping', ''));
    }

    public function test_pide_un_reembolso_parcial(): void
    {
        $refund = $this->client(self::json(201, [
            'id' => '01JFREEMBOLSO', 'reference' => 'cancelacion-7', 'amount' => 5000, 'status' => 'completed',
            'reason' => null, 'created_at' => '2026-12-09T10:00:00+00:00',
            'payment' => self::payment(['status' => 'refunded', 'amount_refunded' => 5000, 'checkout_url' => null]),
        ]))->refund('01JFPAGO', 'cancelacion-7', 5000);

        $this->assertSame(5000, $refund->amount);
        $this->assertSame(5000, $refund->payment->amountRefunded);

        /** @var Request $request */
        $request = $this->history[0]['request'];
        $this->assertSame('/payments/01JFPAGO/refunds', $request->getUri()->getPath());
        $this->assertSame(['reference' => 'cancelacion-7', 'amount' => 5000], json_decode((string) $request->getBody(), true));
    }

    public function test_reembolso_total_no_manda_monto(): void
    {
        $this->expectException(NotRefundable::class);

        try {
            $this->client(self::json(409, ['error' => 'not_refundable', 'message' => 'Ya se reembolsó.']))->refund('01JFPAGO', 'r');
        } finally {
            $this->assertSame(['reference' => 'r'], json_decode((string) $this->history[0]['request']->getBody(), true));
        }
    }

    public function test_reembolso_en_curso(): void
    {
        $this->expectException(RefundInProgress::class);

        $this->client(self::json(409, ['error' => 'refund_in_progress', 'message' => 'En curso.']))->refund('01JFPAGO', 'r');
    }

    public static function account(array $overrides = []): array
    {
        return [
            'id' => '01JFCUENTA', 'name' => 'Empresa 7', 'external_ref' => 'empresa-7', 'currencies' => ['MXN'],
            'is_active' => true, 'providers' => [], 'created_at' => '2026-12-09T22:00:00+00:00', 'updated_at' => '2026-12-09T22:00:00+00:00',
            ...$overrides,
        ];
    }

    public function test_administra_cuentas_con_solicitudes_firmadas(): void
    {
        $withPayPal = self::account(['providers' => [['provider' => 'paypal', 'webhook_url' => 'https://caja.test/webhooks/paypal/01JFCUENTA', 'updated_at' => '2026-12-09T22:01:00+00:00']]]);
        $client = $this->client(
            self::json(201, self::account()),
            self::json(200, ['data' => [self::account()]]),
            self::json(200, ['data' => []]),
            self::json(200, $withPayPal),
            self::json(200, self::account(['is_active' => false])),
            self::json(200, ['data' => [self::account(), self::account(['id' => '01JFOTRA'])]]),
            self::json(200, $withPayPal),
        );

        $created = $client->createAccount(['name' => 'Empresa 7', 'external_ref' => 'empresa-7']);
        $this->assertSame('empresa-7', $created->externalRef);
        $this->assertSame([], $created->providers());

        $this->assertSame('01JFCUENTA', $client->findAccount('empresa 7/ñ')->id);
        $this->assertNull($client->findAccount('nadie'));

        $account = $client->setCredentials('01JFCUENTA', 'paypal', ['client_id' => 'c', 'client_secret' => 's', 'mode' => 'live']);
        $this->assertTrue($account->hasProvider('paypal'));
        $this->assertSame('https://caja.test/webhooks/paypal/01JFCUENTA', $account->webhookUrls['paypal']);

        $this->assertFalse($client->updateAccount('01JFCUENTA', ['is_active' => false])->isActive);
        $this->assertCount(2, $client->listAccounts());
        $this->assertSame(['paypal'], $client->getAccount('01JFCUENTA')->providers());

        $requests = array_map(fn ($h) => $h['request'], $this->history);
        $this->assertSame(
            ['POST /accounts', 'GET /accounts?external_ref=empresa%207%2F%C3%B1', 'GET /accounts?external_ref=nadie', 'PUT /accounts/01JFCUENTA/credentials/paypal', 'PATCH /accounts/01JFCUENTA', 'GET /accounts', 'GET /accounts/01JFCUENTA'],
            array_map(fn (RequestInterface $r) => $r->getMethod().' '.$r->getUri()->getPath().($r->getUri()->getQuery() ? '?'.$r->getUri()->getQuery() : ''), $requests),
        );

        foreach ($requests as $r) {
            $path = $r->getUri()->getPath().($r->getUri()->getQuery() ? '?'.$r->getUri()->getQuery() : '');
            $this->assertTrue(Signature::verify(['secreto'], $r->getHeaderLine('X-Caja-Signature'), $r->getHeaderLine('X-Caja-Timestamp'), $r->getMethod(), $path, (string) $r->getBody()));
        }

        $this->assertSame(['client_id' => 'c', 'client_secret' => 's', 'mode' => 'live'], json_decode((string) $requests[3]->getBody(), true));
    }
}
