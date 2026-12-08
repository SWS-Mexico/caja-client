<?php

namespace Sws\Caja\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sws\Caja\Exceptions\InvalidNotice;
use Sws\Caja\NoticeVerifier;
use Sws\Caja\Signature;

class NoticeVerifierTest extends TestCase
{
    private function body(): string
    {
        return json_encode([
            'id' => '01JFAVISO', 'type' => 'payment.paid', 'previous_status' => 'pending',
            'occurred_at' => '2026-12-08T22:10:00+00:00', 'refunded_amount' => null,
            'payment' => CajaClientTest::payment(['status' => 'paid', 'checkout_url' => null]),
        ]);
    }

    public function test_lee_un_aviso_bien_firmado(): void
    {
        $t = time();
        $body = $this->body();
        $notice = (new NoticeVerifier('secreto'))->verify(Signature::sign('secreto', $t, 'POST', '/caja/avisos', $body), (string) $t, '/caja/avisos', $body);

        $this->assertSame('01JFAVISO', $notice->id);
        $this->assertTrue($notice->isPaid());
        $this->assertSame('paid', $notice->status());
        $this->assertSame('compra-1', $notice->payment->reference);
    }

    public function test_acepta_varias_firmas_y_el_secreto_anterior(): void
    {
        $t = time();
        $body = $this->body();
        $header = Signature::sign('nuevo', $t, 'POST', '/a', $body).','.Signature::sign('viejo', $t, 'POST', '/a', $body);

        // El sistema todavía solo tiene el viejo: sirve.
        $this->assertSame('01JFAVISO', (new NoticeVerifier(['viejo']))->verify($header, (string) $t, '/a', $body)->id);
        // Ya tiene el nuevo y el anterior configurados: sirve.
        $this->assertSame('01JFAVISO', (new NoticeVerifier(['nuevo', 'viejo']))->verify($header, (string) $t, '/a', $body)->id);
    }

    /** @return iterable<string, array{callable(string, int): array{?string, ?string, string, string}}> */
    public static function invalidos(): iterable
    {
        yield 'otro secreto' => [fn ($b, $t) => [Signature::sign('otro', $t, 'POST', '/a', $b), (string) $t, '/a', $b]];
        yield 'otra ruta' => [fn ($b, $t) => [Signature::sign('secreto', $t, 'POST', '/b', $b), (string) $t, '/a', $b]];
        yield 'body alterado' => [fn ($b, $t) => [Signature::sign('secreto', $t, 'POST', '/a', $b), (string) $t, '/a', $b.' ']];
        yield 'viejo' => [fn ($b, $t) => [Signature::sign('secreto', $t - 301, 'POST', '/a', $b), (string) ($t - 301), '/a', $b]];
        yield 'sin headers' => [fn ($b, $t) => [null, null, '/a', $b]];
        yield 'no es json' => [fn ($b, $t) => [Signature::sign('secreto', $t, 'POST', '/a', 'hola'), (string) $t, '/a', 'hola']];
    }

    /** @dataProvider invalidos */
    #[DataProvider('invalidos')]
    public function test_rechaza_avisos_invalidos(callable $args): void
    {
        $this->expectException(InvalidNotice::class);

        (new NoticeVerifier('secreto'))->verify(...$args($this->body(), time()));
    }

    public function test_sin_secreto_configurado_rechaza(): void
    {
        $this->expectException(InvalidNotice::class);

        (new NoticeVerifier([null, '']))->verify('v1=x', (string) time(), '/a', '{}');
    }
}
