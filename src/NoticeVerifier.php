<?php

namespace Sws\Caja;

use Sws\Caja\Exceptions\InvalidNotice;
use Throwable;

/**
 * Verifica y lee los avisos que Caja manda al callback del sistema.
 */
class NoticeVerifier
{
    /** @var list<string> */
    private array $secrets;

    /**
     * @param  list<string|null>|string  $secrets  el secreto actual y, durante un
     *                                             cambio, también el anterior
     */
    public function __construct(#[\SensitiveParameter] array|string $secrets, private int $tolerance = Signature::TOLERANCE)
    {
        $this->secrets = array_values(array_filter((array) $secrets, fn ($s) => is_string($s) && $s !== ''));
    }

    /**
     * @param  string  $path  la ruta del callback_url registrado en Caja, con su
     *                        query string. Si un proxy reescribe la ruta, pasa la
     *                        registrada, no la que llega.
     *
     * @throws InvalidNotice
     */
    public function verify(?string $signature, ?string $timestamp, string $path, string $body, string $method = 'POST'): Notice
    {
        if ($this->secrets === []) {
            throw new InvalidNotice('No hay secreto configurado para verificar avisos de Caja.');
        }

        if (! Signature::verify($this->secrets, $signature, $timestamp, $method, $path, $body, tolerance: $this->tolerance)) {
            throw new InvalidNotice('Firma inválida o vencida.', 401);
        }

        try {
            $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

            return Notice::fromArray($data);
        } catch (Throwable $e) {
            throw new InvalidNotice('El aviso no tiene el formato esperado.', 400, previous: $e);
        }
    }
}
