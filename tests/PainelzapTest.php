<?php

namespace Painelzap\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Painelzap\Painelzap;
use Painelzap\PainelzapException;
use PHPUnit\Framework\TestCase;

class PainelzapTest extends TestCase
{
    /** @var array<int,array> */
    private array $chamadas = [];

    private function cliente(int $status, $corpo): Painelzap
    {
        $this->chamadas = [];

        $mock = new MockHandler([
            new Response($status, ['Content-Type' => 'application/json'], is_string($corpo) ? $corpo : json_encode($corpo)),
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->chamadas));

        return new Painelzap([
            'authkey' => 'AUTH',
            'appkey' => 'APP',
            'base_url' => 'https://exemplo.test',
            'http' => new Client(['handler' => $stack, 'http_errors' => false]),
        ]);
    }

    private function requisicao()
    {
        return $this->chamadas[0]['request'];
    }

    private const OK_ENVIO = [
        'message_status' => 'Success',
        'data' => ['from' => '5531999999999', 'to' => '5531988888888', 'status_code' => 200],
    ];

    public function test_exige_credenciais(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Painelzap(['authkey' => '', 'appkey' => 'x']);
    }

    public function test_envia_texto_com_as_chaves_no_corpo(): void
    {
        $zap = $this->cliente(200, self::OK_ENVIO);

        $resultado = $zap->sendMessage('5531988888888', 'Olá');

        $corpo = json_decode((string) $this->requisicao()->getBody(), true);

        $this->assertSame('POST', $this->requisicao()->getMethod());
        $this->assertSame('/api/create-message', $this->requisicao()->getUri()->getPath());
        $this->assertSame('AUTH', $corpo['authkey']);
        $this->assertSame('APP', $corpo['appkey']);
        $this->assertSame('Olá', $corpo['message']);

        // O envelope {message_status, data} vem desembrulhado.
        $this->assertSame(200, $resultado['status_code']);
        $this->assertSame('5531988888888', $resultado['to']);
    }

    public function test_template_usa_template_id_e_omite_nulos(): void
    {
        $zap = $this->cliente(200, self::OK_ENVIO);

        $zap->sendTemplate('553199', 'uuid-1', ['nome' => 'Maria']);

        $corpo = json_decode((string) $this->requisicao()->getBody(), true);

        $this->assertSame('uuid-1', $corpo['template_id']);
        $this->assertSame(['nome' => 'Maria'], $corpo['variables']);
        $this->assertArrayNotHasKey('message', $corpo);
    }

    public function test_em_get_as_chaves_vao_na_query(): void
    {
        $zap = $this->cliente(200, ['data' => [['id' => '1@g.us', 'name' => 'Equipe']]]);

        $grupos = $zap->groups();

        parse_str($this->requisicao()->getUri()->getQuery(), $query);

        $this->assertSame('GET', $this->requisicao()->getMethod());
        $this->assertSame('AUTH', $query['authkey']);
        $this->assertSame('APP', $query['appkey']);
        $this->assertSame('Equipe', $grupos[0]['name']);
    }

    public function test_check_number_devolve_dado_desembrulhado(): void
    {
        $zap = $this->cliente(200, [
            'message_status' => 'Success',
            'data' => ['number' => '5531988888888', 'exists' => true, 'jid' => '5531988888888@s.whatsapp.net'],
        ]);

        $resultado = $zap->checkNumber('5531988888888');

        parse_str($this->requisicao()->getUri()->getQuery(), $query);

        $this->assertSame('5531988888888', $query['number']);
        $this->assertTrue($resultado['exists']);
    }

    public function test_escapa_o_jid_do_grupo_na_url(): void
    {
        $zap = $this->cliente(200, ['data' => ['id' => '120@g.us', 'participants' => []]]);

        $zap->group('120363@g.us');

        $this->assertStringContainsString('120363%40g.us', $this->requisicao()->getUri()->getPath());
    }

    public function test_credencial_invalida_vira_excecao_com_a_mensagem_da_api(): void
    {
        $zap = $this->cliente(401, ['error' => 'Invalid Auth and AppKey']);

        try {
            $zap->sendMessage('553199', 'oi');
            $this->fail('Deveria ter lançado PainelzapException.');
        } catch (PainelzapException $e) {
            $this->assertSame('Invalid Auth and AppKey', $e->getMessage());
            $this->assertSame(401, $e->status());
            $this->assertTrue($e->naoAutorizado());
        }
    }

