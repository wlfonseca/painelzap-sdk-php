<?php

namespace Painelzap\Laravel;

use Closure;
use Illuminate\Http\Request;
use Painelzap\Webhooks;

/**
 * Recusa a requisição quando a assinatura do webhook não confere.
 *
 *     Route::post('/webhook', [MeuController::class, 'handle'])
 *         ->middleware('painelzap.webhook');
 *
 * Usa o corpo cru (`$request->getContent()`): o array já parseado e
 * re-serializado tem outros bytes e nunca bateria com a assinatura.
 */
class VerifyPainelzapSignature
{
    public function handle(Request $request, Closure $next)
    {
        $secret = config('painelzap.webhook_secret');

        if (empty($secret)) {
            // Sem segredo configurado não dá para verificar nada; recusar é
            // mais seguro do que deixar passar em silêncio.
            abort(500, 'PAINELZAP_WEBHOOK_SECRET não configurado.');
        }

        $valida = Webhooks::verify(
            $request->getContent(),
            $request->header('X-Painelzap-Signature'),
            $secret
        );

        abort_unless($valida, 401, 'Assinatura do webhook inválida.');

        return $next($request);
    }
}
