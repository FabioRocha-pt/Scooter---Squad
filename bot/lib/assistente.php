<?php
/* Classifica um email e escreve a resposta, com a API da Anthropic (Claude). */

declare(strict_types=1);

use Anthropic\Client;

final class Assistente {
  /* o modelo mais barato: chega para classificar emails e responder a perguntas de clientes */
  public const MODELO = 'claude-haiku-5-5';

  private Client $cliente;
  private string $instrucoes;
  private string $conhecimento;

  public function __construct(string $apiKey, string $pastaBot) {
    $this->cliente = new Client(apiKey: $apiKey);
    $this->instrucoes = (string)file_get_contents("$pastaBot/instrucoes.md");
    $this->conhecimento = (string)file_get_contents("$pastaBot/conhecimento.md");
    if ($this->instrucoes === '' || $this->conhecimento === '') throw new RuntimeException('faltam instrucoes.md ou conhecimento.md');
  }

  /**
   * @param array{ilha:string,cidade:string,whatsapp:string,caixa:string} $loja
   * @return array{categoria:string,idioma:string,assunto:string,resposta:string,nota_equipa:string,recusado:bool,tokens:array<string,int>}
   */
  public function trata(Email $e, array $loja): array {
    $email = "Caixa que recebeu: {$loja['caixa']} (loja de {$loja['cidade']}, {$loja['ilha']}; WhatsApp {$loja['whatsapp']})\n"
      . 'Data de hoje: ' . date('Y-m-d') . "\n\n"
      . "<email>\n"
      . 'De: ' . ($e->deNome !== '' ? "{$e->deNome} <{$e->deEmail}>" : $e->deEmail) . "\n"
      . "Assunto: {$e->assunto}\n\n"
      . mb_substr($e->texto, 0, 40000) . "\n"
      . "</email>";

    $esquema = [
      'type' => 'object',
      'properties' => [
        'categoria'   => ['type' => 'string', 'enum' => ['simples', 'reserva', 'especial', 'ignorar']],
        'idioma'      => ['type' => 'string', 'description' => 'código do idioma do cliente: pt, en, it, fr, es, de...'],
        'assunto'     => ['type' => 'string', 'description' => 'assunto da resposta, normalmente "Re: " + o assunto original'],
        'resposta'    => ['type' => 'string', 'description' => 'texto completo da resposta ao cliente; vazio em especial e ignorar'],
        'nota_equipa' => ['type' => 'string', 'description' => 'nota curta em português para a equipa'],
      ],
      'required' => ['categoria', 'idioma', 'assunto', 'resposta', 'nota_equipa'],
      'additionalProperties' => false,
    ];

    $msg = $this->cliente->messages->create(
      model: self::MODELO,
      maxTokens: 16000,
      system: [
        ['type' => 'text', 'text' => $this->instrucoes],
        ['type' => 'text', 'text' => $this->conhecimento, 'cacheControl' => ['type' => 'ephemeral', 'ttl' => '1h']],
      ],
      messages: [['role' => 'user', 'content' => $email]],
      outputConfig: [
        'effort' => 'medium',
        'format' => ['type' => 'json_schema', 'schema' => $esquema],
      ],
    );

    $u = $msg->usage;
    $tokens = [
      'entrada' => (int)$u->inputTokens,
      'cache_lida' => (int)($u->cacheReadInputTokens ?? 0),
      'cache_criada' => (int)($u->cacheCreationInputTokens ?? 0),
      'saida' => (int)$u->outputTokens,
    ];

    $stop = is_string($msg->stopReason) ? $msg->stopReason : ($msg->stopReason->value ?? '');
    if ($stop === 'refusal' || $stop === 'max_tokens') {
      return ['categoria' => 'especial', 'idioma' => '', 'assunto' => '', 'resposta' => '',
              'nota_equipa' => "O assistente não conseguiu tratar este email ($stop). Responder à mão.",
              'recusado' => true, 'tokens' => $tokens];
    }

    $json = null;
    foreach ($msg->content as $b) {
      if ($b->type === 'text') { $json = json_decode($b->text, true); break; }
    }
    if (!is_array($json) || !isset($json['categoria'])) throw new RuntimeException('resposta da IA sem o formato esperado');
    /* regra da empresa: um parágrafo por linha, sem linhas vazias entre parágrafos */
    $json['resposta'] = trim((string)preg_replace('/\R(\h*\R)+/u', "\n", (string)($json['resposta'] ?? '')));
    $json['recusado'] = false;
    $json['tokens'] = $tokens;
    return $json;
  }
}
