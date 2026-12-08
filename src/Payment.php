<?php

namespace Sws\Caja;

use DateTimeImmutable;

/**
 * Un pago de Caja. Los montos van en centavos.
 */
final class Payment
{
    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    public const CANCELED = 'canceled';

    public const REFUNDED = 'refunded';

    public const DISPUTED = 'disputed';

    /**
     * @param  array<string, mixed>|null  $metadata
     * @param  array<string, mixed>  $raw  la respuesta completa de Caja
     */
    public function __construct(
        public readonly string $id,
        public readonly string $reference,
        public readonly string $account,
        public readonly string $provider,
        public readonly string $status,
        public readonly int $amount,
        public readonly int $amountRefunded,
        public readonly string $currency,
        public readonly ?string $description,
        public readonly ?array $metadata,
        public readonly ?string $checkoutUrl,
        public readonly DateTimeImmutable $expiresAt,
        public readonly ?DateTimeImmutable $paidAt,
        public readonly array $raw,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id: $data['id'],
            reference: $data['reference'],
            account: $data['account'],
            provider: $data['provider'],
            status: $data['status'],
            amount: (int) $data['amount'],
            amountRefunded: (int) ($data['amount_refunded'] ?? 0),
            currency: $data['currency'],
            description: $data['description'] ?? null,
            metadata: $data['metadata'] ?? null,
            checkoutUrl: $data['checkout_url'] ?? null,
            expiresAt: new DateTimeImmutable($data['expires_at']),
            paidAt: isset($data['paid_at']) ? new DateTimeImmutable($data['paid_at']) : null,
            raw: $data,
        );
    }

    public function isPaid(): bool
    {
        return $this->status === self::PAID;
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }
}
