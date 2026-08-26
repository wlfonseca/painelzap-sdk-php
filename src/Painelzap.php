<?php

namespace Painelzap;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;

/**
 * Cliente da API do painelzap.
 *
 *     $zap = new Painelzap(['authkey' => '...', 'appkey' => '...']);
 *     $zap->sendMessage('5531988888888', 'Olá!');
 */
class Painelzap
{
    public const BASE_PADRAO = 'https://painelzap.com';

    private string $authkey;

    private string $appkey;

    private string $baseUrl;

    private ClientInterface $http;

    /**
     * @param  array  $options  authkey, appkey, base_url, timeout, http (client próprio)
     */
    public function __construct(array $options)
    {
        if (empty($options['authkey']) || empty($options['appkey'])) {
            throw new \InvalidArgumentException('authkey e appkey são obrigatórios.');
        }

        $this->authkey = $options['authkey'];
        $this->appkey = $options['appkey'];
        $this->baseUrl = rtrim($options['base_url'] ?? self::BASE_PADRAO, '/');

        $this->http = $options['http'] ?? new Client([
            'timeout' => $options['timeout'] ?? 30,
            // Erro de HTTP é tratado aqui, com a mensagem que a API devolveu.
            'http_errors' => false,
        ]);
    }

    // ── Mensagens ────────────────────────────────────────────────

    /**
     * Envia uma mensagem de texto.
     *
     * @return array{from:?string,to:string,status_code:int}
     */
    public function sendMessage(string $to, string $message): array
    {
        return $this->post('/api/create-message', [
            'to' => $to,
            'message' => $message,
        ]);
    }

    /**
     * Envia uma mensagem baseada em template.
     *
     * @param  array<string,string>  $variables
     * @return array{from:?string,to:string,status_code:int}
     */
    public function sendTemplate(string $to, string $templateId, array $variables = []): array
    {
        return $this->post('/api/create-message', [
            'to' => $to,
            'template_id' => $templateId,
            'variables' => $variables ?: null,
        ]);
    }

    /**
     * Envia um arquivo por URL pública.
     *
     * O endereço precisa ser http(s) e resolver para um IP público. Com
     * $ptt = true o áudio chega como mensagem de voz (o WhatsApp espera
     * ogg/opus nesse formato).
     *
     * @return array{from:?string,to:string,status_code:int}
     */
    public function sendMediaUrl(
        string $to,
        string $url,
        ?string $caption = null,
        ?string $mediaType = null,
        ?string $fileName = null,
        bool $ptt = false
    ): array {
        return $this->post('/api/send-media', [
            'to' => $to,
            'url' => $url,
            'message' => $caption,
            'media_type' => $mediaType,
            'file_name' => $fileName,
            'ptt' => $ptt,
        ]);
    }

    /**
     * Envia um arquivo local por upload.
     *
     * @return array{from:?string,to:string,status_code:int}
     */
    public function sendMediaFile(
        string $to,
        string $path,
        ?string $caption = null,
        ?string $mediaType = null,
        bool $ptt = false
    ): array {
        if (!is_file($path)) {
            throw new \InvalidArgumentException("Arquivo não encontrado: {$path}");
        }

        $partes = [
            ['name' => 'authkey', 'contents' => $this->authkey],
            ['name' => 'appkey', 'contents' => $this->appkey],
            ['name' => 'to', 'contents' => $to],
            ['name' => 'file', 'contents' => Utils::tryFopen($path, 'r'), 'filename' => basename($path)],
        ];

        if ($caption !== null) {
            $partes[] = ['name' => 'message', 'contents' => $caption];
        }

        if ($mediaType !== null) {
            $partes[] = ['name' => 'media_type', 'contents' => $mediaType];
        }

        if ($ptt) {
            $partes[] = ['name' => 'ptt', 'contents' => '1'];
        }

        return $this->enviar('POST', '/api/send-media', ['multipart' => $partes]);
    }

    // ── Grupos ───────────────────────────────────────────────────

    /**
     * Grupos de que o número conectado participa.
     *
     * @return array<int,array{id:string,name:string}>
     */
    public function groups(): array
    {
        return $this->get('/api/groups');
    }

    /**
     * Assunto, dono e participantes de um grupo.
     *
     * O `id` do participante vem em LID (`...@lid`) e **não é telefone**; o
     * campo `number` traz o telefone quando o WhatsApp o expõe.
     */
    public function group(string $jid): array
    {
        return $this->get('/api/groups/'.rawurlencode($jid));
    }

    /** Envia texto para um grupo. */
    public function sendGroupMessage(string $groupId, string $message): array
    {
        return $this->post('/api/send-group-message', [
            'group_id' => $groupId,
            'message' => $message,
        ]);
    }

    /**
     * Envia um template para um grupo.
     *
     * @param  array<string,string>  $variables
     */
    public function sendGroupTemplate(string $groupId, string $templateId, array $variables = []): array
    {
        return $this->post('/api/send-group-message', [
            'group_id' => $groupId,
            'template_id' => $templateId,
            'variables' => $variables ?: null,
        ]);
    }

    // ── Consultas ────────────────────────────────────────────────

