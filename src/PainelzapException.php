<?php

namespace Painelzap;

use RuntimeException;

/**
 * Erro de qualquer chamada à API.
 *
 * A API responde em formatos diferentes conforme o caso (`{error}` para
 * credencial, `{message}` para limite de plano, `{success,message,data}` para
 * validação); aqui vira uma mensagem só, com o corpo original em `body()`.
 */
class PainelzapException extends RuntimeException
{
    /** @var array|string|null */
    private $body;

    private int $status;

    /**
     * @param  array|string|null  $body
     */
    public function __construct(string $message, int $status, $body = null)
    {
        parent::__construct($message, $status);

        $this->status = $status;
        $this->body = $body;
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * Corpo cru devolvido pela API, para inspecionar erro de validação.
     *
     * @return array|string|null
     */
    public function body()
    {
        return $this->body;
    }

    /** Credencial inválida, app de outra conta, ou plano estourado. */
    public function naoAutorizado(): bool
    {
        return $this->status === 401;
    }

    /** Parâmetro faltando ou inválido. */
    public function invalido(): bool
    {
        return $this->status === 422 || $this->status === 400;
    }
}
