<?php

namespace Sws\Caja\Exceptions;

use RuntimeException;
use Sws\Caja\Payment;
use Throwable;

/** Error al hablar con Caja. Las subclases dicen qué pasó. */
class CajaException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors  errores por campo (en 422)
     */
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $errorCode = null,
        public readonly ?Payment $payment = null,
        public readonly array $errors = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status ?? 0, $previous);
    }
}
