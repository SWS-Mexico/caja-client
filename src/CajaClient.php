<?php

namespace Sws\Caja;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Sws\Caja\Exceptions\AccountNotFound;
use Sws\Caja\Exceptions\AuthenticationFailed;
use Sws\Caja\Exceptions\CajaException;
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

/**
 * Cliente de la API de Caja. Firma cada solicitud con el secreto del sistema.
 *
 * Crear un pago es idempotente por referencia: si una llamada falla por red,
 * se puede repetir con la misma referencia y los mismos datos sin cobrar doble.
 */
class CajaClient
{
    private ClientInterface $http;

    public function __construct(
        private string $baseUrl,
        private string $system,
        #[\SensitiveParameter] private string $secret,
        ?ClientInterface $http = null,
        float $timeout = 15.0,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->http = $http ?? new Client([
            'timeout' => $timeout,
            'connect_timeout' => 5,
            'allow_redirects' => false,
            'http_errors' => false,
        ]);
    }

    /**
     * Crea un pago y devuelve su checkout_url, a donde se manda al cliente.
     *
     * @param  array{
     *     account: string,
     *     provider: string,
     *     amount: int,
     *     reference: string,
     *     return_url: string,
     *     currency?: string,
     *     expires_in?: int,
     *     description?: string,
     *     metadata?: array<string, scalar|null>,
     * }  $data  amount en centavos; expires_in en minutos (30 a 1440)
     */
    public function createPayment(array $data): Payment
    {
        return Payment::fromArray($this->request('POST', '/payments', $data));
    }

    public function getPayment(string $id): Payment
    {
        return Payment::fromArray($this->request('GET', '/payments/'.rawurlencode($id)));
    }

    /**
     * Reembolsa un pago cobrado, total (sin monto) o parcialmente.
     *
     * La referencia es la llave de idempotencia del reembolso: si la llamada
     * falla (red, ProviderFailed, RefundInProgress), repítela con la misma
     * referencia y Caja no reembolsará dos veces. Usa una referencia nueva
     * para cada reembolso distinto, por ejemplo "cancelacion-{id}".
     *
     * @param  int|null  $amount  en centavos; null = todo lo que falte por reembolsar
     *
     * @throws NotRefundable si el pago no está cobrado o ya se reembolsó completo
     */
    public function refund(string $paymentId, string $reference, ?int $amount = null, ?string $reason = null): Refund
    {
        $body = array_filter(['reference' => $reference, 'amount' => $amount, 'reason' => $reason], fn ($v) => $v !== null);

        return Refund::fromArray($this->request('POST', '/payments/'.rawurlencode($paymentId).'/refunds', $body));
    }

    /**
     * Crea una cuenta. Si ya hay una con el mismo external_ref, Caja devuelve
     * esa sin cambiarla: se puede repetir la llamada sin duplicar.
     *
     * Requiere que el sistema tenga permiso para administrar cuentas; si no,
     * lanza Forbidden.
     *
     * @param  array{name: string, external_ref?: string, currencies?: list<string>}  $data
     */
    public function createAccount(array $data): Account
    {
        return Account::fromArray($this->request('POST', '/accounts', $data));
    }

    public function getAccount(string $id): Account
    {
        return Account::fromArray($this->request('GET', '/accounts/'.rawurlencode($id)));
    }

    /** La cuenta con ese external_ref (por ejemplo, el ID de la empresa), o null. */
    public function findAccount(string $externalRef): ?Account
    {
        $data = $this->request('GET', '/accounts?external_ref='.rawurlencode($externalRef))['data'];

        return $data === [] ? null : Account::fromArray($data[0]);
    }

    /** @return list<Account> */
    public function listAccounts(): array
    {
        return array_map(Account::fromArray(...), $this->request('GET', '/accounts')['data']);
    }

    /**
     * Cambia el nombre, el external_ref o las monedas, o desactiva la cuenta
     * (is_active: false). Una cuenta desactivada no acepta pagos nuevos.
     *
     * @param  array{name?: string, external_ref?: string|null, currencies?: list<string>, is_active?: bool}  $data
     */
    public function updateAccount(string $id, array $data): Account
    {
        return Account::fromArray($this->request('PATCH', '/accounts/'.rawurlencode($id), $data));
    }

    /**
     * Guarda o reemplaza las credenciales de un proveedor. Caja las comprueba
     * con el proveedor antes de guardarlas (ValidationFailed si las rechaza)
     * y, en PayPal, registra el webhook de la cuenta: basta con client_id,
     * client_secret y mode. No guardes las credenciales en tu sistema.
     *
     * @param  array<string, string>  $credentials
     */
    public function setCredentials(string $accountId, string $provider, #[\SensitiveParameter] array $credentials): Account
    {
        return Account::fromArray($this->request('PUT', '/accounts/'.rawurlencode($accountId).'/credentials/'.rawurlencode($provider), $credentials));
    }

    /**
     * Comprueba que la firma, el secreto y la IP sean aceptados.
     *
     * @return string el slug del sistema, según Caja
     */
    public function ping(): string
    {
        return $this->request('GET', '/ping')['system'];
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @return array<string, mixed>
     */
    private function request(string $method, string $endpoint, ?array $json = null): array
    {
        $url = $this->baseUrl.$endpoint;
        $body = $json === null ? '' : json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $timestamp = time();

        try {
            $response = $this->http->request($method, $url, [
                'headers' => [
                    Signature::HEADER_SYSTEM => $this->system,
                    Signature::HEADER_TIMESTAMP => (string) $timestamp,
                    Signature::HEADER_SIGNATURE => Signature::sign($this->secret, $timestamp, $method, Signature::pathOf($url), $body),
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'sws-caja-client/1.1',
                ],
                'body' => $body,
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new CajaUnavailable('No se pudo conectar con Caja: '.$e->getMessage(), previous: $e);
        }

        $data = $this->decode($response);
        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            return $data;
        }

        throw $this->exceptionFor($status, $data);
    }

    /** @return array<string, mixed> */
    private function decode(ResponseInterface $response): array
    {
        $data = json_decode((string) $response->getBody(), true);

        return is_array($data) ? $data : [];
    }

    /** @param array<string, mixed> $data */
    private function exceptionFor(int $status, array $data): CajaException
    {
        $code = $data['error'] ?? null;
        $message = $data['message'] ?? "Caja respondió {$status}.";
        $payment = isset($data['payment']) ? Payment::fromArray($data['payment']) : null;

        $class = match (true) {
            $status === 401 => AuthenticationFailed::class,
            $status === 403 => Forbidden::class,
            $status === 404 && $code === 'account_not_found' => AccountNotFound::class,
            $status === 404 => PaymentNotFound::class,
            $status === 422 => ValidationFailed::class,
            $status === 409 && $code === 'reference_conflict' => ReferenceConflict::class,
            $status === 409 && $code === 'reference_used' => ReferenceUsed::class,
            $status === 409 && $code === 'reference_in_progress' => ReferenceInProgress::class,
            $status === 409 && $code === 'refund_in_progress' => RefundInProgress::class,
            $status === 409 && $code === 'not_refundable' => NotRefundable::class,
            $status === 502 && $code === 'provider_error' => ProviderFailed::class,
            $status >= 500 => CajaUnavailable::class,
            default => CajaException::class,
        };

        return new $class($message, $status, $code, $payment, $data['errors'] ?? []);
    }
}
