<?php
/* Copiar para o servidor como:
 *   /var/www/vhosts/scooterquad.duckdns.org/private/scooter-bot.php
 * (fora da raiz pública e fora do git: o repositório é público).
 * Nunca pôr aqui passwords reais e fazer commit. */
return [
  /* desligado  - o bot não faz nada
     rascunho   - grava as respostas nos Rascunhos da caixa, a equipa revê e envia
     automatico - envia as respostas sozinho (reservas e casos especiais avisam sempre a equipa) */
  'modo' => 'rascunho',

  /* chave da API da Anthropic (console.anthropic.com → API keys).
     Definir lá um limite mensal de gastos, por exemplo 20 USD. */
  'anthropic_api_key' => 'COLOCAR_AQUI',

  /* só trata emails recebidos a partir deste dia (AAAA-MM-DD): evita responder ao histórico */
  'desde' => '2026-12-01',

  'dominio'   => 'scooter-quad.com',
  'imap_host' => 'imaps.aruba.it', 'imap_port' => 993,
  'smtp_host' => 'smtps.aruba.it', 'smtp_port' => 587,   // a Hetzner bloqueia 25 e 465

  /* quem recebe os avisos de reservas, casos especiais e erros */
  'avisar' => ['admin@scooter-quad.com'],

  /* em testes no modo automatico: as respostas vão para aqui em vez de para o cliente. '' = normal */
  'teste_para' => '',

  'max_por_execucao'      => 10,  // emails tratados por caixa em cada execução
  'max_por_remetente_dia' => 3,   // respostas automáticas ao mesmo remetente em 24 h (anti-loop)

  'caixas' => [
    ['caixa' => 'reservas.mindelo@scooter-quad.com', 'pass' => 'COLOCAR_AQUI',
     'ilha' => 'São Vicente', 'cidade' => 'Mindelo', 'whatsapp' => '+238 9585176'],
    ['caixa' => 'reservas.praia@scooter-quad.com', 'pass' => 'COLOCAR_AQUI',
     'ilha' => 'Santiago', 'cidade' => 'Praia', 'whatsapp' => '+238 9544473'],
  ],
];
