# CLAUDE.md

Contexto do sistema MES/OEE (Chesiquímica) para o Claude Code. Leia isto
antes de mexer em qualquer arquivo — evita repetir bugs já resolvidos e
mantém consistência com o que já existe.

## O que é o projeto

Sistema MES/OEE (Manufacturing Execution System / Overall Equipment
Effectiveness) vendido para a Chesiquímica. Cobre programação de ordens
de produção (PCP), separação de almoxarifado, formulação, apontamento
de produção pelo operador de linha, e cadastros gerais (produtos,
insumos, linhas, usuários, motivos de parada).

- **Stack**: PHP puro com PDO (sem framework), MariaDB 10.4.32, Tailwind
  CSS via CDN, JavaScript vanilla (sem build step, sem npm).
- **Ambiente**: XAMPP local. Sem Composer nem `vendor/` versionado no
  repo do zero — quando uma feature precisa de `PhpOffice\PhpSpreadsheet`
  ou `Dompdf`, assuma que já foi rodado `composer require` e que
  `vendor/autoload.php` existe.
- **Sem framework de views**: cada `.php` é uma página completa
  (HTML + PHP + JS inline no mesmo arquivo). Não sugerir migrar pra
  MVC/framework a menos que pedido explicitamente.
- **Deploy**: o usuário sobe os arquivos manualmente pro servidor.
  **Sempre entregue o arquivo inteiro modificado** (ou o patch exato de
  onde colar) — nunca assuma que ele vai mesclar trechos manualmente.
  Já causou bugs reais de arquivos desatualizados no servidor.

## Papéis e autenticação

Dois tipos de login, nunca confundir:

- **Usuário corporativo** (`usuarios` table): `$_SESSION['tipo_acesso'] = 'usuario'`,
  `$_SESSION['setor']` ∈ `PCP`, `ALMOXARIFADO`, `FORMULACAO`, `ADMIN`.
  Senha com `password_hash()`.
- **Linha de produção** (`linhas` table, chão de fábrica): `$_SESSION['tipo_acesso'] = 'linha'`,
  `$_SESSION['linha_id']`, `$_SESSION['nome']` (nome de exibição = `strtoupper(login)`,
  **não existe coluna de nome separada** — não peça "nome" em formulários de linha).
  Senha com `password_hash()`, igual aos usuários (`index.php` valida com
  `password_verify`). Linhas antigas gravadas em texto puro são aceitas uma
  vez no login e convertidas pra hash na hora.

Permissões por setor (decisão do gerente): **PCP só gerencia Produtos &
Insumos** (`produtos.php`, importação, logs de importação). Linhas,
Usuários e Motivos de Parada são **exclusivos do ADMIN**. O menu do header
e as abas de `nav_cadastros.php` só mostram ao PCP o que ele consegue abrir.

Todo arquivo `.php` que serve uma tela ou endpoint começa com uma
checagem de sessão no topo, no formato:

```php
if (!isset($_SESSION['tipo_acesso']) || $_SESSION['tipo_acesso'] !== 'usuario' || !in_array($_SESSION['setor'], ['ADMIN', 'PCP'], true)) {
    header("Location: index.php");
    exit;
}
```

Ao dar acesso de um setor a uma tela nova, **procure TODOS os arquivos
que essa tela chama por trás** (endpoints AJAX, processadores de form,
downloads) — história real: liberar `cadastros.php` pro PCP sem liberar
`importa_cadastros.php`, `busca_cadastro.php` e `baixar_log_importacao.php`
juntos quebrou a importação por planilha silenciosamente.

## Segurança (regras já aplicadas — manter em código novo)

- **Config global**: `shared/config.php` (incluído no topo do `conexao.php`)
  fixa o fuso em `America/Sao_Paulo` (o php.ini do XAMPP vem Europe/Berlin)
  e carrega `shared/seguranca.php`. No servidor, o `conexao.php` tem
  credenciais próprias — nunca sobrescrever o arquivo inteiro; só garantir
  a linha `require_once __DIR__ . '/config.php';`.
