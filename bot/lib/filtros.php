<?php
/* Emails a que o bot nunca responde, decididos antes de chamar a IA.
 * Servem sobretudo para evitar loops (dois robôs a responderem um ao outro). */

declare(strict_types=1);

/** devolve o motivo para ignorar, ou null se o email pode seguir para o assistente */
function motivo_para_ignorar(Email $e, string $dominioProprio): ?string {
  $de = $e->deEmail;
  if ($de === '' || !str_contains($de, '@')) return 'sem remetente';

  /* emails do próprio domínio: os pedidos do formulário do site (tratados pela equipa)
     e as próprias respostas do bot */
  if (str_ends_with($de, '@' . $dominioProprio)) return 'remetente do próprio domínio (formulário do site ou equipa)';

  $local = strstr($de, '@', true);
  if (preg_match('/^(no-?reply|do-?not-?reply|mailer-daemon|postmaster|bounce|bounces|notifications?|newsletter|news|info-noreply)\b/i', $local)) {
    return 'endereço automático';
  }

  $auto = strtolower($e->c('auto-submitted'));
  if ($auto !== '' && $auto !== 'no') return 'resposta automática (Auto-Submitted)';
  if (preg_match('/^(bulk|list|junk|auto_reply)$/i', trim($e->c('precedence')))) return 'envio em massa (Precedence)';
  if ($e->c('list-id') !== '' || $e->c('list-unsubscribe') !== '') return 'newsletter ou lista de correio';
  if ($e->c('x-autoreply') !== '' || $e->c('x-autorespond') !== '') return 'resposta automática';
  if (stripos($e->c('x-auto-response-suppress'), 'all') !== false && $e->c('x-ms-exchange-generated-message-source') !== '') return 'resposta automática (Exchange)';
  if ($e->relatorio) return 'aviso de entrega';
  if (preg_match('/^\s*yes/i', $e->c('x-spam-flag')) || preg_match('/^\s*\*{5,}/', $e->c('x-spam-level'))) return 'marcado como spam';
  if (preg_match('/^(auto(matic)? ?reply|out of office|fuori sede|absence|risposta automatica|réponse automatique|resposta autom)/i', $e->assunto)) {
    return 'resposta automática (assunto)';
  }
  if (trim($e->texto) === '') return 'sem texto';
  return null;
}