    public function test_limite_de_plano_usa_a_chave_message(): void
    {
        $zap = $this->cliente(401, ['message' => 'Maximum Monthly Messages Limit Exceeded']);

        $this->expectException(PainelzapException::class);
        $this->expectExceptionMessage('Maximum Monthly Messages Limit Exceeded');

        $zap->sendMessage('553199', 'oi');
    }

    public function test_erro_de_validacao_expoe_o_corpo_original(): void
    {
        $zap = $this->cliente(422, [
            'success' => false,
            'message' => 'Validation errors',
            'data' => ['group_id' => ['obrigatório']],
        ]);

        try {
            $zap->sendGroupMessage('', 'oi');
            $this->fail('Deveria ter lançado PainelzapException.');
        } catch (PainelzapException $e) {
            $this->assertTrue($e->invalido());
            $this->assertSame(['obrigatório'], $e->body()['data']['group_id']);
        }
    }

    public function test_resposta_nao_json_nao_quebra(): void
    {
        $zap = $this->cliente(500, '<html>erro do nginx</html>');

        $this->expectException(PainelzapException::class);
        $this->expectExceptionMessage('<html>erro do nginx</html>');

        $zap->sendMessage('1', 'x');
    }

    public function test_media_por_url_manda_ptt_e_media_type(): void
    {
        $zap = $this->cliente(200, self::OK_ENVIO);

        $zap->sendMediaUrl('553199', 'https://x.test/a.ogg', null, 'audio', null, true);

        $corpo = json_decode((string) $this->requisicao()->getBody(), true);

        $this->assertSame('https://x.test/a.ogg', $corpo['url']);
        $this->assertSame('audio', $corpo['media_type']);
        $this->assertTrue($corpo['ptt']);
    }

    public function test_media_por_arquivo_inexistente_falha_cedo(): void
    {
        $zap = $this->cliente(200, self::OK_ENVIO);

        $this->expectException(\InvalidArgumentException::class);

        $zap->sendMediaFile('553199', '/tmp/nao-existe-'.uniqid().'.pdf');
    }

    public function test_media_por_upload_usa_multipart(): void
    {
        $zap = $this->cliente(200, self::OK_ENVIO);

        $arquivo = tempnam(sys_get_temp_dir(), 'pz').'.pdf';
        file_put_contents($arquivo, 'conteudo');

        $zap->sendMediaFile('553199', $arquivo, 'segue a nota');

        $tipo = $this->requisicao()->getHeaderLine('Content-Type');
        $corpo = (string) $this->requisicao()->getBody();

        $this->assertStringContainsString('multipart/form-data', $tipo);
        $this->assertStringContainsString('name="authkey"', $corpo);
        $this->assertStringContainsString('name="file"', $corpo);
        $this->assertStringContainsString('segue a nota', $corpo);

        unlink($arquivo);
    }

    public function test_number_exists_e_atalho_do_check(): void
    {
        $zap = $this->cliente(200, ['data' => ['number' => '553199', 'exists' => false, 'jid' => null]]);

        $this->assertFalse($zap->numberExists('553199'));
    }

    // ── historico e status de entrega ────────────────────────────

    public function test_envio_devolve_message_id(): void
    {
        $zap = $this->cliente(200, [
            'message_status' => 'Success',
            'data' => ['from' => '5531999999999', 'to' => '553199', 'message_id' => '3EB0AABB', 'status_code' => 200],
        ]);

        $r = $zap->sendMessage('553199', 'oi');

        $this->assertSame('3EB0AABB', $r['message_id']);
    }

    public function test_history_monta_a_query(): void
    {
        $zap = $this->cliente(200, ['data' => []]);

        $zap->history('5531988888888', 10, '2026-07-29T12:00:00-03:00');

        parse_str($this->requisicao()->getUri()->getQuery(), $q);

        $this->assertSame('/api/messages', $this->requisicao()->getUri()->getPath());
        $this->assertSame('5531988888888', $q['chat_jid']);
        $this->assertSame('10', $q['limit']);
        $this->assertSame('2026-07-29T12:00:00-03:00', $q['before']);
        $this->assertSame('AUTH', $q['authkey']);
    }