- **CSRF**: `shared/seguranca.php` bloqueia POST cujo `Origin`/`Referer`
  seja de outro host. Todo endpoint novo que grava deve incluir
  `conexao.php` (já é o padrão).
- **XSS**: todo texto vindo do banco é escapado — `htmlspecialchars()` no
  PHP e `escaparHtml()` no JS antes de `innerHTML`. Em `onclick` gerado
  por JS, passar valores como `escaparHtml(JSON.stringify(valor))`.
  Notificações carregam texto digitado por outros setores (motivo de
  troca de OP, observação de pendência) — nunca renderizar cru.
- Todo endpoint (inclusive AJAX de busca) checa sessão/setor no topo.
- `acao_apontamento.php` nunca confia em `op_id`/`apontamento_id` do
  formulário: valida que o turno é da linha logada e está aberto
  (`FOR UPDATE`), o que também barra duplo envio de "Finalizar".
- PCP só edita/cancela OP em status pré-produção (`PROGRAMADO`,
  `AGUARDANDO *`, `PENDENCIA`). Em produção/pausada/finalizada/cancelada,
  bloqueado no servidor e o card esconde os botões.

## Convenções de banco

- Valores de ENUM **sem acento**: `'PROGRAMADO'`, `'AGUARDANDO FORMULACAO'`,
  `'AGUARDANDO ALMOXARIFADO'`, `'AGUARDANDO INICIO'`, `'PRODUCAO INICIADA'`,
  `'PRODUCAO FINALIZADA'`, `'PAUSADO'`, `'CANCELADO'`, `'PENDENCIA'`.
- `normalizaStatus()` (em `card_op.php`) remove acentos de strings de
  status pra comparação — sempre usar essa função em vez de comparar
  string crua quando o valor pode ter vindo de fonte inconsistente.
- `op_sistema` em `ordens_producao` é `UNIQUE`. Pra reaproveitar um
  número de OP cancelada: renomear a cancelada antiga (`{numero}-CANC-{id}`)
  em vez de remover a constraint — evita `JOIN` ambíguo em qualquer
  lugar que casa por `apontamentos.ordem_producao = ordens_producao.op_sistema`.
- `ordem_fila` define prioridade na esteira do PCP (**menor número =
  maior prioridade**). Toda rotina que insere uma OP nova (manual ou
  importação por planilha) **precisa** calcular e setar esse campo
  explicitamente (`MAX(ordem_fila) + 1` por linha) — se ficar `NULL`,
  a OP fura a fila na frente de tudo (NULL ordena antes de qualquer
  número no MySQL).
- `atualizado_em` (`TIMESTAMP ... ON UPDATE CURRENT_TIMESTAMP`) em
  `ordens_producao` alimenta o mecanismo de "há atualizações" (polling)
  — não precisa tocar nela manualmente em nenhum `UPDATE`, o MySQL cuida.
- Datas sempre em formato brasileiro (DD/MM/YYYY). Ao ler datas de
  planilha Excel via PhpSpreadsheet, **sempre** usar
  `$sheet->toArray(null, true, false, false)` (formatData=false) pra
  pegar o número de série bruto em vez do texto já formatado — texto
  formatado pode vir em mm/dd/yyyy dependendo da config regional de
  quem editou a planilha, causando inversão de dia/mês.

## Duas ações distintas no apontamento do operador

Não confundir nem fundir essas duas — são conceitualmente diferentes:

- **"Finalizar Turno"**: o operador diz que a OP terminou. Sempre marca
  `PRODUCAO FINALIZADA`, mesmo que a quantidade não bata a meta (avisa
  antes com confirmação, mas respeita a decisão).
