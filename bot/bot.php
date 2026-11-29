<?php
/* Assistente de email da Scooter & Quad.
 *
 * Corre de 2 em 2 minutos (tarefa agendada no Plesk):
 *   php /var/www/vhosts/scooterquad.duckdns.org/httpdocs/bot/bot.php
 *
 * Para cada caixa de reservas: lê os emails novos, ignora os automáticos,
 * pede ao assistente (Claude) a categoria e a resposta, e conforme o modo:
 *   rascunho   - grava a resposta na pasta Rascunhos da caixa, para a equipa rever e enviar
 *   automatico - envia a resposta e guarda uma cópia nos Enviados
 * Reservas e casos especiais geram sempre um aviso para a equipa.
 * Os emails NÃO são marcados como lidos: a equipa continua a vê-los como novos.
 *
 * Opções:
 *   --seco    só mostra o que faria: não grava, não envia, não guarda estado
 *
 * Configuração (fora do git): private/scooter-bot.php. Ver bot/config-bot.example.php. */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/lib/imap.php';
require __DIR__ . '/lib/mime.php';
require __DIR__ . '/lib/filtros.php';
require __DIR__ . '/lib/assistente.php';
require dirname(__DIR__) . '/site/api/smtp.php';

date_default_timezone_set('Atlantic/Cape_Verde');

$SECO = in_array('--seco', $argv, true);
$PRIVADO = getenv('SCOOTER_PRIVADO') ?: dirname(__DIR__, 2) . '/private';
$CFG = require "$PRIVADO/scooter-bot.php";
$ESTADO_F = "$PRIVADO/scooter-bot-estado.json";
$LOG_F = "$PRIVADO/scooter-bot.log";

function regista(string $t): void {
  global $LOG_F, $SECO;
  $linha = date('Y-m-d H:i:s') . " $t\n";
  if ($SECO) { echo $linha; return; }
  file_put_contents($LOG_F, $linha, FILE_APPEND | LOCK_EX);
}

if (($CFG['modo'] ?? 'desligado') === 'desligado' && !$SECO) exit(0);

/* uma execução de cada vez */
$trinco = fopen("$PRIVADO/scooter-bot.lock", 'c');
if (!$trinco || !flock($trinco, LOCK_EX | LOCK_NB)) exit(0);

$estado = is_file($ESTADO_F) ? (json_decode((string)file_get_contents($ESTADO_F), true) ?: []) : [];
$assistente = new Assistente((string)$CFG['anthropic_api_key'], __DIR__);
$dominio = $CFG['dominio'] ?? 'scooter-quad.com';
$maxPorExecucao = (int)($CFG['max_por_execucao'] ?? 10);
$maxPorRemetente = (int)($CFG['max_por_remetente_dia'] ?? 3);

