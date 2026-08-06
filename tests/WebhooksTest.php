<?php

namespace Painelzap\Tests;

use Painelzap\PainelzapException;
use Painelzap\Webhooks;
use PHPUnit\Framework\TestCase;

class WebhooksTest extends TestCase
{
    /** Corpo e assinatura capturados de uma entrega real em produção. */
    private const SEGREDO = 'segredo-de-teste-123';

    private const CORPO = '{"event":"webhook.test","device_id":129,"timestamp":"2026-07-29T05:32:38-03:00","data":{"message":"teste da fase 2"}}';

    private const ASSINATURA = 'sha256=17ab277079ccc9affc6442f4b8b553b2f369a0752bb2aba090e0267632e73976';

    public function test_aceita_assinatura_de_entrega_real(): void
    {
        $this->assertTrue(Webhooks::verify(self::CORPO, self::ASSINATURA, self::SEGREDO));
    }

    public function test_recusa_corpo_adulterado(): void
    {
        $adulterado = str_replace('129', '130', self::CORPO);

        $this->assertFalse(Webhooks::verify($adulterado, self::ASSINATURA, self::SEGREDO));
    }

    public function test_recusa_segredo_errado(): void
    {
        $this->assertFalse(Webhooks::verify(self::CORPO, self::ASSINATURA, 'outro'));
    }

    public function test_recusa_assinatura_ausente_sem_estourar(): void
    {
        $this->assertFalse(Webhooks::verify(self::CORPO, null, self::SEGREDO));
        $this->assertFalse(Webhooks::verify(self::CORPO, '', self::SEGREDO));
    }

    public function test_recusa_assinatura_de_tamanho_diferente(): void
    {
        $this->assertFalse(Webhooks::verify(self::CORPO, 'sha256=abc', self::SEGREDO));
    }

    public function test_parse_devolve_evento_decodificado(): void
    {
        $evento = Webhooks::parse(self::CORPO, self::ASSINATURA, self::SEGREDO);

        $this->assertSame('webhook.test', $evento['event']);
        $this->assertSame(129, $evento['device_id']);
        $this->assertSame('teste da fase 2', $evento['data']['message']);
    }

    public function test_parse_recusa_evento_forjado(): void
    {
        $this->expectException(PainelzapException::class);
        $this->expectExceptionMessage('Assinatura do webhook inválida.');

        Webhooks::parse(self::CORPO, 'sha256=00', self::SEGREDO);
    }

    public function test_assina_igual_com_acento_e_emoji(): void
    {
        $corpo = json_encode(['event' => 'message.received', 'data' => ['message' => 'Antônio 🚨']]);
        $assinatura = 'sha256='.hash_hmac('sha256', $corpo, self::SEGREDO);

        $this->assertTrue(Webhooks::verify($corpo, $assinatura, self::SEGREDO));
    }

    public function test_o_sdk_php_e_o_node_produzem_a_mesma_assinatura(): void
    {
        // Mesmo corpo e segredo dos testes do SDK Node: as duas implementações
        // precisam concordar, senão um integrador que troca de linguagem quebra.
        $this->assertSame(
            self::ASSINATURA,
            'sha256='.hash_hmac('sha256', self::CORPO, self::SEGREDO)
        );
    }
}
