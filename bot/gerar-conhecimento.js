/* Gera bot/conhecimento.md a partir das regras da empresa (bot/regras.md) e dos dados do
 * site (site/assets/data.js e i18n.js). As regras vêm primeiro e prevalecem sobre o site.
 * O assistente de email responde SÓ com base neste ficheiro.
 *
 * Correr sempre que as regras, os preços, as condições ou os textos do site mudarem:
 *   node bot/gerar-conhecimento.js
 * e fazer commit do conhecimento.md gerado. */

'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const raiz = path.join(__dirname, '..');
const ctx = {};
vm.createContext(ctx);
for (const f of ['site/assets/data.js', 'site/assets/i18n.js']) {
  /* "const" no topo não fica visível no contexto; "var" fica */
  const codigo = fs.readFileSync(path.join(raiz, f), 'utf8').replace(/^const /gm, 'var ');
  vm.runInContext(codigo, ctx, { filename: f });
}

/* tira imagens, mapas e outros campos que não interessam para responder a clientes */
const limpa = (v) => JSON.parse(JSON.stringify(v, (k, x) =>
  ['imgs', 'img', 'mapa', 'fundo', 'pagina', 'waLink', 'link', 'fichaKeys', 'equipaKeys'].includes(k) ? undefined : x));

const hoje = new Date().toISOString().slice(0, 10);
const promocoes = (ctx.PROMOCOES || []).filter(p => !p.validade || p.validade >= hoje);
const usados = (ctx.USADOS || []).filter(u => u.estado === 'disponivel');

const dados = {
  nota_precos: 'Dados do site. Onde divergirem das regras da empresa, valem as regras. '
    + 'Preços em pares [CVE, EUR], IVA incluído. 1 EUR = 110,265 CVE (paridade fixa). '
    + 'Nas scooters, os pares de cada linha estão pela ordem dos modelos: T9, T11, T12. '
    + 'A MITT GT-MAX 330 (só em Santiago) custa 38 EUR por dia.',
  contactos: ctx.CONTACTOS,
  horario: ctx.HORARIO,
  ilhas: limpa(ctx.ILHAS),
  frota_por_ilha: limpa(ctx.FROTA),
  precos_scooter: ctx.PRECOS_SCOOTER,
  precos_quad: ctx.PRECOS_QUAD,
  excursoes_so_sao_vicente: limpa(ctx.EXCURSOES_ATIVAS),
  automoveis_so_santiago: limpa(ctx.AUTOMOVEIS),
  usados_a_venda: limpa(usados),
  promocoes_ativas: promocoes
};

const regras = fs.readFileSync(path.join(__dirname, 'regras.md'), 'utf8').trim();

const pt = ctx.I18N.pt;
const seccoes = ['home', 'svc', 'svcDesc', 'carros', 'seguroDestaque', 'info', 'horario', 'precos',
  'ilha', 'usados', 'produto', 'sobre', 'faq', 'legal'];
const textos = {};
for (const s of seccoes) if (pt[s] !== undefined) textos[s] = pt[s];

const md = `# Base de conhecimento — Scooter & Quad (Cabo Verde)

Gerado automaticamente em ${hoje} a partir de bot/regras.md e do site www.scooter-quad.com.
Não editar à mão: alterar bot/regras.md ou o site e correr \`node bot/gerar-conhecimento.js\`.

## Regras da empresa (prevalecem sobre os dados do site)

${regras}

## Dados do site (preços, frota, contactos, horário)

\`\`\`json
${JSON.stringify(dados, null, 1)}
\`\`\`

## Textos do site em português (FAQ, condições, serviços, termos)

\`\`\`json
${JSON.stringify(textos, null, 1)}
\`\`\`
`;

const destino = path.join(__dirname, 'conhecimento.md');
fs.writeFileSync(destino, md);
console.log(`escrito ${path.relative(raiz, destino)} (${md.length} caracteres)`);
