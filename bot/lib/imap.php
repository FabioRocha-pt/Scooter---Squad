<?php
/* Cliente IMAP mínimo sobre SSL (porta 993), sem a extensão php-imap
 * (removida do PHP 8.4). Só o que o bot precisa: ler mensagens sem as marcar
 * como lidas, e gravar mensagens noutra pasta (rascunhos, enviados). */

declare(strict_types=1);

final class Imap {
  /** @var resource */
  private $s;
  private int $n = 0;

  public function __construct(string $host, int $porta = 993) {
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
    $s = @stream_socket_client("ssl://$host:$porta", $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) throw new RuntimeException("ligação IMAP falhou: $errstr ($errno)");
    stream_set_timeout($s, 60);
    $this->s = $s;
    $saudacao = $this->linha();
    if (!str_starts_with($saudacao, '* OK')) throw new RuntimeException('IMAP saudação: ' . trim($saudacao));
  }

  public static function aspas(string $t): string {
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $t) . '"';
  }

  public function login(string $user, string $pass): void {
    $this->cmd('LOGIN ' . self::aspas($user) . ' ' . self::aspas($pass), '[credenciais]');
  }

  /** @return array{0:int,1:list<int>} [UIDVALIDITY, UIDs] das mensagens recebidas desde $desde (AAAA-MM-DD) */
  public function uidsDesde(string $pasta, string $desde): array {
    $r = $this->cmd('EXAMINE ' . self::aspas($pasta));   // só leitura: não mexe em \Seen
    $validade = 0;
    foreach ($r as $l) if (preg_match('/UIDVALIDITY (\d+)/', $l, $m)) $validade = (int)$m[1];
    $data = date('j-M-Y', strtotime($desde));
    $uids = [];
    foreach ($this->cmd("UID SEARCH SINCE $data") as $l) {
      if (str_starts_with($l, '* SEARCH')) {
        foreach (preg_split('/\s+/', trim(substr($l, 8))) as $u) if ($u !== '') $uids[] = (int)$u;
      }
    }
    sort($uids);
    return [$validade, $uids];
  }

  /** mensagem completa em bruto, sem a marcar como lida (BODY.PEEK) */
  public function mensagem(int $uid): ?string {
    $bruto = null;
    foreach ($this->cmd("UID FETCH $uid BODY.PEEK[]", null, true) as $parte) {
      if (is_array($parte)) $bruto = $parte[0];
    }
    return $bruto;
  }

  /** pasta com o atributo especial pedido (\Drafts, \Sent), ou o primeiro nome conhecido que exista */
  public function pastaEspecial(string $atributo, array $nomes): ?string {
    $existentes = [];
    foreach ($this->cmd('LIST "" "*"') as $l) {
      if (!preg_match('/^\* LIST \(([^)]*)\) (?:"[^"]*"|NIL) (.+)$/i', $l, $m)) continue;
      $nome = trim($m[2]);
      if ($nome !== '' && $nome[0] === '"') $nome = stripcslashes(substr($nome, 1, -1));
      if (stripos($m[1], $atributo) !== false) return $nome;
      $existentes[] = $nome;
    }
    foreach ($nomes as $n) foreach ($existentes as $e) if (strcasecmp($n, $e) === 0) return $e;
    return null;
  }

  public function grava(string $pasta, string $mensagem, string $flags): void {
    $tam = strlen($mensagem);
    $tag = $this->proxTag();
    fwrite($this->s, "$tag APPEND " . self::aspas($pasta) . " ($flags) {" . $tam . "}\r\n");
    $l = $this->linha();
    if (!str_starts_with($l, '+')) throw new RuntimeException('IMAP APPEND recusado: ' . trim($l));
    fwrite($this->s, $mensagem . "\r\n");
    $this->fim($tag, 'APPEND');
  }

  public function sair(): void {
    @fwrite($this->s, $this->proxTag() . " LOGOUT\r\n");
    @fclose($this->s);
  }

  /* ---------- protocolo ---------- */

  private function proxTag(): string { return 'b' . (++$this->n); }

  private function linha(): string {
    $l = fgets($this->s);
    if ($l === false) throw new RuntimeException('IMAP: ligação fechada');
    return $l;
  }

  /** @return list<string|array{0:string}> linhas da resposta (literais como [conteúdo]) */
  private function cmd(string $c, ?string $mostra = null, bool $literais = false): array {
    $tag = $this->proxTag();
    fwrite($this->s, "$tag $c\r\n");
    return $this->fim($tag, $mostra ?? $c, $literais);
  }

  private function fim(string $tag, string $mostra, bool $literais = false): array {
    $saida = [];
    while (true) {
      $l = $this->linha();
      while (preg_match('/\{(\d+)\}\r\n$/', $l, $m)) {   // literal: ler exatamente N bytes
        $falta = (int)$m[1];
        $conteudo = '';
        while ($falta > 0) {
          $bloco = fread($this->s, min(65536, $falta));
          if ($bloco === false || $bloco === '') throw new RuntimeException('IMAP: literal incompleto');
          $conteudo .= $bloco;
          $falta -= strlen($bloco);
        }
        if ($literais) $saida[] = [$conteudo];
        $l = $this->linha();
      }
      if (str_starts_with($l, "$tag ")) {
        if (!preg_match("/^$tag OK/i", $l)) throw new RuntimeException("IMAP '$mostra' respondeu: " . trim($l));
        return $saida;
      }
      $saida[] = rtrim($l, "\r\n");
    }
  }
}
