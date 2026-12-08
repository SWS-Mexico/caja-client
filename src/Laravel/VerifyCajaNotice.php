<?php

namespace Sws\Caja\Laravel;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Sws\Caja\Exceptions\InvalidNotice;
use Sws\Caja\Notice;
use Sws\Caja\NoticeVerifier;
use Sws\Caja\Signature;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware para la ruta que recibe los avisos de Caja (alias caja.notice).
 * Rechaza con 401 lo que no venga de Caja; si pasa, el aviso ya leído está
 * en CajaNotice::from($request).
 *
 *     Route::post('/caja/avisos', CajaNoticeController::class)->middleware('caja.notice');
 *
 * Excluye esa ruta de la protección CSRF si está en el grupo web.
 */
class VerifyCajaNotice
{
    public function __construct(private NoticeVerifier $verifier) {}

    public function handle(Request $request, Closure $next): Response
    {
        $allowedIps = config('caja.allowed_ips', []);

        if ($allowedIps !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowedIps)) {
            Log::warning('Aviso de Caja desde una IP no permitida', ['ip' => $request->ip()]);

            return response()->json(['error' => 'invalid_signature'], 401);
        }

        try {
            $notice = $this->verifier->verify(
                $request->header(Signature::HEADER_SIGNATURE),
                $request->header(Signature::HEADER_TIMESTAMP),
                config('caja.callback_path') ?: $request->getRequestUri(),
                $request->getContent(),
                $request->method(),
            );
        } catch (InvalidNotice $e) {
            Log::warning('Aviso de Caja rechazado', ['error' => $e->getMessage(), 'ip' => $request->ip()]);

            return response()->json(['error' => 'invalid_signature'], $e->status ?? 401);
        }

        $request->attributes->set(CajaNotice::ATTRIBUTE, $notice);

        return $next($request);
    }
}
