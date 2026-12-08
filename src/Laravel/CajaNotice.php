<?php

namespace Sws\Caja\Laravel;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Sws\Caja\Notice;

/**
 * Ayudas para el controlador que recibe los avisos.
 *
 *     public function __invoke(Request $request)
 *     {
 *         $notice = CajaNotice::from($request);
 *
 *         if ($notice->isPaid() && ! $this->puedoEntregar($notice->payment)) {
 *             return CajaNotice::undeliverable(); // Caja reembolsa
 *         }
 *         // … entregar, guardando caja_payment_id con índice único …
 *
 *         return CajaNotice::ok();
 *     }
 */
final class CajaNotice
{
    public const ATTRIBUTE = 'caja.notice';

    public static function from(Request $request): Notice
    {
        return $request->attributes->get(self::ATTRIBUTE)
            ?? throw new \LogicException('La ruta no usa el middleware caja.notice.');
    }

    /** Aviso recibido y procesado (o ya procesado antes). */
    public static function ok(): JsonResponse
    {
        return response()->json(['ok' => true]);
    }

    /**
     * Ya no se puede entregar lo que se cobró. Solo tiene efecto en avisos
     * payment.paid: Caja reembolsa el pago y luego avisa payment.refunded.
     */
    public static function undeliverable(?string $reason = null): JsonResponse
    {
        return response()->json(array_filter(['error' => 'undeliverable', 'reason' => $reason]), 409);
    }
}
