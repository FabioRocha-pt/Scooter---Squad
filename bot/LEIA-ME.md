# Assistente de email

Lê as caixas `reservas.mindelo@` e `reservas.praia@` e responde aos clientes com o Claude Haiku 5.5, a partir dos dados do site.

| Tipo de email | O que o bot faz |
|---|---|
| Pergunta simples (preços, veículos, documentos…) | Responde |
| Pedido de reserva | Responde sem confirmar nada e avisa a equipa |
| Reclamação, danos, pagamentos, dúvidas | Não responde, avisa a equipa |
| Spam, newsletters, automáticos, formulário do site | Ignora |

No modo `rascunho`, as respostas ficam na pasta Rascunhos da caixa para alguém rever e enviar. No modo `automatico`, são enviadas logo. Os emails nunca são marcados como lidos.

## Ficheiros

- `bot.php`: o programa (corre pela linha de comandos)
- `instrucoes.md`: as regras do assistente. Pode ser editado
- `regras.md`: as regras da empresa para responder a pedidos (preços, contagem de dias, sinal, cartas). Vêm do cliente e prevalecem sobre os dados do site. Edita-se à mão quando o cliente muda uma regra
- `conhecimento.md`: gerado a partir do `regras.md` e do site. **Não editar à mão**
- `gerar-conhecimento.js`: gera o `conhecimento.md`. Correr `node bot/gerar-conhecimento.js` sempre que as regras, os preços ou os textos do site mudam
- `config-bot.example.php`: modelo da configuração privada

## Instalação no servidor

1. `cd httpdocs/bot && composer install --no-dev` (a pasta `vendor/` não está no git)
2. Copiar `config-bot.example.php` para `private/scooter-bot.php` e preencher a chave da API e as passwords das caixas
3. Testar sem efeitos: `php httpdocs/bot/bot.php --seco`
4. Tarefa agendada no Plesk, de 2 em 2 minutos: `php /var/www/vhosts/scooterquad.duckdns.org/httpdocs/bot/bot.php`

O registo fica em `private/scooter-bot.log` e o estado (emails já tratados) em `private/scooter-bot-estado.json`.

## Custo

Com o Haiku 5.5, cada email custa cerca de 0,2 a 0,3 cêntimos de dólar. 1.000 emails por mês ficam abaixo de 3 USD. Definir um limite mensal na consola da Anthropic.
