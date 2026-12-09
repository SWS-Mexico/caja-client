<?php

namespace Sws\Caja;

use DateTimeImmutable;

/**
 * Una cuenta de Caja: de quién es el dinero. Nunca trae las credenciales,
 * solo qué proveedores tiene configurados y la URL de webhook de cada uno.
 */
final class Account
{
    /**
     * @param  list<string>  $currencies
     * @param  array<string, string>  $webhookUrls  URL de webhook por proveedor configurado
     * @param  array<string, mixed>  $raw  la respuesta completa de Caja
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $externalRef,
        public readonly array $currencies,
        public readonly bool $isActive,
        public readonly array $webhookUrls,
        public readonly DateTimeImmutable $createdAt,
        public readonly array $raw,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            id: $data['id'],
            name: $data['name'],
            externalRef: $data['external_ref'] ?? null,
            currencies: $data['currencies'],
            isActive: (bool) $data['is_active'],
            webhookUrls: array_column($data['providers'] ?? [], 'webhook_url', 'provider'),
            createdAt: new DateTimeImmutable($data['created_at']),
            raw: $data,
        );
    }

    /** @return list<string> */
    public function providers(): array
    {
        return array_keys($this->webhookUrls);
    }

    public function hasProvider(string $provider): bool
    {
        return isset($this->webhookUrls[$provider]);
    }
}