    public function test_history_aceita_datetime_em_before(): void
    {
        $zap = $this->cliente(200, ['data' => []]);

        $zap->history('553199', null, new \DateTimeImmutable('2026-07-29T15:00:00+00:00'));

        parse_str($this->requisicao()->getUri()->getQuery(), $q);

        $this->assertSame('2026-07-29T15:00:00+00:00', $q['before']);
        $this->assertArrayNotHasKey('limit', $q);
    }

    public function test_history_devolve_mensagens_com_status(): void
    {
        $zap = $this->cliente(200, ['message_status' => 'Success', 'data' => [
            ['message_id' => 'A', 'from_me' => true, 'type' => 'text', 'message' => 'oi', 'media' => null, 'status' => 'read'],
            ['message_id' => 'B', 'from_me' => false, 'type' => 'image', 'message' => null, 'media' => ['mimetype' => 'image/jpeg', 'file_name' => null], 'status' => null],
        ]]);

        $m = $zap->history('553199');

        $this->assertCount(2, $m);
        $this->assertSame('read', $m[0]['status']);
        $this->assertNull($m[1]['status']);
        $this->assertSame('image/jpeg', $m[1]['media']['mimetype']);
    }

    // ── Webhook ──────────────────────────────────────────────────

    private const OK_WEBHOOK = [
        'message_status' => 'Success',
        'data' => [
            'webhook_url' => 'https://meu.site/hook',
            'webhook_status' => 1,
            'webhook_events' => ['message.group'],
            'webhook_secret' => 'segredo-de-48-chars',
        ],
    ];

    public function test_le_a_configuracao_do_webhook(): void
    {
        $zap = $this->cliente(200, [
            'webhook_url' => null,
            'webhook_status' => 0,
            'webhook_events' => ['message.received'],
        ]);

        $config = $zap->webhook();

        $req = $this->requisicao();
        parse_str($req->getUri()->getQuery(), $query);

        $this->assertSame('GET', $req->getMethod());
        $this->assertSame('/api/webhook', $req->getUri()->getPath());
        $this->assertSame('AUTH', $query['authkey']);
        $this->assertSame('APP', $query['appkey']);
        $this->assertNull($config['webhook_url']);
        $this->assertSame(0, $config['webhook_status']);
    }

    public function test_configura_o_webhook_com_url_e_eventos(): void
    {
        $zap = $this->cliente(200, self::OK_WEBHOOK);

        $config = $zap->setWebhook('https://meu.site/hook', ['message.group']);

        $req = $this->requisicao();
        $corpo = json_decode((string) $req->getBody(), true);

        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('https://meu.site/hook', $corpo['webhook_url']);
        $this->assertSame(['message.group'], $corpo['webhook_events']);
        $this->assertSame('AUTH', $corpo['authkey']);
        $this->assertSame('segredo-de-48-chars', $config['webhook_secret']);
    }

    public function test_configurar_sem_eventos_nao_manda_a_chave(): void
    {
        $zap = $this->cliente(200, self::OK_WEBHOOK);

        $zap->setWebhook('https://meu.site/hook');

        $corpo = json_decode((string) $this->requisicao()->getBody(), true);

        $this->assertArrayNotHasKey('webhook_events', $corpo);
    }

    public function test_desliga_o_webhook(): void
    {
        $zap = $this->cliente(200, ['message_status' => 'Success']);

        $zap->removeWebhook();

        $req = $this->requisicao();
        $corpo = json_decode((string) $req->getBody(), true);

        $this->assertSame('DELETE', $req->getMethod());
        $this->assertSame('/api/webhook', $req->getUri()->getPath());
        $this->assertSame('AUTH', $corpo['authkey']);
        $this->assertSame('APP', $corpo['appkey']);
    }

    public function test_url_de_rede_interna_vira_excecao(): void
    {
        $zap = $this->cliente(422, [
            'message' => 'The webhook URL must be a public http(s) address.',
            'errors' => ['webhook_url' => ['The webhook URL must be a public http(s) address.']],
        ]);

        try {
            $zap->setWebhook('http://169.254.169.254/');
            $this->fail('deveria ter lancado');
        } catch (PainelzapException $e) {
            $this->assertSame(422, $e->status());
            $this->assertTrue($e->invalido());
            $this->assertStringContainsString('public http(s) address', $e->getMessage());
        }
    }

    public function test_sempre_pede_json(): void
    {
        $zap = $this->cliente(200, self::OK_WEBHOOK);

        $zap->setWebhook('https://meu.site/hook');

        $this->assertSame('application/json', $this->requisicao()->getHeaderLine('Accept'));
    }
}
