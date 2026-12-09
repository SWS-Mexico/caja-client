# sws/caja-client

Cliente de **Caja**, el intermediario de pagos de SWS México. Crea y consulta pagos
y verifica los avisos que Caja manda al sistema. Funciona en cualquier PHP 8.1+;
en Laravel 10 o posterior se configura solo.

Lee también la **guía de integración** (`docs/integracion.md` en el repositorio de
Caja): explica el flujo, los estados y qué hacer con cada aviso y cada error.
Este README solo muestra cómo hacerlo con el paquete.

## Instalación

El paquete es público en [`SWS-Mexico/caja-client`](https://github.com/SWS-Mexico/caja-client),
pero no está en Packagist. Agrega el repositorio a `composer.json`:

```json
"repositories": [
    { "name": "caja-client", "type": "vcs", "url": "https://github.com/SWS-Mexico/caja-client" }
]
```

y luego:

```bash
composer require sws/caja-client
```

No hace falta llave SSH ni token: el paquete no guarda nada secreto. La seguridad
está en el secreto de cada sistema, que va en su `.env`.

## Configuración (Laravel)

```dotenv
CAJA_URL=https://caja.swserver.link
CAJA_SYSTEM=rememberme
CAJA_SECRET=…                 # el que mostró caja:system:create
CAJA_PREVIOUS_SECRET=         # solo durante un cambio de secreto
CAJA_ALLOWED_IPS=             # IP del VPS de Caja; vacío = cualquiera (la firma se revisa siempre)
CAJA_CALLBACK_PATH=           # solo si un proxy reescribe la ruta de los avisos
```

Para publicar el archivo de configuración: `php artisan vendor:publish --tag=caja-config`.

## Cobrar

Los montos van en **centavos**. Cada referencia es un intento de pago: si una
llamada falla por red, repítela con la misma referencia y los mismos datos.

```php
use Sws\Caja\CajaClient;
use Sws\Caja\Exceptions\{CajaUnavailable, ReferenceUsed, ValidationFailed};

$payment = app(CajaClient::class)->createPayment([
    'account'    => $cuentaId,               // cuenta en Caja
    'provider'   => 'paypal',
    'amount'     => 15000,                   // $150.00
    'reference'  => "compra-{$compra->id}",
    'return_url' => route('compras.show', $compra),
    'metadata'   => ['user_id' => $user->id],
]);

return redirect()->away($payment->checkoutUrl);
```

| Excepción | Cuándo |
|---|---|
| `ValidationFailed` | 422; los errores por campo están en `$e->errors` |
| `ReferenceUsed` | la referencia ya pagó, venció o falló: usa una nueva (`$e->payment` trae el estado) |
| `ReferenceConflict` | la referencia ya se usó con otros datos |
| `ReferenceInProgress` | otra solicitud está creando ese pago: reintenta |
| `ProviderFailed` | el proveedor no pudo crear el checkout; el pago quedó `failed` |
| `AuthenticationFailed` | firma, secreto, sistema o IP no aceptados |
| `CajaUnavailable` | red o 5xx: se puede reintentar con la misma referencia |

El `return_url` solo debe mostrar "procesando…": consulta `getPayment($id)` si
quieres mostrar el estado, pero **entrega solo con el aviso**.

## Reembolsar

```php
use Sws\Caja\Exceptions\{NotRefundable, ProviderFailed, RefundInProgress};

// Parcial, en centavos; sin monto, reembolsa todo lo que falte.
$refund = app(CajaClient::class)->refund($pagoId, "cancelacion-{$reserva->id}", 5000, 'Cancelación');
$refund->payment->amountRefunded; // 5000
```

La referencia es la llave del reembolso: si la llamada falla (`ProviderFailed`,
`RefundInProgress`, `CajaUnavailable`), repítela con la **misma** referencia.
`NotRefundable` significa que el pago no está cobrado o ya se reembolsó completo.

## Administrar cuentas

Solo si Caja le dio a tu sistema permiso para administrar cuentas (si no, `Forbidden`).

```php
$caja = app(CajaClient::class);

// Idempotente por external_ref: si ya existe, devuelve esa cuenta.
$cuenta = $caja->createAccount(['name' => $empresa->nombre, 'external_ref' => (string) $empresa->id]);
$empresa->update(['caja_account_id' => $cuenta->id]);

// Caja las comprueba con PayPal y registra el webhook. No las guardes en tu sistema.
$cuenta = $caja->setCredentials($cuenta->id, 'paypal', [
    'client_id' => $request->client_id,
    'client_secret' => $request->client_secret,
    'mode' => 'live',
]);
$cuenta->providers();          // ['paypal']

$caja->findAccount('7');       // por external_ref, o null
$caja->updateAccount($cuenta->id, ['is_active' => false]);
```

Si PayPal rechaza las credenciales, `setCredentials` lanza `ValidationFailed`
con el motivo en `$e->errors['credentials']`.

## Recibir avisos

```php
// routes/web.php (excluye la ruta del CSRF) o routes/api.php
Route::post('/caja/avisos', CajaAvisosController::class)->middleware('caja.notice');
```

```php
use Sws\Caja\Laravel\CajaNotice;

public function __invoke(Request $request)
{
    $notice = CajaNotice::from($request);   // ya verificado

    if (Entrega::where('caja_payment_id', $notice->payment->id)->exists()) {
        return CajaNotice::ok();            // aviso repetido
    }

    if ($notice->isPaid()) {
        if (! $this->puedoEntregar($notice->payment)) {
            return CajaNotice::undeliverable('sin cupo'); // Caja reembolsa y avisa payment.refunded
        }

        $this->entregar($notice->payment);           // guarda caja_payment_id con índice único
    } elseif (in_array($notice->type, ['payment.expired', 'payment.failed', 'payment.canceled'], true)) {
        $this->liberarApartado($notice->payment);
    }

    return CajaNotice::ok();
}
```

- Responde `2xx` en cuanto lo procesaste; Caja reintenta hasta 72 h si no.
- Un aviso puede llegar más de una vez: usa `$notice->id` o `caja_payment_id` para
  no procesarlo dos veces.
- Los avisos de un pago llegan en orden.

## Sin Laravel

```php
$client   = new Sws\Caja\CajaClient($url, $system, $secret);
$verifier = new Sws\Caja\NoticeVerifier([$secret, $secretoAnterior]);

$notice = $verifier->verify(
    $_SERVER['HTTP_X_CAJA_SIGNATURE'] ?? null,
    $_SERVER['HTTP_X_CAJA_TIMESTAMP'] ?? null,
    '/caja/avisos',                       // ruta del callback_url registrado
    file_get_contents('php://input'),
);
```

## Pruebas

```bash
composer install && ./vendor/bin/phpunit
```

Las pruebas de contrato contra el servidor viven en Caja:
`tests/Feature/ClientContractTest.php`.