    /**
     * Confere se o número tem WhatsApp.
     *
     * Não envia mensagem e não consome a cota do plano.
     *
     * @return array{number:string,exists:bool,jid:?string}
     */
    public function checkNumber(string $number): array
    {
        return $this->get('/api/check-number', ['number' => $number]);
    }

    /** Atalho de leitura para o caso mais comum. */
    public function numberExists(string $number): bool
    {
        return (bool) ($this->checkNumber($number)['exists'] ?? false);
    }

    // ── Histórico ────────────────────────────────────────────────

    /**
     * Mensagens de uma conversa, das mais recentes para as mais antigas.
     *
     * Traz tambem o que voce enviou (from_me), com o status de entrega; nas
     * recebidas o status vem nulo. Guarda os ultimos 30 dias.
     *
     * @param  string  $chatJid  numero puro ou jid completo, inclusive de grupo
     * @param  int|null  $limit  maximo 200
     * @param  \DateTimeInterface|string|null  $before  para paginar
     * @return array<int,array>
     */
    public function history(string $chatJid, ?int $limit = null, $before = null): array
    {
        $query = ['chat_jid' => $chatJid];

        if ($limit !== null) {
            $query['limit'] = $limit;
        }

        if ($before !== null) {
            $query['before'] = $before instanceof \DateTimeInterface
                ? $before->format(\DateTimeInterface::ATOM)
                : $before;
        }

        return $this->get('/api/messages', $query);
    }

    // ── Webhook ──────────────────────────────────────────────────

    /**
     * Configuracao atual do webhook do dispositivo.
     *
     * Nao devolve o segredo; so setWebhook devolve. Sem assinatura explicita,
     * webhook_events vem com a lista completa de eventos.
     *
     * @return array{webhook_url:?string,webhook_status:int,webhook_events:array<int,string>}
     */
    public function webhook(): array
    {
        return $this->get('/api/webhook');
    }

    /**
     * Aponta o webhook para a sua URL e escolhe os eventos.
     *
     * A URL precisa ser um endereco http(s) publico: a API recusa endereco de
     * rede interna (localhost, 10.x, metadata da nuvem, nome de container).
     *
     * Reconfigurar nao troca o segredo, entao chamar de novo e seguro —
     * inclusive para reler o segredo, que o webhook() nao devolve.
     *
     * @param  array<int,string>  $events  vazio assina todos
     * @return array{webhook_url:string,webhook_status:int,webhook_events:array<int,string>,webhook_secret:string}
     */
    public function setWebhook(string $url, array $events = []): array
    {
        return $this->post('/api/webhook', [
            'webhook_url' => $url,
            'webhook_events' => $events ?: null,
        ]);
    }

    /** Desliga a entrega. O segredo e preservado para quando religar. */
    public function removeWebhook(): void
    {
        $this->delete('/api/webhook');
    }

    // ── Transporte ───────────────────────────────────────────────

    private function get(string $path, array $query = []): array
    {
        // Em GET as chaves vão na query string.
        $query = array_merge($query, [
            'authkey' => $this->authkey,
            'appkey' => $this->appkey,
        ]);

        return $this->enviar('GET', $path, ['query' => $query]);
    }

    private function post(string $path, array $body): array
    {
        $body = array_merge($body, [
            'authkey' => $this->authkey,
            'appkey' => $this->appkey,
        ]);

        return $this->enviar('POST', $path, ['json' => $this->limpar($body)]);
    }

    private function delete(string $path): array
    {
        return $this->enviar('DELETE', $path, ['json' => [
            'authkey' => $this->authkey,
            'appkey' => $this->appkey,
        ]]);
    }

    private function enviar(string $method, string $path, array $options): array
    {
        $options['headers'] = array_merge($options['headers'] ?? [], ['Accept' => 'application/json']);

        try {
            /** @var ResponseInterface $resposta */
            $resposta = $this->http->request($method, $this->baseUrl.$path, $options);
        } catch (GuzzleException $e) {
            throw new PainelzapException('Falha ao falar com a API: '.$e->getMessage(), 0, null);
        }

        $status = $resposta->getStatusCode();
        $texto = (string) $resposta->getBody();
        $corpo = json_decode($texto, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $corpo = $texto !== '' ? $texto : null;
        }

        if ($status < 200 || $status >= 300) {
            throw new PainelzapException($this->mensagemDeErro($corpo, $status), $status, $corpo);
        }

        // Os endpoints respondem {message_status, data}; devolvemos o data.
        if (is_array($corpo) && array_key_exists('data', $corpo)) {
            return $corpo['data'];
        }

        return is_array($corpo) ? $corpo : [];
    }

    /**
     * @param  array|string|null  $corpo
     */
    private function mensagemDeErro($corpo, int $status): string
    {
        if (is_array($corpo)) {
            if (isset($corpo['error']) && is_string($corpo['error'])) {
                return $corpo['error'];
            }

            if (isset($corpo['message']) && is_string($corpo['message'])) {
                return $corpo['message'];
            }
        }

        if (is_string($corpo) && $corpo !== '') {
            return $corpo;
        }

        return "A API respondeu {$status}.";
    }

    /** Tira os nulos para não mandar campo vazio onde a API espera ausência. */
    private function limpar(array $dados): array
    {
        return array_filter($dados, static function ($valor) {
            return $valor !== null;
        });
    }
}