- **"Encerrar o Dia"**: o operador diz que NÃO terminou e quer continuar
  amanhã. Sempre volta pra `AGUARDANDO INICIO`, independente da
  quantidade lançada (mesmo que por acaso bata 100%).

Ambas salvam produção/perdas e calculam OEE da mesma forma — só o
status final e a mensagem de notificação divergem.

## PENDENCIA é um status só, compartilhado por Almoxarifado e Formulação

O enum tem um único `PENDENCIA`. Quem tem pendência em aberto é decidido
pelo **último registro de cada setor** (`separacoes_almoxarifado.status =
'ESTOQUE_INSUFICIENTE'` / `formulacoes.status = 'PENDENCIA'`). Regras:

- As listas de cada setor filtram também pela própria data: Almox só vê
  OP com `data_separacao IS NULL`, Formulação só com `data_formulacao IS NULL`
  (senão uma pendência do outro setor fazia a OP voltar pra fila de quem já
  concluiu, e a reconfirmação apagava a pendência alheia).
- Ao confirmar, se o **outro** setor tem pendência aberta, a OP continua
  `PENDENCIA`; só vira `AGUARDANDO INICIO` quando os dois concluíram.
- A observação do Almox ao separar fica no log, não em
  `observacao_almoxarifado` (que é a nota do PCP) — o card mostra as duas.

## Métrica do PCP: "Dias de Produção Programados" (não usar prazo/atraso)

O PCP **não usa mais** a lógica de Hoje/Atrasada/Futura baseada em
`data_planejada` — decisão explícita do gerente, porque a fábrica não
consegue prever em qual dia exato uma OP vai rodar (muito imprevisível),
então classificar por atraso de data virava ruído (tudo "atrasado" o
tempo todo). **Não reintroduzir lógica de prazo/atraso baseada em data**
sem alinhamento explícito.

A métrica atual é neutra em relação a datas: `SUM(quantidade_planejada)`
de toda OP com status fora de `PRODUCAO FINALIZADA`/`CANCELADO`, dividido
pela `capacidade_dia` da linha (soma pra fábrica/global) = "quantos dias
de trabalho essa linha/fábrica tem na fila". Calculada nos 3 escopos
(Global/Fábrica/Linha) com o mesmo padrão de pré-renderização + troca de
visibilidade via JS já descrito acima.

## "Retomada" e "Interrompida" — cuidado na condição de filtro

Duas situações especiais de uma OP, ambas **calculadas na hora**
(não são status guardado no banco):

- **Retomada**: tem produção de turno(s) anterior(es) mas ainda não
  terminou. A condição correta é `0 < quantidade_apontada < quantidade_planejada`
  **E** status fora de `PRODUCAO FINALIZADA`/`CANCELADO`. Um bug real já
  aconteceu aqui: checar só `quantidade_apontada > 0` marca **qualquer**
  OP já produzida (inclusive as finalizadas normalmente, já que toda OP
  concluída passa por ter `quantidade_apontada > 0`) como "retomada".
- **Interrompida**: existe um apontamento com `situacao = 'INTERROMPIDO'`
  e `motivo_interrupcao` preenchido pra aquele `op_sistema` (ação
  "Trocar de OP" do operador).

Essa lógica está hoje em 3 lugares que precisam ficar consistentes:
`card_op.php` (badge visual), `programacao_pcp.php` (contadores dos
filtros) e `exportar_pcp.php` (coluna Situação + filtro de exportação).

## UI / estilo de código

- Design flat, minimalista, **não parecer gerado por IA**: sem
  gradientes, sem glow/sombras exageradas, bordas finas.
- Botões primários: `bg-slate-900` / `hover:bg-black`.
- Tailwind via CDN (`<script src="https://cdn.tailwindcss.com">`), sem
  build step.
- Modais usam `<dialog>` nativo (`showModal()` / `.close()`), não
  biblioteca externa.
