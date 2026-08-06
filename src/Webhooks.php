<?php

namespace Painelzap;

/**
 * Verificação dos eventos entregues no seu endpoint.
 */
class Webhooks
{
    /**
     * Confere a assinatura de uma entrega.
     *
     * O $body precisa ser o corpo **cru** da requisição (em Laravel:
     * `$request->getContent()`). Se você re-serializar o array já parseado, os
     * bytes mudam e a assinatura nunca bate.
     *
     * A comparação é em tempo constante — não troque por `===`, isso reabre a
     * porta para descobrir a assinatura pelo tempo de resposta.
     */
    public static function verify(string $body, ?string $signature, string $secret): bool
    {
        if ($signature === null || $signature === '' || $secret === '') {
            return false;
        }

        $esperada = 'sha256='.hash_hmac('sha256', $body, $secret);

        return hash_equals($esperada, $signature);
    }

    /**
     * Verifica e devolve o evento já decodificado.
     *
     * Lança quando a assinatura não confere, para não dar para processar um
     * evento forjado por esquecimento.
     *
     * @return array{event:string,device_id:int,timestamp:string,data:array}
     *
     * @throws PainelzapException
     */
    public static function parse(string $body, ?string $signature, string $secret): array
    {
        if (!self::verify($body, $signature, $secret)) {
            throw new PainelzapException('Assinatura do webhook inválida.', 401, null);
        }

        $evento = json_decode($body, true);

        if (!is_array($evento)) {
            throw new PainelzapException('Corpo do webhook não é um JSON válido.', 400, $body);
        }

        return $evento;
    }
}
