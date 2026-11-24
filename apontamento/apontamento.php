<?php
session_start();
require __DIR__ . '/../shared/conexao.php';
require_once __DIR__ . '/../shared/notificacoes.php';
if (!isset($_SESSION['linha_id']) || ($_SESSION['tipo_acesso'] ?? null) !== 'linha') {
    header("Location: ../index.php");
    exit;
}
$linha_logada_id = (int)$_SESSION['linha_id'];
try {
    $assinatura_inicial = $pdo->query("SELECT MAX(atualizado_em) FROM ordens_producao")->fetchColumn();
} catch (PDOException $e) {
    $assinatura_inicial = null;
}
try {
    $motivos = $pdo->query("SELECT id, codigo, descricao FROM motivos_parada ORDER BY descricao")->fetchAll(PDO::FETCH_ASSOC);

    // 1. Busca a soma total de produtos fabricados HOJE por esta linha
    $stmt_total = $pdo->prepare("
        SELECT IFNULL(SUM(ap.producao_boas), 0) 
        FROM apontamento_producao ap 
        JOIN apontamentos a ON ap.apontamento_id = a.id 
        WHERE a.linha_id = ? AND DATE(a.data_registro) = CURDATE()
    ");
    $stmt_total->execute([$linha_logada_id]);
    $total_hoje = $stmt_total->fetchColumn();

    // 2. Verifica se existe algum apontamento EM ANDAMENTO (hora_fim nula)
    $stmt_ativo = $pdo->prepare("
        SELECT a.*, o.id as op_id, o.status as op_status 
        FROM apontamentos a 
        JOIN ordens_producao o ON a.ordem_producao = o.op_sistema 
        WHERE a.linha_id = ? AND a.hora_fim IS NULL 
        ORDER BY a.id DESC LIMIT 1
    ");
    $stmt_ativo->execute([$linha_logada_id]);
    $apontamento_ativo = $stmt_ativo->fetch(PDO::FETCH_ASSOC);

    // 3. Busca a Fila de OPs -- inclui os status intermediários do duplo gate
    // (Separação/Formulação) pra não sumir da tela quando falta só um dos dois.
    // Ordenada por ordem_fila: é a prioridade que o PCP define na esteira,
    // espelhada aqui pro operador.
    // Busca a fila SEMPRE agora -- não só quando a máquina está parada --
    // porque o painel de "próximas na fila" passou a aparecer também
    // durante a produção (pedido do operador pra ver o que vem a seguir
    // sem precisar finalizar o turno primeiro).
    $stmt_ops = $pdo->prepare("
        SELECT id, op_sistema, data_planejada, status, ordem_fila 
        FROM ordens_producao 
        WHERE linha_id = ? AND status IN ('PROGRAMADO', 'AGUARDANDO FORMULACAO', 'AGUARDANDO ALMOXARIFADO', 'AGUARDANDO INICIO') 
        ORDER BY ordem_fila ASC, data_planejada ASC, id ASC
    ");
    $stmt_ops->execute([$linha_logada_id]);
    $ops_disponiveis = $stmt_ops->fetchAll(PDO::FETCH_ASSOC);

    // Produtos de cada OP da fila -- pra mostrar o que vai ser
    // produzido ao selecionar uma delas, sem precisar de outra tela.
    $stmt_prods_fila = $pdo->prepare("
        SELECT p.codigo, p.descricao, op_p.quantidade_planejada, op_p.quantidade_apontada
        FROM op_produtos op_p
        JOIN produtos p ON op_p.produto_id = p.id
        WHERE op_p.op_id = ?
        ORDER BY p.codigo ASC
    ");
    // Motivo da interrupção mais recente dessa OP (se ela já foi trocada
    // antes) -- usado só pra mostrar o * com o motivo na fila.
    $stmt_motivo_interrupcao = $pdo->prepare("
        SELECT motivo_interrupcao
        FROM apontamentos
        WHERE ordem_producao = ? AND situacao = 'INTERROMPIDO' AND motivo_interrupcao IS NOT NULL
        ORDER BY id DESC LIMIT 1
    ");
    foreach ($ops_disponiveis as &$op_fila) {
        $stmt_prods_fila->execute([$op_fila['id']]);
        $op_fila['produtos'] = $stmt_prods_fila->fetchAll(PDO::FETCH_ASSOC);

        // "Já em andamento" = pelo menos 1 produto dessa OP já tem
        // alguma quantidade apontada (de um turno anterior, hoje ou
        // dias atrás) -- é o que diferencia "Retomar" de "Iniciar".
        $op_fila['ja_iniciada'] = false;
        $qtd_ja_produzida = 0;
        foreach ($op_fila['produtos'] as $prod_fila) {
            if ((int)$prod_fila['quantidade_apontada'] > 0) {
                $op_fila['ja_iniciada'] = true;
            }
            $qtd_ja_produzida += (int)$prod_fila['quantidade_apontada'];
        }
        $op_fila['qtd_ja_produzida'] = $qtd_ja_produzida;

        $stmt_motivo_interrupcao->execute([$op_fila['op_sistema']]);
        $op_fila['motivo_interrupcao_recente'] = $stmt_motivo_interrupcao->fetchColumn();
    }
    unset($op_fila);

    // Quantidade total já LIBERADA pra essa linha (as 2 verificações
    // -- Almoxarifado e Formulação -- já concluídas, só falta apertar
    // "Iniciar"). Mostrado num quadrinho separado do "Produzido Hoje",
    // pra dar uma ideia do volume que já está pronto esperando.
    $stmt_liberado = $pdo->prepare("
        SELECT IFNULL(SUM(op_p.quantidade_planejada), 0)
        FROM ordens_producao op
        JOIN op_produtos op_p ON op_p.op_id = op.id
        WHERE op.linha_id = ? AND op.status = 'AGUARDANDO INICIO'
    ");
    $stmt_liberado->execute([$linha_logada_id]);
    $total_liberado = $stmt_liberado->fetchColumn();

    if ($apontamento_ativo) {
        // Produtos da OP que está rodando agora -- mostrado junto do
        // painel "MÁQUINA RODANDO", pra deixar claro o que está sendo
        // produzido sem precisar abrir a modal de finalizar.
        $stmt_prods_ativa = $pdo->prepare("
            SELECT p.codigo, p.descricao, op_p.quantidade_planejada
            FROM op_produtos op_p
            JOIN produtos p ON op_p.produto_id = p.id
            WHERE op_p.op_id = ?
            ORDER BY p.codigo ASC
        ");
        $stmt_prods_ativa->execute([$apontamento_ativo['op_id']]);
        $produtos_op_ativa = $stmt_prods_ativa->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    die("Erro ao carregar dados: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Painel de Máquina - IHM</title>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;700;900&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['Montserrat', 'sans-serif'],
                    }
                }
            }
        }
    </script>
    <style>
        dialog[open] {
            display: flex;
            flex-direction: column;
        }
    </style>
</head>

<body class="bg-slate-100 min-h-screen font-sans pb-12">

    <?php include __DIR__ . '/../shared/header.php'; ?>
    <div id="faixa_atualizacoes" class="hidden bg-blue-600 text-white rounded-xl px-4 py-3 shadow-lg flex items-center justify-between gap-3 mb-4">
        <span class="text-sm font-bold flex items-center gap-2">
            <svg class="w-4 h-4 animate-spin" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path>
            </svg>
            Há atualizações mais recentes de outros usuários nessa tela.
        </span>
        <button type="button" onclick="window.location.reload()" class="bg-white text-blue-700 font-black text-xs px-3 py-1.5 rounded-lg hover:bg-blue-50 transition-colors shrink-0">Atualizar agora</button>
    </div>
    <div class="max-w-5xl mx-auto px-4 mt-8">

        <?php if (isset($_GET['sucesso'])): ?>
            <div class="bg-emerald-50 border border-emerald-200 text-emerald-700 px-4 py-3 mb-6 rounded-lg font-bold flex gap-2"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                </svg> <?= htmlspecialchars($_GET['sucesso']) ?></div>
        <?php endif; ?>
        <?php if (isset($_GET['erro'])): ?>
            <div class="bg-rose-50 border border-rose-200 text-rose-700 px-4 py-3 mb-6 rounded-lg font-bold flex gap-2"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                </svg> Erro: <?= htmlspecialchars($_GET['erro']) ?></div>
        <?php endif; ?>

        <?php if (!$apontamento_ativo): ?>

            <div class="bg-white p-8 rounded-2xl shadow border border-slate-200 text-center max-w-2xl mx-auto relative overflow-hidden">
                <div class="absolute top-0 right-0 flex flex-col items-end gap-1.5">
                    <div class="bg-emerald-500 text-white px-5 py-3 rounded-bl-2xl shadow-sm border-b border-l border-emerald-600">
                        <span class="block text-[9px] font-bold uppercase tracking-widest opacity-90">Produzido Hoje</span>
                        <span class="text-2xl font-black leading-none"><?= number_format($total_hoje, 0, ',', '.') ?> <span class="text-xs font-semibold opacity-80">un</span></span>
                    </div>
                    <div class="bg-blue-500 text-white px-5 py-3 rounded-bl-2xl shadow-sm border-b border-l border-blue-600">
                        <span class="block text-[9px] font-bold uppercase tracking-widest opacity-90">Liberado p/ Produção</span>
                        <span class="text-2xl font-black leading-none"><?= number_format($total_liberado ?? 0, 0, ',', '.') ?> <span class="text-xs font-semibold opacity-80">un</span></span>
                    </div>
                </div>

                <div class="w-20 h-20 bg-slate-100 rounded-full flex items-center justify-center mx-auto mb-4 mt-4">
                    <svg class="w-10 h-10 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 12h14M5 12a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v4a2 2 0 01-2 2M5 12a2 2 0 00-2 2v4a2 2 0 002 2h14a2 2 0 002-2v-4a2 2 0 00-2-2m-2-4h.01M17 16h.01"></path>
                    </svg>
                </div>
                <h2 class="text-2xl font-black text-slate-800 mb-2">Máquina Parada</h2>
                <p class="text-slate-500 font-medium mb-8">Verifique a fila de produção abaixo</p>

                <form action="acao_apontamento.php" method="POST" class="space-y-5 text-left">
                    <input type="hidden" name="acao" value="iniciar">

                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-2 uppercase tracking-wide">1. Fila de Produção da Linha (ordem definida pelo PCP)</label>
                        <div class="space-y-2 max-h-80 overflow-y-auto pr-1">
                            <?php if (empty($ops_disponiveis)): ?>
                                <div class="text-center p-6 border-2 border-dashed border-slate-200 rounded-xl text-slate-400 font-semibold text-sm">Nenhuma OP na fila desta linha.</div>
                            <?php endif; ?>
                            <?php
                            $hoje = date('Y-m-d');
                            foreach ($ops_disponiveis as $idx => $op):
                                $is_liberada = ($op['status'] === 'AGUARDANDO INICIO');

                                $data_plan = $op['data_planejada'];
                                if ($data_plan < $hoje) {
                                    $tag_data = 'ATRASADA';
                                    $cor_data = 'text-rose-600';
                                } elseif ($data_plan == $hoje) {
                                    $tag_data = 'HOJE';
                                    $cor_data = 'text-blue-600';
                                } else {
                                    $tag_data = 'FUTURA (' . date('d/m', strtotime($data_plan)) . ')';
                                    $cor_data = 'text-slate-400';
                                }

                                // Reflete qual das 2 verificações (Separação/Formulação) ainda
                                // falta, em vez de assumir que é sempre só o Almoxarifado.
                                switch ($op['status']) {
                                    case 'PROGRAMADO':
                                        $tag_status = 'Pendente Separação e Formulação';
                                        $cor_status = 'bg-slate-100 text-slate-600 border-slate-200';
                                        break;
                                    case 'AGUARDANDO FORMULACAO':
                                        $tag_status = 'Pendente Formulação';
                                        $cor_status = 'bg-purple-100 text-purple-700 border-purple-200';
                                        break;
                                    case 'AGUARDANDO ALMOXARIFADO':
                                        $tag_status = 'Pendente Separação';
                                        $cor_status = 'bg-cyan-100 text-cyan-700 border-cyan-200';
                                        break;
                                    default:
                                        $tag_status = 'Liberada para Início';
                                        $cor_status = 'bg-emerald-100 text-emerald-700 border-emerald-200';
                                }
                            ?>
                                <div class="block p-3 rounded-xl border-2 transition-colors <?= $is_liberada ? 'border-slate-200 hover:border-blue-400 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50' : 'border-slate-100 bg-slate-50' ?>">
                                    <div class="flex items-center gap-3">

                                        <!-- ÁREA 1: SELECIONAR A OP (Clique no rádio ou no nome) -->
                                        <label class="flex-1 flex items-center gap-3 cursor-pointer min-w-0">
                                            <input type="radio" name="op_id" value="<?= $op['id'] ?>" <?= $is_liberada ? 'required' : 'disabled' ?> class="w-5 h-5 text-blue-600 shrink-0 cursor-pointer">
                                            <div class="w-7 h-7 flex items-center justify-center rounded-full bg-slate-200 text-slate-600 font-black text-xs shrink-0"><?= $idx + 1 ?></div>
                                            <div class="flex-1 min-w-0">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="font-black text-slate-800 text-sm <?= $is_liberada ? '' : 'opacity-70' ?>">OP <?= htmlspecialchars($op['op_sistema']) ?></span>
                                                    <?php if ($op['ja_iniciada']): ?>
                                                        <span class="text-[10px] font-bold uppercase text-amber-600 bg-amber-50 border border-amber-200 px-1.5 py-0.5 rounded" title="Já produziu <?= number_format($op['qtd_ja_produzida'], 0, ',', '.') ?> un em turno(s) anterior(es)">↻ Retomar</span>
                                                    <?php endif; ?>
                                                    <?php if (!empty($op['motivo_interrupcao_recente'])): ?>
                                                        <span class="text-amber-500 font-black cursor-help" title="Interrompida antes: <?= htmlspecialchars($op['motivo_interrupcao_recente']) ?>">*</span>
                                                    <?php endif; ?>
                                                    <span class="text-[10px] font-bold uppercase <?= $cor_data ?>"><?= $tag_data ?></span>
                                                </div>
                                            </div>
                                        </label>

                                        <!-- STATUS -->
                                        <span class="px-2 py-1 rounded text-[9px] font-bold uppercase border shrink-0 <?= $cor_status ?>"><?= $tag_status ?></span>

                                        <!-- ÁREA 2: BOTÃO DEDICADO PARA VER PRODUTOS -->
                                        <?php if (!empty($op['produtos'])): ?>
                                            <button type="button" onclick="toggleProdutosOP(<?= $op['id'] ?>)" class="w-8 h-8 flex items-center justify-center bg-white text-slate-400 hover:text-blue-600 hover:bg-blue-50 rounded-lg transition-colors shrink-0 border border-slate-200 shadow-sm" title="Ver Produtos da OP">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="3" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path>
                                                </svg>
                                            </button>
                                        <?php endif; ?>
                                    </div>

                                    <!-- LISTA DE PRODUTOS OCULTA -->
                                    <?php if (!empty($op['produtos'])): ?>
                                        <div id="produtos_op_<?= $op['id'] ?>" class="hidden mt-3 pt-3 border-t border-slate-200 space-y-1.5">
                                            <?php foreach ($op['produtos'] as $prod): ?>
                                                <div class="flex items-center justify-between gap-3 text-xs bg-white rounded-lg px-3 py-2 border border-slate-100">
                                                    <span class="font-semibold text-slate-600 min-w-0 truncate"><span class="font-black text-slate-500">[<?= htmlspecialchars($prod['codigo']) ?>]</span> <?= htmlspecialchars($prod['descricao']) ?></span>
                                                    <span class="font-black text-slate-800 shrink-0">
                                                        <?php if ((int)$prod['quantidade_apontada'] > 0): ?>
                                                            <span class="text-amber-600"><?= number_format($prod['quantidade_apontada'], 0, ',', '.') ?></span>/<?= number_format($prod['quantidade_planejada'], 0, ',', '.') ?> un
                                                        <?php else: ?>
                                                            <?= number_format($prod['quantidade_planejada'], 0, ',', '.') ?> un
                                                        <?php endif; ?>
                                                    </span>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <div>
                            <label class="block text-xs font-bold text-slate-600 mb-2 uppercase tracking-wide">2. Operador Principal</label>
                            <input type="text" name="nome_operador" required placeholder="Seu nome" class="w-full px-4 py-3 border border-slate-300 rounded-xl font-bold text-slate-800 bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-400">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-600 mb-2 uppercase tracking-wide">3. Auxiliares</label>
                            <input type="text" name="equipe_auxiliares" placeholder="Ex: João, Maria" class="w-full px-4 py-3 border border-slate-300 rounded-xl font-bold text-slate-800 bg-slate-50 focus:bg-white focus:ring-2 focus:ring-blue-400">
                        </div>
                    </div>

                    <button type="submit" class="w-full bg-blue-600 hover:bg-blue-700 text-white font-black text-lg py-4 rounded-xl shadow-lg hover:shadow-blue-500/30 transition-all flex items-center justify-center gap-3 mt-4">
                        <svg class="w-6 h-6" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M4 4l12 6-12 6z"></path>
                        </svg>
                        INICIAR PRODUÇÃO
                    </button>
                </form>
            </div>

            <script>
                function toggleProdutosOP(opId) {
                    const el = document.getElementById('produtos_op_' + opId);
                    if (el) el.classList.toggle('hidden');
                }
            </script>

        <?php else: ?>
            <?php
            $is_paused = !empty($apontamento_ativo['parada_inicio']);
            $cor_bg = $is_paused ? 'bg-rose-50 border-rose-200' : 'bg-white border-blue-200 shadow-blue-900/5';
            $cor_texto = $is_paused ? 'text-rose-900' : 'text-slate-800';
            $cor_badge = $is_paused ? 'bg-rose-500' : 'bg-emerald-500';
            $status_texto = $is_paused ? 'MÁQUINA PAUSADA' : 'MÁQUINA RODANDO';

            $hora_inicio = new DateTime($apontamento_ativo['hora_inicio']);
            $agora = new DateTime();
            $diff_minutos = $hora_inicio->diff($agora)->i + ($hora_inicio->diff($agora)->h * 60) + ($hora_inicio->diff($agora)->days * 24 * 60);
            ?>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">

                <div class="<?= $cor_bg ?> p-6 md:p-10 rounded-3xl shadow-xl border-2 transition-colors relative overflow-hidden lg:col-span-2">

                    <div class="absolute top-0 right-0 bg-emerald-500 text-white px-5 py-3 rounded-bl-3xl shadow-sm border-b border-l border-emerald-600 z-10">
                        <span class="block text-[9px] font-bold uppercase tracking-widest opacity-90">Produzido Hoje (Linha)</span>
                        <span class="text-2xl font-black leading-none"><?= number_format($total_hoje, 0, ',', '.') ?> <span class="text-xs font-semibold opacity-80">un</span></span>
                    </div>

                    <div class="flex justify-between items-start mb-8 mt-2">
                        <div>
                            <div class="flex items-center gap-3 mb-2">
                                <span class="relative flex h-4 w-4">
                                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full <?= $cor_badge ?> opacity-75"></span>
                                    <span class="relative inline-flex rounded-full h-4 w-4 <?= $cor_badge ?>"></span>
                                </span>
                                <h2 class="text-xl font-black <?= $cor_texto ?> tracking-widest"><?= $status_texto ?></h2>
                            </div>
                            <h1 class="text-4xl md:text-5xl font-black text-slate-900 uppercase">OP: <?= htmlspecialchars($apontamento_ativo['ordem_producao']) ?></h1>
                            <p class="text-sm font-bold text-slate-500 mt-2">Operador: <?= htmlspecialchars($apontamento_ativo['nome_operador']) ?></p>
                        </div>

                        <div class="text-right">
                            <span class="text-xs font-bold text-slate-400 uppercase tracking-widest block mb-1">Tempo Total</span>
                            <div id="relogio_turno" data-hora-inicio="<?= htmlspecialchars($apontamento_ativo['hora_inicio']) ?>" class="text-3xl md:text-4xl font-mono font-black <?= $cor_texto ?>"><?= str_pad(floor($diff_minutos / 60), 2, '0', STR_PAD_LEFT) ?>:<?= str_pad($diff_minutos % 60, 2, '0', STR_PAD_LEFT) ?></div>
                        </div>
                    </div>

                    <?php if (!empty($produtos_op_ativa)): ?>
                        <div class="bg-white/70 rounded-2xl p-4 md:p-5 border border-slate-200/70 mb-6">
                            <span class="block text-[10px] font-bold text-slate-500 uppercase tracking-widest mb-3">Produtos desta OP</span>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                                <?php foreach ($produtos_op_ativa as $prod): ?>
                                    <div class="flex items-center justify-between gap-3 bg-slate-50 rounded-xl px-4 py-2.5 border border-slate-100">
                                        <span class="text-sm font-semibold text-slate-700 min-w-0 truncate"><span class="font-black text-slate-500">[<?= htmlspecialchars($prod['codigo']) ?>]</span> <?= htmlspecialchars($prod['descricao']) ?></span>
                                        <span class="text-base font-black text-slate-900 shrink-0"><?= number_format($prod['quantidade_planejada'], 0, ',', '.') ?> <span class="text-xs font-bold text-slate-400">un</span></span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mt-8">

                        <?php if (!$is_paused): ?>
                            <button onclick="document.getElementById('modal_pausar').showModal()" class="w-full bg-amber-400 hover:bg-amber-500 text-amber-950 font-black text-xl py-5 rounded-2xl shadow-lg transition-all flex items-center justify-center gap-3">
                                <svg class="w-8 h-8" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zM7 8a1 1 0 012 0v4a1 1 0 11-2 0V8zm5-1a1 1 0 00-1 1v4a1 1 0 102 0V8a1 1 0 00-1-1z" clip-rule="evenodd"></path>
                                </svg>
                                PAUSAR MÁQUINA
                            </button>
                        <?php else: ?>
                            <form action="acao_apontamento.php" method="POST">
                                <input type="hidden" name="acao" value="retomar">
                                <input type="hidden" name="apontamento_id" value="<?= $apontamento_ativo['id'] ?>">
                                <input type="hidden" name="op_id" value="<?= $apontamento_ativo['op_id'] ?>">
                                <button type="submit" class="w-full bg-emerald-500 hover:bg-emerald-600 text-white font-black text-xl py-5 rounded-2xl shadow-lg hover:shadow-emerald-500/40 transition-all flex items-center justify-center gap-3">
                                    <svg class="w-8 h-8" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM9.555 7.168A1 1 0 008 8v4a1 1 0 001.555.832l3-2a1 1 0 000-1.664l-3-2z" clip-rule="evenodd"></path>
                                    </svg>
                                    RETOMAR PRODUÇÃO
                                </button>
                            </form>
                        <?php endif; ?>

                        <?php if ($is_paused): ?>
                            <button disabled class="w-full bg-slate-300 text-slate-500 font-black text-xl py-5 rounded-2xl cursor-not-allowed flex items-center justify-center gap-3 opacity-60">
                                Retome a produção para finalizar
                            </button>
                        <?php else: ?>
                            <button onclick="abrirModalFinalizar('finalizar')" class="w-full bg-slate-900 hover:bg-black text-white font-black text-xl py-5 rounded-2xl shadow-lg transition-all flex items-center justify-center gap-3">
                                <svg class="w-8 h-8 text-rose-500" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8 7a1 1 0 00-1 1v4a1 1 0 001 1h4a1 1 0 001-1V8a1 1 0 00-1-1H8z" clip-rule="evenodd"></path>
                                </svg>
                                FINALIZAR TURNO
                            </button>
                        <?php endif; ?>
                    </div>

                    <?php if (!$is_paused): ?>
                        <div class="text-center mt-3">
                            <button type="button" onclick="abrirModalFinalizar('encerrar_dia')" class="text-xs font-bold text-slate-400 hover:text-blue-600 transition-colors inline-flex items-center gap-1.5">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                                Não vai terminar essa OP hoje? Declare parcialmente a produção
                            </button>
                        </div>
                        <div class="text-center mt-2">
                            <button type="button" onclick="document.getElementById('modal_trocar_op').showModal()" class="text-xs font-bold text-slate-400 hover:text-amber-600 transition-colors inline-flex items-center gap-1.5">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8 7h12m0 0l-4-4m4 4l-4 4M16 17H4m0 0l4 4m-4-4l4-4"></path>
                                </svg>
                                OP reprovada ou com problema? Trocar de OP
                            </button>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- FILA DE PRIORIDADES -- só informativa aqui (a máquina já
                 está rodando, não dá pra selecionar outra OP agora), pra
                 o operador ver o que vem a seguir sem ter que finalizar
                 o turno atual primeiro pra checar. -->
                <div class="bg-white rounded-3xl shadow-xl border-2 border-slate-100 p-5 lg:col-span-1 flex flex-col max-h-[600px]">
                    <div class="flex items-center justify-between mb-4 shrink-0">
                        <h3 class="text-sm font-black text-slate-700 uppercase tracking-wide">Próximas na Fila</h3>
                        <span class="text-[10px] font-bold text-slate-400 bg-slate-100 px-2 py-1 rounded-full"><?= count($ops_disponiveis) ?></span>
                    </div>
                    <div class="space-y-2 overflow-y-auto pr-1 grow">
                        <?php if (empty($ops_disponiveis)): ?>
                            <div class="text-center p-6 border-2 border-dashed border-slate-200 rounded-xl text-slate-400 font-semibold text-xs">Fila vazia no momento.</div>
                        <?php endif; ?>
                        <?php
                        $hoje_fila = date('Y-m-d');
                        foreach ($ops_disponiveis as $idx_fila => $op_f):
                            $is_lib_f = ($op_f['status'] === 'AGUARDANDO INICIO');
                            switch ($op_f['status']) {
                                case 'PROGRAMADO':
                                    $tag_f = 'Sep. + Form.';
                                    $cor_f = 'bg-slate-100 text-slate-600';
                                    break;
                                case 'AGUARDANDO FORMULACAO':
                                    $tag_f = 'Aguard. Form.';
                                    $cor_f = 'bg-purple-100 text-purple-700';
                                    break;
                                case 'AGUARDANDO ALMOXARIFADO':
                                    $tag_f = 'Aguard. Sep.';
                                    $cor_f = 'bg-cyan-100 text-cyan-700';
                                    break;
                                default:
                                    $tag_f = 'Liberada';
                                    $cor_f = 'bg-emerald-100 text-emerald-700';
                            }
                        ?>
                            <div class="p-2.5 rounded-lg border <?= $is_lib_f ? 'border-emerald-200 bg-emerald-50/50' : 'border-slate-100 bg-slate-50' ?>">
                                <div class="flex items-center gap-2">
                                    <div class="w-5 h-5 flex items-center justify-center rounded-full bg-slate-200 text-slate-600 font-black text-[10px] shrink-0"><?= $idx_fila + 1 ?></div>
                                    <span class="font-black text-slate-800 text-xs truncate flex-1">OP <?= htmlspecialchars($op_f['op_sistema']) ?></span>
                                    <span class="px-1.5 py-0.5 rounded text-[8px] font-bold uppercase shrink-0 <?= $cor_f ?>"><?= $tag_f ?></span>
                                </div>
                                <?php if (!empty($op_f['produtos'])): ?>
                                    <p class="text-[10px] text-slate-400 font-semibold mt-1 truncate pl-7"><?= htmlspecialchars($op_f['produtos'][0]['codigo']) ?> · <?= htmlspecialchars($op_f['produtos'][0]['descricao']) ?><?= count($op_f['produtos']) > 1 ? ' +' . (count($op_f['produtos']) - 1) : '' ?></p>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

            </div>

            <!-- MODAL DE PAUSA -->
            <dialog id="modal_pausar" class="p-0 rounded-3xl shadow-2xl border-0 w-[95%] max-w-lg bg-white m-auto backdrop:bg-slate-900/80 backdrop:backdrop-blur-sm">
                <form action="acao_apontamento.php" method="POST" class="flex flex-col">
                    <div class="bg-amber-400 p-6 flex justify-between items-center rounded-t-3xl">
                        <h3 class="text-xl font-black text-amber-950">Por que a máquina parou?</h3>
                        <button type="button" onclick="this.closest('dialog').close()" class="text-amber-900 hover:bg-amber-300 rounded-full p-2"><svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"></path>
                            </svg></button>
                    </div>
                    <div class="p-8">
                        <input type="hidden" name="acao" value="pausar">
                        <input type="hidden" name="apontamento_id" value="<?= $apontamento_ativo['id'] ?>">
                        <input type="hidden" name="op_id" value="<?= $apontamento_ativo['op_id'] ?>">

                        <label class="block text-sm font-bold text-slate-600 mb-3 uppercase tracking-wide">Selecione o Motivo da Parada:</label>
                        <select name="motivo_id" required class="w-full px-4 py-4 border-2 border-slate-200 rounded-xl font-bold text-slate-800 focus:border-amber-400 focus:ring-0 appearance-none text-lg">
                            <option value="">-- Escolha --</option>
                            <?php foreach ($motivos as $m): ?>
                                <option value="<?= $m['id'] ?>"><?= $m['codigo'] ?> - <?= htmlspecialchars($m['descricao']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="p-6 border-t border-slate-100 bg-slate-50 rounded-b-3xl">
                        <button type="submit" class="w-full bg-slate-900 text-white font-black py-4 rounded-xl text-lg hover:bg-black transition-colors">CONFIRMAR E PARAR MÁQUINA</button>
                    </div>
                </form>
            </dialog>

            <!-- MODAL DE TROCAR DE OP (Caso 1: OP reprovada em produção) -->
            <dialog id="modal_trocar_op" class="p-0 rounded-3xl shadow-2xl border-0 w-[95%] max-w-lg bg-white m-auto backdrop:bg-slate-900/80 backdrop:backdrop-blur-sm">
                <form action="acao_apontamento.php" method="POST" onsubmit="return validarTrocaOP(event)">
                    <input type="hidden" name="acao" value="trocar_op">
                    <input type="hidden" name="apontamento_id" value="<?= $apontamento_ativo['id'] ?? '' ?>">
                    <input type="hidden" name="op_id" value="<?= $apontamento_ativo['op_id'] ?? '' ?>">

                    <div class="bg-amber-400 p-6 flex justify-between items-center rounded-t-3xl">
                        <h3 class="text-xl font-black text-amber-950">Trocar de OP</h3>
                        <button type="button" onclick="this.closest('dialog').close()" class="text-amber-900 hover:bg-amber-300 rounded-full p-2 transition-colors"><svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"></path>
                            </svg></button>
                    </div>

                    <div class="p-6 space-y-4">
                        <div class="bg-amber-50 border border-amber-200 rounded-xl p-3 text-xs text-amber-800 font-medium flex items-start gap-2">
                            <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path>
                            </svg>
                            <span>Isso encerra a OP atual <strong>sem contar pro OEE</strong> e ela volta pra fila pra ser retomada depois. Use só quando a OP não puder continuar (reprovada, problema externo, etc).</span>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-600 mb-1.5">Por que está trocando de OP? <span class="text-rose-500">*</span></label>
                            <textarea name="motivo_troca" id="motivo_troca_textarea" required minlength="10" rows="4" placeholder="Ex: OP reprovada pela qualidade, produto fora do padrão de cor..." class="w-full px-4 py-2.5 border border-slate-300 rounded-lg text-sm font-medium focus:ring-2 focus:ring-amber-100 focus:border-amber-400 focus:outline-none transition-colors resize-none" oninput="atualizarContadorTrocaOP()"></textarea>
                            <p id="contador_troca_op" class="text-[10px] text-slate-400 mt-1">Mínimo 10 caracteres.</p>
                        </div>
                    </div>

                    <div class="p-6 border-t border-slate-100 bg-slate-50 rounded-b-3xl flex gap-3">
                        <button type="button" onclick="this.closest('dialog').close()" class="flex-1 border border-slate-300 text-slate-600 hover:bg-slate-100 font-bold py-3 rounded-xl text-sm transition-colors">Voltar</button>
                        <button type="submit" class="flex-1 bg-amber-500 hover:bg-amber-600 text-white font-black py-3 rounded-xl text-sm shadow-sm transition-colors">Confirmar Troca</button>
                    </div>
                </form>
            </dialog>

            <!-- MODAL DE FINALIZAÇÃO PRINCIPAL -->
            <dialog id="modal_finalizar" class="p-0 rounded-3xl shadow-2xl border-0 w-[95%] max-w-4xl bg-white m-auto backdrop:bg-slate-900/80 backdrop:backdrop-blur-sm max-h-[90vh]">
                <form id="form_finalizar" action="acao_apontamento.php" method="POST" class="flex flex-col h-full w-full" onsubmit="return validarFinalizacao(event)">

                    <div class="bg-slate-50 border-b border-slate-100 p-5 flex justify-between items-center shrink-0 rounded-t-3xl">
                        <div class="flex items-center gap-3">
                            <div id="modal_finalizar_icone_wrap" class="w-9 h-9 rounded-full bg-emerald-100 text-emerald-600 flex items-center justify-center shrink-0">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path>
                                </svg>
                            </div>
                            <div>
                                <h3 id="modal_finalizar_titulo" class="text-sm font-bold text-slate-800 uppercase tracking-wide">Declarar Produção e Encerrar</h3>
                                <p id="modal_finalizar_subtitulo" class="text-xs font-medium text-slate-400">Passo final -- calcula o OEE do turno</p>
                            </div>
                        </div>
                        <button type="button" onclick="this.closest('dialog').close()" class="text-slate-400 hover:text-rose-500 hover:bg-rose-50 rounded-lg p-1.5 transition-colors">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                            </svg>
                        </button>
                    </div>

                    <div class="p-6 md:p-8 overflow-y-auto grow bg-slate-50 space-y-8">
                        <input type="hidden" name="acao" id="modal_finalizar_acao_input" value="finalizar">
                        <input type="hidden" name="apontamento_id" value="<?= $apontamento_ativo['id'] ?>">
                        <input type="hidden" name="op_id" value="<?= $apontamento_ativo['op_id'] ?>">

                        <!-- SEÇÃO 1: PRODUÇÃO (Sem limite máximo) -->
                        <div>
                            <h4 class="font-bold text-slate-800 mb-3 border-b border-slate-200 pb-2">1. Produção Entregue</h4>
                            <p id="modal_finalizar_nota_parcial" class="hidden text-xs text-slate-500 font-medium mb-3 -mt-1">Não precisa bater 100% da meta. O que faltar continua registrado na OP e ela volta pra fila automaticamente pra ser retomada depois.</p>
                            <div id="container_produtos_dinamicos" class="space-y-3">Carregando...</div>
                        </div>

                        <!-- SEÇÃO 2: PERDAS OBRIGATÓRIAS -->
                        <div>
                            <h4 class="font-bold text-slate-800 mb-3 border-b border-slate-200 pb-2">2. Controle de Perdas (Obrigatório)</h4>

                            <div class="bg-white p-5 rounded-xl border border-slate-200 shadow-sm mb-4">
                                <p class="text-xs font-bold text-slate-500 uppercase tracking-widest mb-4">Houve perda ou destruição de materiais neste turno?</p>
                                <div class="flex flex-col md:flex-row gap-6">
                                    <label class="flex items-center gap-3 cursor-pointer group">
                                        <input type="radio" name="confirma_perda" value="nao" required onclick="esconderBlocoPerdas()" class="w-5 h-5 text-emerald-500 border-slate-300 focus:ring-emerald-500">
                                        <span class="font-bold text-slate-700 group-hover:text-emerald-600 transition-colors">Não, zero perdas</span>
                                    </label>
                                    <label class="flex items-center gap-3 cursor-pointer group">
                                        <input type="radio" name="confirma_perda" value="sim" required checked onclick="abrirBlocoPerdas()" class="w-5 h-5 text-rose-500 border-slate-300 focus:ring-rose-500">
                                        <span class="font-bold text-slate-700 group-hover:text-rose-600 transition-colors">Sim, registrar perdas</span>
                                    </label>
                                </div>
                            </div>

                            <div id="bloco_perdas" class="bg-rose-50/50 p-4 rounded-xl border border-rose-100">
                                <div class="flex justify-between items-center mb-4">
                                    <p class="text-xs font-bold text-rose-800 uppercase tracking-widest">Lista de Materiais Perdidos</p>
                                    <button type="button" onclick="adicionarInsumoAvulso()" class="text-xs bg-white border border-rose-300 text-rose-600 hover:bg-rose-50 font-bold px-3 py-1.5 rounded transition-colors shadow-sm">+ Adicionar Insumo</button>
                                </div>
                                <div id="container_perdas_dinamicas" class="space-y-3">
                                    <!-- Campos de perda caem aqui via JS -->
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="p-6 border-t border-slate-200 bg-white rounded-b-3xl shrink-0">
                        <button type="submit" class="w-full bg-emerald-500 text-white font-black py-4 rounded-xl text-lg hover:bg-emerald-600 shadow-lg transition-all flex items-center justify-center gap-2">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <span id="modal_finalizar_botao_texto">SALVAR DADOS E CALCULAR OEE</span>
                        </button>
                    </div>
                </form>
            </dialog>

            <!-- MODAL DE ALERTA DE EXCEDENTE (Bonita, substitui o "confirm" do navegador) -->
            <dialog id="modal_alerta_excedente" class="p-0 rounded-3xl shadow-2xl border-0 w-[95%] max-w-md bg-white m-auto backdrop:bg-slate-900/80 backdrop:backdrop-blur-sm">
                <div class="p-8 text-center">
                    <div class="w-16 h-16 bg-amber-100 text-amber-500 rounded-full flex items-center justify-center mx-auto mb-4">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path>
                        </svg>
                    </div>
                    <h3 class="text-2xl font-black text-slate-800 mb-2">Produção Excedente!</h3>
                    <p class="text-sm font-semibold text-slate-600 mb-8 leading-relaxed">Você está a lançar <span id="qtd_excedente_texto" class="text-amber-600 font-black text-lg mx-1"></span> unidade(s) a mais que a meta estipulada para esta OP.<br>Deseja realmente confirmar este excedente?</p>

                    <div class="flex gap-3">
                        <button type="button" onclick="document.getElementById('modal_alerta_excedente').close()" class="flex-1 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold py-3.5 rounded-xl transition-colors">Voltar e Revisar</button>
                        <button type="button" onclick="confirmarExcedenteForcado()" class="flex-1 bg-amber-500 hover:bg-amber-600 text-white font-black py-3.5 rounded-xl shadow-lg hover:shadow-amber-500/30 transition-all">Sim, Confirmar</button>
                    </div>
                </div>
            </dialog>

            <!-- MODAL DE ALERTA DE DÉFICIT (finalizar sem bater a meta) -->
            <dialog id="modal_alerta_deficit" class="p-0 rounded-3xl shadow-2xl border-0 w-[95%] max-w-md bg-white m-auto backdrop:bg-slate-900/80 backdrop:backdrop-blur-sm">
                <div class="p-8 text-center">
                    <div class="w-16 h-16 bg-blue-100 text-blue-500 rounded-full flex items-center justify-center mx-auto mb-4">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                    <h3 class="text-2xl font-black text-slate-800 mb-2">Meta Não Atingida</h3>
                    <p class="text-sm font-semibold text-slate-600 mb-8 leading-relaxed">Ainda faltam <span id="qtd_deficit_texto" class="text-blue-600 font-black text-lg mx-1"></span> unidade(s) pra bater a meta desta OP.<br>Se não vai continuar produzindo, use "Encerrar o Dia" em vez de Finalizar. Confirma finalizar mesmo assim?</p>

                    <div class="flex gap-3">
                        <button type="button" onclick="document.getElementById('modal_alerta_deficit').close()" class="flex-1 bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold py-3.5 rounded-xl transition-colors">Voltar e Revisar</button>
                        <button type="button" onclick="confirmarDeficitForcado()" class="flex-1 bg-blue-600 hover:bg-blue-700 text-white font-black py-3.5 rounded-xl shadow-lg hover:shadow-blue-500/30 transition-all">Sim, Finalizar</button>
                    </div>
                </div>
            </dialog>

            <!-- TEMPLATE DO INSUMO COM BUSCA DINÂMICA -->
            <template id="tpl_insumo_avulso">
                <div class="perda-item bg-white p-3 rounded-lg border border-rose-200 shadow-sm space-y-2">
                    <div class="flex flex-col md:flex-row gap-3 items-start md:items-center">
                        <div class="w-full md:flex-1 relative">
                            <!-- Campo de busca por código ou descrição, igual o buscador do PCP -->
                            <input type="text" placeholder="Buscar insumo por código ou descrição..." required class="input-busca-insumo w-full px-3 py-2 text-sm font-bold border border-slate-300 rounded-md focus:border-rose-400 focus:outline-none focus:ring-1 focus:ring-rose-400 transition-colors" oninput="buscarInsumo(this)">
                            <!-- Input oculto onde gravamos o ID real do componente no banco -->
                            <input type="hidden" name="item_id[]" class="hidden-item-id" required>
                            <div class="resultados-busca-insumo hidden absolute z-20 left-0 right-0 mt-1 bg-white border border-slate-200 rounded-lg shadow-lg max-h-48 overflow-y-auto"></div>
                        </div>
                        <div class="w-full md:w-32 relative shrink-0">
                            <input type="number" name="item_qtd[]" placeholder="Qtd" required min="1" class="w-full px-3 py-2 text-sm font-bold text-rose-600 border border-slate-300 rounded-md focus:border-rose-400 focus:outline-none focus:ring-1 focus:ring-rose-400 pr-8">
                            <span class="absolute right-3 top-2 text-xs font-bold text-slate-400">un</span>
                        </div>
                        <button type="button" onclick="this.closest('.perda-item').remove()" class="text-slate-400 hover:text-rose-600 bg-slate-50 hover:bg-rose-50 p-2 rounded-md transition-colors shrink-0"><svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"></path>
                            </svg></button>
                    </div>
                    <!-- Área onde o insumo escolhido aparece depois de selecionado na busca -->
                    <div class="display-desc-insumo text-xs font-bold text-slate-400 px-1">Nenhum insumo selecionado ainda.</div>
                </div>
            </template>

            <script>
                // Controle da modal de finalização
                let forcarEnvioModal = false;
                let modoModalFinalizar = 'finalizar'; // 'finalizar' ou 'encerrar_dia' -- controla a validação no submit

                async function abrirModalFinalizar(modo) {
                    modoModalFinalizar = modo;
                    const opId = <?= $apontamento_ativo['op_id'] ?? 0 ?>;
                    document.getElementById('modal_finalizar').showModal();

                    // Ajusta título, botão e a nota de "não precisa 100%"
                    // conforme o modo -- são duas ações com intenções
                    // diferentes, mesmo reaproveitando a mesma modal.
                    const notaParcial = document.getElementById('modal_finalizar_nota_parcial');
                    if (modo === 'encerrar_dia') {
                        document.getElementById('modal_finalizar_titulo').textContent = 'Encerrar o Dia';
                        document.getElementById('modal_finalizar_subtitulo').textContent = 'A OP continua amanhã -- registra só o que já foi produzido';
                        document.getElementById('modal_finalizar_botao_texto').textContent = 'ENCERRAR O DIA';
                        document.getElementById('modal_finalizar_acao_input').value = 'encerrar_dia';
                        notaParcial.classList.remove('hidden');
                    } else {
                        document.getElementById('modal_finalizar_titulo').textContent = 'Declarar Produção e Encerrar';
                        document.getElementById('modal_finalizar_subtitulo').textContent = 'Passo final -- calcula o OEE do turno';
                        document.getElementById('modal_finalizar_botao_texto').textContent = 'SALVAR DADOS E CALCULAR OEE';
                        document.getElementById('modal_finalizar_acao_input').value = 'finalizar';
                        notaParcial.classList.add('hidden');
                    }

                    // "Sim, registrar perdas" já vem marcado por padrão --
                    // garante que o bloco já apareça com 1 linha pronta pra
                    // preencher, sem o operador precisar clicar em nada.
                    if (document.getElementById('container_perdas_dinamicas').children.length === 0) {
                        adicionarInsumoAvulso();
                    }

                    const containerProds = document.getElementById('container_produtos_dinamicos');
                    containerProds.innerHTML = '<div class="text-sm font-medium text-blue-500 py-4">Carregando estrutura...</div>';

                    try {
                        const resposta = await fetch(`get_detalhes_op.php?op_id=${opId}`);
                        const dados = await resposta.json();

                        containerProds.innerHTML = '';
                        dados.produtos.forEach(p => {
                            // A meta usada pro aviso de excedente precisa ser o que
                            // AINDA FALTA, não a meta original inteira -- senão, num
                            // dia 2 de uma OP retomada, o sistema compara a produção
                            // de hoje contra a meta cheia de novo e nunca avisa que
                            // estourou (mesmo já tendo passado do total em dias
                            // anteriores + hoje somados).
                            const jaApontado = parseInt(p.quantidade_apontada) || 0;
                            const restante = Math.max(0, p.quantidade_planejada - jaApontado);
                            const infoMeta = jaApontado > 0 ?
                                `<span class="ml-2 text-amber-600">Já produzido em turno(s) anterior(es): ${jaApontado.toLocaleString('pt-BR')} un</span> <span class="ml-2 text-blue-500">Restam: ${restante.toLocaleString('pt-BR')} un</span>` :
                                `<span class="ml-2 text-blue-500">Meta/Programado: ${p.quantidade_planejada.toLocaleString('pt-BR')}</span>`;
                            const htmlProd = `
                                <div class="flex flex-col md:flex-row gap-3 bg-white p-4 rounded-lg border border-slate-200 shadow-sm items-center">
                                    <input type="hidden" name="produto_id[]" value="${p.produto_id}">
                                    <input type="hidden" class="meta-produto" value="${restante}">
                                    <div class="w-full md:flex-1">
                                        <div class="text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1">CÓD: ${escaparHtml(p.codigo)} ${infoMeta}</div>
                                        <div class="text-sm font-bold text-slate-700">${escaparHtml(p.descricao)}</div>
                                    </div>
                                    <div class="w-full md:w-32">
                                        <label class="block text-[10px] font-bold text-emerald-600 uppercase mb-1">Aprovadas</label>
                                        <input type="number" name="producao_boas[]" required min="0" placeholder="0" class="input-boas w-full px-3 py-2 border border-slate-300 rounded-md text-emerald-700 font-bold focus:border-emerald-400 focus:outline-none bg-emerald-50/30">
                                    </div>
                                    <div class="w-full md:w-32">
                                        <label class="block text-[10px] font-bold text-rose-600 uppercase mb-1">Refugo</label>
                                        <input type="number" name="producao_refugo[]" required min="0" value="0" class="w-full px-3 py-2 border border-slate-300 rounded-md text-rose-700 font-bold focus:border-rose-400 focus:outline-none bg-rose-50/30">
                                    </div>
                                </div>
                            `;
                            containerProds.insertAdjacentHTML('beforeend', htmlProd);
                        });
                    } catch (e) {
                        containerProds.innerHTML = '<div class="text-red-500 font-bold py-4">Erro ao carregar os produtos.</div>';
                    }
                }

                function atualizarContadorTrocaOP() {
                    const texto = document.getElementById('motivo_troca_textarea').value;
                    const contador = document.getElementById('contador_troca_op');
                    const restante = 10 - texto.trim().length;
                    if (restante > 0) {
                        contador.textContent = `Faltam ${restante} caractere(s) (mínimo 10).`;
                        contador.className = 'text-[10px] text-rose-500 font-bold mt-1';
                    } else {
                        contador.textContent = `${texto.trim().length} caracteres.`;
                        contador.className = 'text-[10px] text-emerald-600 font-bold mt-1';
                    }
                }

                function validarTrocaOP(event) {
                    const texto = document.getElementById('motivo_troca_textarea').value.trim();
                    if (texto.length < 10) {
                        event.preventDefault();
                        atualizarContadorTrocaOP();
                        return false;
                    }
                    return confirm('Confirma a troca de OP? Ela volta pra fila e esse turno não conta pro OEE.');
                }

                function validarFinalizacao(event) {
                    if (forcarEnvioModal) return true; // Se a pessoa já confirmou numa das 2 modais, deixa passar

                    const inputsBoas = document.querySelectorAll('.input-boas');
                    const inputsMeta = document.querySelectorAll('.meta-produto');
                    let totalAMais = 0;
                    let totalFaltando = 0;

                    for (let i = 0; i < inputsBoas.length; i++) {
                        let boas = parseInt(inputsBoas[i].value) || 0;
                        let meta = parseInt(inputsMeta[i].value) || 0;

                        if (boas > meta) {
                            totalAMais += (boas - meta);
                        } else if (boas < meta) {
                            totalFaltando += (meta - boas);
                        }
                    }

                    if (totalAMais > 0) {
                        event.preventDefault();
                        document.getElementById('qtd_excedente_texto').innerText = totalAMais;
                        document.getElementById('modal_alerta_excedente').showModal();
                        return false;
                    }

                    // Déficit só é um alerta no modo "finalizar" -- no
                    // "encerrar_dia" produzir menos que a meta é o
                    // esperado, não faz sentido avisar nada.
                    if (modoModalFinalizar === 'finalizar' && totalFaltando > 0) {
                        event.preventDefault();
                        document.getElementById('qtd_deficit_texto').innerText = totalFaltando;
                        document.getElementById('modal_alerta_deficit').showModal();
                        return false;
                    }

                    return true;
                }

                function confirmarExcedenteForcado() {
                    document.getElementById('modal_alerta_excedente').close();
                    forcarEnvioModal = true;
                    document.getElementById('form_finalizar').submit();
                }

                function confirmarDeficitForcado() {
                    document.getElementById('modal_alerta_deficit').close();
                    forcarEnvioModal = true;
                    document.getElementById('form_finalizar').submit();
                }

                // Controle das Perdas Dinâmicas
                function abrirBlocoPerdas() {
                    document.getElementById('bloco_perdas').classList.remove('hidden');
                    if (document.getElementById('container_perdas_dinamicas').children.length === 0) {
                        adicionarInsumoAvulso();
                    }
                }

                function esconderBlocoPerdas() {
                    document.getElementById('bloco_perdas').classList.add('hidden');
                    // Limpa os campos se o usuário desistir de lançar perda
                    document.getElementById('container_perdas_dinamicas').innerHTML = '';
                }

                function adicionarInsumoAvulso() {
                    const template = document.getElementById('tpl_insumo_avulso').content.cloneNode(true);
                    document.getElementById('container_perdas_dinamicas').appendChild(template);
                }

                // Busca de insumo por digitação (código ou descrição) -- mesmo
                // padrão usado no cadastro do PCP: digita, espera um pouco
                // (debounce) e mostra os resultados num dropdown pra escolher.
                let timeoutBuscaInsumo = null;

                function escaparHtml(valor) {
                    return String(valor ?? '')
                        .replace(/&/g, '&amp;')
                        .replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;')
                        .replace(/"/g, '&quot;')
                        .replace(/'/g, '&#39;');
                }

                function buscarInsumo(inputElement) {
                    clearTimeout(timeoutBuscaInsumo);
                    timeoutBuscaInsumo = setTimeout(() => executarBuscaInsumo(inputElement), 300);
                }

                async function executarBuscaInsumo(inputElement) {
                    const termo = inputElement.value.trim();
                    const container = inputElement.closest('.perda-item');
                    const resultados = container.querySelector('.resultados-busca-insumo');
                    const hiddenInput = container.querySelector('.hidden-item-id');
                    const descDiv = container.querySelector('.display-desc-insumo');

                    // Digitou de novo depois de já ter escolhido um -- invalida
                    // a seleção anterior até escolher de novo na lista.
                    hiddenInput.value = '';
                    descDiv.textContent = 'Nenhum insumo selecionado ainda.';
                    descDiv.className = 'display-desc-insumo text-xs font-bold text-slate-400 px-1';

                    if (termo.length < 2) {
                        resultados.classList.add('hidden');
                        resultados.innerHTML = '';
                        return;
                    }

                    try {
                        const resp = await fetch(`../cadastros/busca_cadastro.php?tipo=componente&termo=${encodeURIComponent(termo)}`);
                        const dados = await resp.json();

                        if (!dados.ok || dados.itens.length === 0) {
                            resultados.innerHTML = '<div class="p-3 text-xs text-rose-500 font-bold">Nenhum insumo encontrado.</div>';
                            resultados.classList.remove('hidden');
                            return;
                        }

                        // Tudo que vem do cadastro passa por escaparHtml() --
                        // inclusive os argumentos do onclick (um apóstrofo na
                        // descrição, ex: "D'AGUA", quebrava o clique antes).
                        resultados.innerHTML = dados.itens.map(item => `
                            <div onclick="selecionarInsumo(this, ${Number(item.id)}, ${escaparHtml(JSON.stringify(item.codigo))}, ${escaparHtml(JSON.stringify(item.descricao))}, ${escaparHtml(JSON.stringify(item.tipo))})" class="p-2.5 hover:bg-rose-50 cursor-pointer text-xs border-b border-slate-100 last:border-0">
                                <span class="font-black text-slate-500">[${escaparHtml(item.codigo)}]</span> <span class="font-semibold text-slate-700">${escaparHtml(item.descricao)}</span>
                                <span class="ml-1 px-1.5 py-0.5 rounded bg-orange-100 text-orange-700 text-[9px] font-bold uppercase">${escaparHtml(item.tipo)}</span>
                            </div>
                        `).join('');
                        resultados.classList.remove('hidden');
                    } catch (e) {
                        resultados.innerHTML = '<div class="p-3 text-xs text-rose-500 font-bold">Erro na busca.</div>';
                        resultados.classList.remove('hidden');
                    }
                }

                function selecionarInsumo(elemento, id, codigo, descricao, tipo) {
                    const container = elemento.closest('.perda-item');
                    const inputBusca = container.querySelector('.input-busca-insumo');
                    const hiddenInput = container.querySelector('.hidden-item-id');
                    const descDiv = container.querySelector('.display-desc-insumo');
                    const resultados = container.querySelector('.resultados-busca-insumo');

                    inputBusca.value = `[${codigo}] ${descricao}`;
                    hiddenInput.value = id;
                    descDiv.innerHTML = `<span class="text-emerald-700 font-black">[${escaparHtml(tipo)}]</span> <span class="text-slate-700 ml-1">${escaparHtml(descricao)} selecionado</span>`;
                    descDiv.className = 'display-desc-insumo text-xs font-bold px-1';
                    resultados.classList.add('hidden');
                    resultados.innerHTML = '';
                }

                // Fecha qualquer dropdown de busca de insumo aberto se clicar fora dele
                document.addEventListener('click', function(e) {
                    if (!e.target.closest('.perda-item')) {
                        document.querySelectorAll('.resultados-busca-insumo').forEach(el => el.classList.add('hidden'));
                    }
                });
            </script>

        <?php endif; ?>
    </div>

    <script>
        // ==========================================
        // RELÓGIO AO VIVO (só existe na tela "Máquina Rodando" --
        // o elemento não existe na tela "Máquina Parada", por isso o
        // if guarda contra erro nula ali).
        // ==========================================
        let assinaturaConhecida = <?= json_encode($assinatura_inicial) ?>;
        const INTERVALO_POLLING_MS = 25000;

        function usuarioEstaOcupado() {
            if (document.querySelector('dialog[open]')) return true;
            const ae = document.activeElement;
            if (ae && ['INPUT', 'TEXTAREA', 'SELECT'].includes(ae.tagName)) return true;
            return false;
        }

        async function verificarAtualizacoes() {
            if (!document.getElementById('faixa_atualizacoes').classList.contains('hidden')) return;
            try {
                const resp = await fetch('../formulacao/formulacao_checar_atualizacoes.php');
                const dados = await resp.json();
                if (!dados.ok) return;
                if (dados.assinatura && dados.assinatura !== assinaturaConhecida) {
                    if (usuarioEstaOcupado()) {
                        document.getElementById('faixa_atualizacoes').classList.remove('hidden');
                    } else {
                        window.location.reload();
                    }
                }
            } catch (e) {}
        }

        setInterval(verificarAtualizacoes, INTERVALO_POLLING_MS);

        function atualizarRelogioTurno() {
            const el = document.getElementById('relogio_turno');
            if (!el) return;
            const inicio = new Date(el.dataset.horaInicio.replace(' ', 'T'));
            const agora = new Date();
            const diffMin = Math.max(0, Math.floor((agora - inicio) / 60000));
            const horas = String(Math.floor(diffMin / 60)).padStart(2, '0');
            const minutos = String(diffMin % 60).padStart(2, '0');
            el.textContent = `${horas}:${minutos}`;
        }
        atualizarRelogioTurno();
        setInterval(atualizarRelogioTurno, 15000); // atualiza a cada 15s -- suave, sem sobrecarregar

        // ==========================================
        // AUTO-ATUALIZAÇÃO DA TELA A CADA 5 MINUTOS -- o tempo do turno
        // (acima) já se corrige sozinho sem reload, mas a fila de
        // prioridades, o "Produzido Hoje" e o "Liberado p/ Produção"
        // só vêm do servidor, então a página precisa recarregar de
        // tempos em tempos pra não ficar com esses dados desatualizados
        // se o operador não der F5 manualmente.
        //
        // Nunca recarrega com uma modal aberta (perderia o que o
        // operador já tinha preenchido) -- só verifica de novo em 30s.
        // ==========================================
        function tentarRecarregarTela() {
            const modalAberta = document.querySelector('dialog[open]');
            if (modalAberta) {
                setTimeout(tentarRecarregarTela, 30000); // reverifica em 30s, sem reiniciar os 5min
            } else {
                window.location.reload();
            }
        }
        setTimeout(tentarRecarregarTela, 5 * 60 * 1000);
    </script>
</body>

</html>