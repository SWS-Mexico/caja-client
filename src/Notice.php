<?php

namespace Sws\Caja;

use DateTimeImmutable;

/**
 * Aviso de Caja: un pago cambió de estado.
 *
 * Guarda el $id de los avisos que ya procesaste e ignora los repetidos: Caja
 * reintenta hasta recibir 2xx y un aviso puede llegar más de una vez.
 */
final class Notice
{
    /**
     * @param  array<string, mixed>  $raw  el cuerpo completo del aviso
     */
    public function __construct(
        public readonly string $id,
        /** Por ejemplo "payment.paid". */
        public readonly string $type,
        public readonly ?string $previousStatus,
        public readonly DateTimeImmutable $occurredAt,
        /** Monto de este reembolso, en avisos payment.refunded. */
        public readonly ?int $refundedAmount,
        public readonly Payment $payment,
        public readonly array $raw,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id: $data['id'],
            type: $data['type'],
            previousStatus: $data['previous_status'] ?? null,
            occurredAt: new DateTimeImmutable($data['occurred_at']),
            refundedAmount: isset($data['refunded_amount']) ? (int) $data['refunded_amount'] : null,
            payment: Payment::fromArray($data['payment']),
            raw: $data,
        );
    }

    /** El estado al que pasó el pago, por ejemplo "paid". */
    public function status(): string
    {
        return $this->payment->status;
    }

    public function isPaid(): bool
    {
        return $this->type === 'payment.paid';
    }
}