foreach ($CFG['caixas'] as $loja) {
  $caixa = $loja['caixa'];
  try {
    $imap = new Imap($CFG['imap_host'] ?? 'imaps.aruba.it', (int)($CFG['imap_port'] ?? 993));
    $imap->login($caixa, $loja['pass']);
    [$validade, $uids] = $imap->uidsDesde('INBOX', $CFG['desde']);

    $e = &$estado['caixas'][$caixa];
    if (($e['validade'] ?? null) !== $validade) $e = ['validade' => $validade, 'feitos' => [], 'tentativas' => []];

    $tratados = 0;
    foreach ($uids as $uid) {
      if (isset($e['feitos'][$uid])) continue;
      if ($tratados >= $maxPorExecucao) break;
      $tratados++;

      $bruto = $imap->mensagem($uid);
      if ($bruto === null) { regista("$caixa uid $uid: mensagem vazia"); $e['feitos'][$uid] = time(); continue; }
      $email = Email::ler($bruto);
      $quem = $email->deEmail;

      $motivo = motivo_para_ignorar($email, $dominio);
      if ($motivo === null && count(array_filter($estado['remetentes'][$quem] ?? [], fn($t) => $t > time() - 86400)) >= $maxPorRemetente) {
        $motivo = "já recebeu $maxPorRemetente respostas nas últimas 24 h";
      }
      if ($motivo !== null) {
        regista("$caixa uid $uid de $quem: ignorado ($motivo)");
        $e['feitos'][$uid] = time();
        continue;
      }

      try {
        $r = $assistente->trata($email, $loja);

        $t = $r['tokens'];
        regista(sprintf('%s uid %d de %s: %s [%s] tokens %d+%d cache, %d saída. %s',
          $caixa, $uid, $quem, $r['categoria'], $r['idioma'], $t['entrada'], $t['cache_lida'], $t['saida'], $r['nota_equipa']));
        if ($SECO) {
          if ($r['resposta'] !== '') echo "---- resposta ----\n{$r['resposta']}\n------------------\n";
          continue;
        }

        $responde = in_array($r['categoria'], ['simples', 'reserva'], true) && trim($r['resposta']) !== '';
        if ($responde) {
          $msg = monta_resposta($CFG, $loja, $email, $r);
          if ($CFG['modo'] === 'automatico') {
            $destino = ($CFG['teste_para'] ?? '') !== '' ? $CFG['teste_para'] : $quem;
            smtp_envia(smtp_cfg($CFG, $loja), [$destino], $msg);
            $enviados = $imap->pastaEspecial('\\Sent', ['Sent', 'Inviata', 'Posta inviata', 'Enviados', 'INBOX.Sent']);
            if ($enviados !== null) $imap->grava($enviados, $msg, '\\Seen');
            $estado['remetentes'][$quem][] = time();
            regista("$caixa uid $uid: resposta enviada para $destino");
          } else {
            $rasc = $imap->pastaEspecial('\\Drafts', ['Drafts', 'Bozze', 'Rascunhos', 'INBOX.Drafts']);
            if ($rasc === null) throw new RuntimeException('pasta de rascunhos não encontrada');
            $imap->grava($rasc, $msg, '\\Draft \\Seen');
            regista("$caixa uid $uid: rascunho gravado em $rasc");
          }
        }
        if (in_array($r['categoria'], ['reserva', 'especial'], true)) {
          avisa_equipa($CFG, $loja, $email, $r['categoria'], $r['nota_equipa'], $responde ? $r['resposta'] : '');
        }
        $e['feitos'][$uid] = time();
        unset($e['tentativas'][$uid]);
      } catch (Throwable $erro) {
        /* não fica como tratado: tenta de novo na próxima execução, no máximo 3 vezes */
        $n = ($e['tentativas'][$uid] ?? 0) + 1;
        $e['tentativas'][$uid] = $n;
        regista("$caixa uid $uid de $quem: erro (tentativa $n): " . $erro->getMessage());
        if ($n >= 3) {
          $e['feitos'][$uid] = time();
          if (!$SECO) avisa_equipa($CFG, $loja, $email, 'erro', 'O assistente falhou 3 vezes com este email. Responder à mão.', '');
        }
      }
    }
    unset($e);
    $imap->sair();
  } catch (Throwable $erro) {
    regista("$caixa: " . $erro->getMessage());
  }
}

/* limpeza: esquecer o que tem mais de 90 dias */
$limite = time() - 90 * 86400;
foreach ($estado['caixas'] ?? [] as $c => $x) {
  $estado['caixas'][$c]['feitos'] = array_filter($x['feitos'], fn($t) => $t > $limite);
}
foreach ($estado['remetentes'] ?? [] as $q => $ts) {
  $ts = array_values(array_filter($ts, fn($t) => $t > time() - 86400));
  if ($ts) $estado['remetentes'][$q] = $ts; else unset($estado['remetentes'][$q]);
}
if (!$SECO) file_put_contents($ESTADO_F, json_encode($estado), LOCK_EX);

/* ---------------------------------------------------------------------- */

function smtp_cfg(array $cfg, array $loja): array {
  return ['smtp_host' => $cfg['smtp_host'] ?? 'smtps.aruba.it', 'smtp_port' => (int)($cfg['smtp_port'] ?? 587),
          'smtp_user' => $loja['caixa'], 'smtp_pass' => $loja['pass'], 'de' => $loja['caixa']];
}

function msg_id(string $caixa): string {
  return '<' . bin2hex(random_bytes(12)) . '@' . substr(strrchr($caixa, '@'), 1) . '>';
}

