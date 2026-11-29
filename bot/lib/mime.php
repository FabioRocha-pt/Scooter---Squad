<?php
/* Leitura de emails (RFC 5322 / MIME): cabeçalhos, remetente e texto do corpo em UTF-8. */

declare(strict_types=1);

final class Email {
  /** @var array<string, list<string>> cabeçalhos em minúsculas, já descodificados */
  public array $cab = [];
  public string $texto = '';
  public string $deEmail = '';
  public string $deNome = '';
  public string $assunto = '';
  public string $messageId = '';
  public string $referencias = '';
  public bool $relatorio = false;   // multipart/report: aviso de entrega, resposta automática

  public function c(string $nome): string { return $this->cab[strtolower($nome)][0] ?? ''; }

  public static function ler(string $bruto): self {
    $e = new self();
    [$cabs, $corpo] = self::separa($bruto);
    $e->cab = self::cabecalhos($cabs);
    $e->assunto = self::palavras($e->c('subject'));
    $e->messageId = trim($e->c('message-id'));
    $e->referencias = trim($e->c('references'));
    [$e->deNome, $e->deEmail] = self::endereco(self::palavras($e->c('from')));
    $tipo = strtolower($e->c('content-type'));
    $e->relatorio = str_starts_with($tipo, 'multipart/report');
    [$plano, $html] = self::partes($e->cab, $corpo);
    $e->texto = trim($plano !== '' ? $plano : self::htmlParaTexto($html));
    return $e;
  }

  /** @return array{0:string,1:string} */
  private static function separa(string $bruto): array {
    $bruto = str_replace("\r\n", "\n", $bruto);
    $p = strpos($bruto, "\n\n");
    return $p === false ? [$bruto, ''] : [substr($bruto, 0, $p), substr($bruto, $p + 2)];
  }

  /** @return array<string, list<string>> */
  private static function cabecalhos(string $bloco): array {
    $bloco = preg_replace("/\n[ \t]+/", ' ', $bloco);   // desdobrar linhas continuadas
    $out = [];
    foreach (explode("\n", $bloco) as $l) {
      $p = strpos($l, ':');
      if ($p === false) continue;
      $out[strtolower(trim(substr($l, 0, $p)))][] = trim(substr($l, $p + 1));
    }
    return $out;
  }

  public static function palavras(string $s): string {
    if (!str_contains($s, '=?')) return $s;
    $r = @iconv_mime_decode($s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
    return $r === false ? $s : $r;
  }

  /** @return array{0:string,1:string} [nome, email] */
  public static function endereco(string $s): array {
    if (preg_match('/^\s*"?([^"<]*)"?\s*<([^>]+)>/', $s, $m)) return [trim($m[1]), strtolower(trim($m[2]))];
    return ['', strtolower(trim($s, " <>\t"))];
  }

  private static function param(string $valor, string $nome): string {
    return preg_match('/' . $nome . '\s*=\s*"?([^";]+)"?/i', $valor, $m) ? trim($m[1]) : '';
  }

  /** @return array{0:string,1:string} [texto simples, html] da primeira parte de cada tipo */
  private static function partes(array $cab, string $corpo): array {
    $tipo = $cab['content-type'][0] ?? 'text/plain';
    $tl = strtolower($tipo);
    if (str_starts_with($tl, 'multipart/')) {
      $lim = self::param($tipo, 'boundary');
      if ($lim === '') return ['', ''];
      $plano = ''; $html = '';
      foreach (explode("--$lim", $corpo) as $i => $parte) {
        if ($i === 0 || str_starts_with($parte, '--')) continue;
        $parte = ltrim($parte, "\n");
        [$c, $b] = self::separa($parte);
        $disp = strtolower(self::cabecalhos($c)['content-disposition'][0] ?? '');
        if (str_starts_with($disp, 'attachment')) continue;
        [$p, $h] = self::partes(self::cabecalhos($c), $b);
        if ($plano === '') $plano = $p;
        if ($html === '') $html = $h;
      }
      return [$plano, $html];
    }
    if (!str_starts_with($tl, 'text/')) return ['', ''];
    $cte = strtolower(trim($cab['content-transfer-encoding'][0] ?? ''));
    if ($cte === 'base64') $corpo = (string)base64_decode(preg_replace('/\s+/', '', $corpo));
    elseif ($cte === 'quoted-printable') $corpo = quoted_printable_decode($corpo);
    $charset = self::param($tipo, 'charset') ?: 'UTF-8';
    if (strcasecmp($charset, 'UTF-8') !== 0) {
      $conv = @mb_convert_encoding($corpo, 'UTF-8', $charset);
      if (is_string($conv)) $corpo = $conv;
    }
    if (!mb_check_encoding($corpo, 'UTF-8')) $corpo = mb_convert_encoding($corpo, 'UTF-8', 'ISO-8859-1');
    return str_starts_with($tl, 'text/html') ? ['', $corpo] : [$corpo, ''];
  }

  public static function htmlParaTexto(string $h): string {
    if ($h === '') return '';
    $h = preg_replace('#<(script|style|head)\b.*?</\1>#is', '', $h);
    $h = preg_replace('#<br\s*/?>|</(p|div|tr|li|h\d)>#i', "\n", $h);
    $t = html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = preg_replace("/[ \t]+/", ' ', $t);
    return trim(preg_replace("/\n\s*\n+/", "\n\n", $t));
  }
}
