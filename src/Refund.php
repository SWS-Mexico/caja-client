<?php

namespace Sws\Caja;

use DateTimeImmutable;

/** Un reembolso pedido a Caja. El monto va en centavos. */
final class Refund
{
    public const COMPLETED = 'completed';

    /** @param array<string, mixed> $raw la respuesta completa de Caja */
    public function __construct(
        public readonly string $id,
        public readonly string $reference,
        public readonly int $amount,
        public readonly string $status,
        public readonly ?string $reason,
        public readonly DateTimeImmutable $createdAt,
        public readonly Payment $payment,
        public readonly array $raw,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id: $data['id'],
            reference: $data['reference'],
            amount: (int) $data['amount'],
            status: $data['status'],
            reason: $data['reason'] ?? null,
            createdAt: new DateTimeImmutable($data['created_at']),
            payment: Payment::fromArray($data['payment']),
            raw: $data,
        );
    }
}