- **Nunca duplicar `id` no HTML.** Causa comportamento imprevisível de
  navegador (`getElementById`, `list=""` de datalist, etc. resolvem de
  forma inconsistente com IDs repetidos) — já causou bugs reais aqui.
- `<datalist>` referenciado por um `<input list="...">` que fica dentro
  de um `<dialog>` pode ter o dropdown cortado se o `<dialog>` tiver
  `overflow-hidden`, ou pode falhar em navegadores mais antigos se o
  `<datalist>` estiver fora do `<dialog>`. Preferir manter o
  `<datalist>` dentro do próprio `<dialog>` que o usa, e evitar
  `overflow-hidden` na tag `<dialog>` (compensar arredondamento de canto
  aplicando `rounded-t-*` no elemento de cabeçalho interno em vez disso).
- Padrão de cards de OP: `render_op_card()` em `card_op.php`, reutilizado
  em `programacao_pcp.php`, `separacao_almoxarifado.php`, `formulacao.php`.
  Mudança de layout/campo do card deve passar por essa função central,
  não duplicar HTML de card em cada tela.
- Padrão de "métricas por escopo" (Global / Fábrica / Linha): pré-renderizar
  os 3 blocos no PHP (cada um com seu `id`), e o JS só troca qual fica
  visível via `classList` — não recalcular via fetch a cada troca de aba.

## Mecanismo de "há atualizações" (polling)

Cada tela principal (`programacao_pcp.php`, `separacao_almoxarifado.php`,
`formulacao.php`, `apontamento.php`) tem um endpoint próprio
(`pcp_checar_atualizacoes.php`, `almox_checar_atualizacoes.php`, etc.)
que faz só `SELECT MAX(atualizado_em) FROM ordens_producao` — barato de
propósito, roda a cada ~25s via `setInterval`. Se o valor mudou desde a
última checagem: se o usuário está ocupado (modal aberta, campo em
foco), mostra uma faixa "Atualizar agora"; se está ocioso, recarrega a
página sozinho. Reaproveitar esse padrão pra qualquer tela nova que
precise refletir mudanças de outros usuários sem F5.

## Como trabalhar nesse projeto

- **Diagnóstico de causa raiz antes de mexer em código.** Preferir
  explicar o porquê do bug antes de aplicar a correção.
- **Não fazer mudança de lógica que não foi pedida.** Se notar um bug
  correlato enquanto mexe em algo, mencionar e perguntar antes de
  corrigir por conta própria (exceção: bugs triviais e claramente
  seguros, tipo um `htmlspecialchars(null)` deprecated).
- **Sempre testar de verdade antes de entregar**, quando possível: rodar
  contra um MariaDB local com schema mínimo reproduzindo o cenário,
  não só validar sintaxe. Preferir isso a alegar que "deveria funcionar".
  Quando a feature depender de `PhpOffice\PhpSpreadsheet` ou `Dompdf` e
  essas bibliotecas não estiverem instaláveis no ambiente de teste
  (bloqueio de rede pro Composer), criar um stub mínimo em
  `vendor/autoload.php` simulando só os métodos realmente usados, e
  validar a lógica de dados através dele — não pular o teste por causa
  da lib faltando.
- Ao pedir só "os patches" ou "o que precisa mudar", **não reescrever o
  arquivo inteiro** — mostrar exatamente o trecho antes/depois.
- Toda comunicação e todo comentário de código em **português do
  Brasil**.
- **Arquivo desatualizado no servidor é a causa mais comum de "isso não
  bate com o que você me mostrou".** Antes de investigar um bug novo
  quando o comportamento relatado não bate com o que foi validado,
  perguntar se o arquivo entregue foi realmente o que subiu pro
  servidor (substituição completa, não merge manual de trechos). Já
  aconteceu várias vezes nesse projeto. Considerar sugerir `git` local
  (mesmo sem repositório remoto) pra eliminar essa dúvida com um `diff`
  real em vez de comparação manual de código colado no chat.    