function corpo_texto(string $t): string {
  return rtrim(chunk_split(base64_encode($t), 76, "\r\n"));
}

/** resposta ao cliente, na mesma conversa (In-Reply-To / References) */
function monta_resposta(array $cfg, array $loja, Email $orig, array $r): string {
  $assunto = trim($r['assunto']) !== '' ? $r['assunto'] : 'Re: ' . $orig->assunto;
  $citacao = '';
  if ($orig->texto !== '') {
    $linhas = explode("\n", mb_substr($orig->texto, 0, 4000));
    $citacao = "\n\n" . ($orig->deNome ?: $orig->deEmail) . " escreveu:\n> " . implode("\n> ", $linhas);
  }
  $para = $orig->deNome !== '' ? cab_utf8($orig->deNome) . " <{$orig->deEmail}>" : "<{$orig->deEmail}>";
  $cab = [
    'Date: ' . date('r'),
    'From: ' . cab_utf8('Scooter & Quad ' . $loja['cidade']) . " <{$loja['caixa']}>",
    "To: $para",
    'Subject: ' . cab_utf8($assunto),
    'Message-ID: ' . msg_id($loja['caixa']),
  ];
  if ($orig->messageId !== '') {
    $cab[] = "In-Reply-To: {$orig->messageId}";
    $cab[] = 'References: ' . trim($orig->referencias . ' ' . $orig->messageId);
  }
  if ($cfg['modo'] === 'automatico') $cab[] = 'Auto-Submitted: auto-replied';   // RFC 3834: evita loops
  $cab[] = 'MIME-Version: 1.0';
  $cab[] = 'Content-Type: text/plain; charset=UTF-8';
  $cab[] = 'Content-Transfer-Encoding: base64';
  $texto = str_replace("\n", "\r\n", str_replace("\r\n", "\n", trim($r['resposta']) . $citacao));
  return implode("\r\n", $cab) . "\r\n\r\n" . corpo_texto($texto);
}

/** aviso interno para a equipa; responder ao aviso responde diretamente ao cliente */
function avisa_equipa(array $cfg, array $loja, Email $orig, string $tipo, string $nota, string $respostaDada): void {
  $avisar = $cfg['avisar'] ?? [];
  if (!$avisar) return;
  $titulos = ['reserva' => 'Pedido de reserva', 'especial' => 'Precisa de resposta', 'erro' => 'Erro do assistente'];
  $assunto = '[Assistente] ' . ($titulos[$tipo] ?? $tipo) . ': ' . $orig->assunto;
  $modo = $cfg['modo'] === 'automatico' ? 'enviada ao cliente' : 'gravada nos Rascunhos, por enviar';
  $texto = "$nota\n\n"
    . "Cliente: " . ($orig->deNome !== '' ? "{$orig->deNome} <{$orig->deEmail}>" : $orig->deEmail) . "\n"
    . "Caixa: {$loja['caixa']}\n\n"
    . ($respostaDada !== '' ? "Resposta do assistente ($modo):\n\n$respostaDada\n\n" : "O assistente não respondeu. Responder a este email responde diretamente ao cliente.\n\n")
    . "------ Email original ------\n"
    . "Assunto: {$orig->assunto}\n\n"
    . mb_substr($orig->texto, 0, 8000);
  $cab = [
    'Date: ' . date('r'),
    'From: ' . cab_utf8('Assistente Scooter & Quad') . " <{$loja['caixa']}>",
    'To: ' . implode(', ', array_map(fn($x) => "<$x>", $avisar)),
    'Reply-To: ' . ($orig->deNome !== '' ? cab_utf8($orig->deNome) . ' ' : '') . "<{$orig->deEmail}>",
    'Subject: ' . cab_utf8($assunto),
    'Message-ID: ' . msg_id($loja['caixa']),
    'Auto-Submitted: auto-generated',
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: base64',
  ];
  $texto = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $texto));
  try {
    smtp_envia(smtp_cfg($cfg, $loja), $avisar, implode("\r\n", $cab) . "\r\n\r\n" . corpo_texto($texto));
  } catch (Throwable $erro) {
    regista("aviso à equipa falhou: " . $erro->getMessage());
  }
}
