<?php
session_start();
require __DIR__ . '/../shared/conexao.php';
require_once __DIR__ . '/../shared/notificacoes.php';

if (!isset($_SESSION['tipo_acesso']) || $_SESSION['tipo_acesso'] !== 'usuario' || !in_array($_SESSION['setor'], ['ADMIN', 'PCP'], true)) {
    header("Location: ../index.php");
    exit;
}

$mensagem = '';
$tipo_msg = '';
if (isset($_SESSION['flash_mensagem'])) {
    $mensagem = $_SESSION['flash_mensagem'];
    $tipo_msg = $_SESSION['flash_tipo'] ?? '';
    unset($_SESSION['flash_mensagem'], $_SESSION['flash_tipo']);
}

// Link direto pro log da importação que acabou de rodar (importa_cadastros.php)
// -- setado na sessão por ele, consumido só aqui. O histórico completo de
// todas as importações fica em logs_importacao.php.
$log_importacao_recente_id = null;
if (isset($_SESSION['flash_log_importacao_id'])) {
    $log_importacao_recente_id = (int)$_SESSION['flash_log_importacao_id'];
    unset($_SESSION['flash_log_importacao_id']);
}

// ========================================================================
// MOTOR DE CRUD -- Produtos e Insumos/Componentes
// ========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tipo_cadastro'])) {
    $tipo = $_POST['tipo_cadastro'];
    try {
        if ($tipo === 'produto') {
            $stmt = $pdo->prepare("INSERT INTO produtos (codigo, descricao) VALUES (?, ?)");
            $stmt->execute([trim($_POST['codigo']), trim($_POST['descricao'])]);
            $mensagem = "Produto cadastrado com sucesso!";
            $tipo_msg = 'sucesso';
        } elseif ($tipo === 'componente') {
            $stmt = $pdo->prepare("INSERT INTO itens_componentes (codigo, descricao, tipo) VALUES (?, ?, ?)");
            $stmt->execute([trim($_POST['codigo']), trim($_POST['descricao']), $_POST['tipo_item']]);
            $mensagem = "Componente cadastrado com sucesso!";
            $tipo_msg = 'sucesso';
        }
    } catch (PDOException $e) {
        $tipo_msg = 'erro';
        $mensagem = $e->getCode() == 23000
            ? "Erro: Já existe um registo com este código ou login no sistema."
            : "Erro no servidor: " . $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['acao'])) {
    $acao = $_POST['acao'];
    $id = (int)($_POST['id'] ?? 0);

    try {
        if ($acao === 'editar_produto') {
            $stmt = $pdo->prepare("UPDATE produtos SET codigo = ?, descricao = ? WHERE id = ?");
            $stmt->execute([trim($_POST['codigo']), trim($_POST['descricao']), $id]);
            $mensagem = "Produto atualizado com sucesso!";
            $tipo_msg = 'sucesso';
        } elseif ($acao === 'excluir_produto') {
            $pdo->prepare("DELETE FROM produtos WHERE id = ?")->execute([$id]);
            $mensagem = "Produto excluído com sucesso!";
            $tipo_msg = 'sucesso';
        } elseif ($acao === 'editar_componente') {
            $stmt = $pdo->prepare("UPDATE itens_componentes SET codigo = ?, descricao = ?, tipo = ? WHERE id = ?");
            $stmt->execute([trim($_POST['codigo']), trim($_POST['descricao']), $_POST['tipo_item'], $id]);
            $mensagem = "Componente atualizado com sucesso!";
            $tipo_msg = 'sucesso';
        } elseif ($acao === 'excluir_componente') {
            $pdo->prepare("DELETE FROM itens_componentes WHERE id = ?")->execute([$id]);
            $mensagem = "Componente excluído com sucesso!";
            $tipo_msg = 'sucesso';
        }
    } catch (PDOException $e) {
        $tipo_msg = 'erro';
        $codigo_erro = $e->errorInfo[1] ?? null;
        if ($codigo_erro == 1451) {
            $mensagem = "Erro: este registro já está em uso em outra parte do sistema (OPs, apontamentos, etc.) e não pode ser excluído.";
        } elseif ($codigo_erro == 1062 || $e->getCode() == 23000) {
            $mensagem = "Erro: já existe um registro com este código ou login no sistema.";
        } else {
            $mensagem = "Erro no servidor: " . $e->getMessage();
        }
    }
}

try {
    $total_produtos = (int)$pdo->query("SELECT COUNT(*) FROM produtos")->fetchColumn();
    $total_componentes = (int)$pdo->query("SELECT COUNT(*) FROM itens_componentes")->fetchColumn();
} catch (PDOException $e) {
    die("Erro ao carregar listagens: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Produtos & Insumos - Master Data - MES/OEE</title>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;900&display=swap" rel="stylesheet">
    <link rel="icon" type="image/png" href="../logo.png">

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
</head>

<body class="bg-slate-50 min-h-screen font-sans pb-12 text-slate-800">

    <?php include __DIR__ . '/../shared/header.php'; ?>

    <div class="max-w-6xl mx-auto px-4 space-y-6 mt-8">

        <div class="flex flex-col md:flex-row justify-between items-start md:items-center gap-4 mb-4">
            <div>
                <h2 class="text-2xl font-bold text-slate-800 mt-2 tracking-tight">Master Data (Cadastros)</h2>
                <p class="text-sm text-slate-500 font-medium">Faça a gestão dos catálogos de fábrica, produtos e paradas do sistema OEE.</p>
            </div>
            <a href="<?= ($_SESSION['setor'] ?? '') === 'PCP' ? '../pcp/programacao_pcp.php' : '../dashboard/dashboard_admin.php' ?>" class="bg-slate-800 hover:bg-black text-white font-bold py-2.5 px-5 rounded-lg text-sm transition-all shadow-sm flex items-center gap-2">
                <svg class="w-4 h-4 text-slate-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path>
                </svg>
                Voltar ao Painel
            </a>
        </div>

        <?php if ($mensagem): ?>
            <div class="px-4 py-3 rounded-xl shadow-sm text-sm font-semibold flex items-center gap-2 border <?= $tipo_msg == 'sucesso' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-rose-50 text-rose-700 border-rose-200' ?>">
                <?php if ($tipo_msg == 'sucesso'): ?>
                    <svg class="w-5 h-5 text-emerald-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                    </svg>
                <?php else: ?>
                    <svg class="w-5 h-5 text-rose-500 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                    </svg>
                <?php endif; ?>
                <span class="flex-1"><?= htmlspecialchars($mensagem) ?></span>
                <?php if ($log_importacao_recente_id): ?>
                    <a href="baixar_log_importacao.php?id=<?= $log_importacao_recente_id ?>" class="shrink-0 underline font-bold whitespace-nowrap">Baixar log desta importação</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php include __DIR__ . '/../shared/nav_cadastros.php'; ?>

        <!-- IMPORTAÇÃO INTELIGENTE POR PLANILHA -->
        <div class="bg-white p-5 rounded-2xl shadow-sm border border-slate-200/60">
            <div class="flex items-center gap-3 mb-1">
                <div class="bg-emerald-100 p-2 rounded-lg text-emerald-600">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path>
                    </svg>
                </div>
                <h2 class="text-lg font-black text-slate-800">Importar Planilha Geral</h2>
            </div>
            <p class="text-xs text-slate-500 font-medium mb-4 ml-11">
                Aceita a planilha completa da empresa (com todos os tipos de item misturados). O sistema lê a coluna <strong>Tipo</strong>: linhas <strong>PA</strong> viram Produtos Acabados, linhas <strong>EM</strong> viram Insumos/Componentes (o subtipo -- Lata, Tampa, Válvula etc -- é identificado pela descrição). Qualquer outro Tipo é ignorado. Códigos que já existem no sistema têm a descrição (e o subtipo) atualizados automaticamente se vierem diferentes na planilha -- pode reimportar todo mês sem medo de duplicar.
            </p>
            <div class="ml-11 mb-3 flex items-center gap-4">
                <a href="baixar_modelo_planilha.php?tipo=geral" class="inline-flex items-center gap-1.5 text-xs font-bold text-emerald-700 hover:text-emerald-800 hover:underline">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v12m0 0l-4-4m4 4l4-4M4 20h16"></path>
                    </svg>
                    Baixar planilha modelo
                </a>
                <a href="logs_importacao.php" class="inline-flex items-center gap-1.5 text-xs font-bold text-slate-500 hover:text-slate-700 hover:underline">
                    Ver histórico de importações &rarr;
                </a>
            </div>
            <form action="importa_cadastros.php" method="POST" enctype="multipart/form-data" class="flex flex-col sm:flex-row gap-3 ml-11">
                <input type="file" name="arquivo_excel" id="input_excel_cadastros" accept=".xlsx" required class="hidden">
                <label for="input_excel_cadastros" id="label_excel_cadastros" class="flex-1 border-2 border-dashed border-slate-300 hover:border-emerald-400 bg-slate-50 rounded-xl cursor-pointer flex items-center justify-center gap-2 p-4 transition-colors min-h-[52px]">
                    <svg class="w-5 h-5 text-slate-400" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                    </svg>
                    <span id="nome_excel_cadastros" class="text-sm font-bold text-slate-600">Clique para selecionar a planilha (.XLSX)</span>
                </label>
                <button type="submit" class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold py-3 px-6 rounded-xl shadow-sm transition-colors shrink-0">Importar</button>
            </form>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
            <!-- ============================ -->
            <!-- PRODUTO ACABADO              -->
            <!-- ============================ -->
            <div class="space-y-6">
                <form method="POST" class="bg-white p-6 md:p-8 rounded-2xl shadow-sm border border-slate-200/60 relative overflow-hidden">
                    <div class="absolute top-0 left-0 w-full h-1 bg-blue-500"></div>
                    <input type="hidden" name="tipo_cadastro" value="produto">

                    <div class="flex items-center gap-3 mb-6 border-b border-slate-100 pb-3">
                        <div class="bg-blue-100 p-2 rounded-lg text-blue-600">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
                            </svg>
                        </div>
                        <h2 class="text-lg font-black text-slate-800">Produto Acabado (PA)</h2>
                    </div>

                    <div class="space-y-4">
                        <div>
                            <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Código </label>
                            <input type="text" name="codigo" required placeholder="Ex: 5860" class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-blue-100 focus:border-blue-400 bg-slate-50 focus:bg-white transition-colors">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Descrição Completa</label>
                            <input type="text" name="descricao" required placeholder="Ex: TINTA UG BEIGE 210G" class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-blue-100 focus:border-blue-400 bg-slate-50 focus:bg-white transition-colors uppercase">
                        </div>
                        <button type="submit" class="w-full bg-blue-600 hover:bg-blue-700 text-white font-bold py-3 rounded-xl transition-all shadow-sm mt-2">Salvar Produto</button>
                    </div>
                </form>

                <div class="bg-white rounded-2xl shadow-sm border border-slate-200/60 overflow-hidden">
                    <div class="p-4 border-b border-slate-100 bg-slate-50/50">
                        <h3 class="text-sm font-bold text-slate-700 mb-3">Buscar Produto (<?= number_format($total_produtos, 0, ',', '.') ?> cadastrados)</h3>
                        <div class="relative">
                            <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                            </svg>
                            <input type="text" id="busca_produto" oninput="buscarCadastro('produto')" placeholder="Digite o código ou a descrição..." class="w-full pl-9 pr-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-blue-100 focus:border-blue-400 bg-white transition-colors">
                        </div>
                    </div>
                    <div id="resultados_produto" class="divide-y divide-slate-100 max-h-[420px] overflow-y-auto">
                        <div class="p-6 text-center text-xs text-slate-400 font-medium">Digite pelo menos 2 caracteres pra buscar.</div>
                    </div>
                </div>
            </div>

            <!-- MODAL ÚNICA DE EDITAR PRODUTO -->
            <dialog id="modal_editar_produto" class="p-0 rounded-2xl shadow-2xl border border-slate-200 w-[95%] max-w-md bg-white backdrop:bg-slate-900/60 m-auto overflow-hidden">
                <div class="bg-slate-50 border-b border-slate-100 p-5 flex justify-between items-center">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-full bg-blue-100 text-blue-600 flex items-center justify-center shrink-0">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"></path>
                            </svg>
                        </div>
                        <div>
                            <h3 class="text-sm font-bold text-slate-800 uppercase tracking-wide">Editar Produto</h3>
                            <p class="text-xs font-medium text-slate-400" id="editar_produto_subtitulo">&nbsp;</p>
                        </div>
                    </div>
                    <button type="button" onclick="this.closest('dialog').close()" class="text-slate-400 hover:text-rose-500 hover:bg-rose-50 rounded-lg p-1.5 transition-colors">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                        </svg>
                    </button>
                </div>
                <form method="POST" class="p-6 space-y-4">
                    <input type="hidden" name="acao" value="editar_produto">
                    <input type="hidden" name="id" id="editar_produto_id">
                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase">Código</label>
                        <input type="text" name="codigo" id="editar_produto_codigo" required class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold bg-slate-50 focus:bg-white">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase">Descrição</label>
                        <input type="text" name="descricao" id="editar_produto_descricao" required class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold bg-slate-50 focus:bg-white uppercase">
                    </div>
                    <div class="flex gap-3 pt-2">
                        <button type="button" onclick="this.closest('dialog').close()" class="flex-1 border border-slate-300 text-slate-600 font-bold py-2.5 rounded-lg text-sm">Voltar</button>
                        <button type="submit" class="flex-1 bg-slate-800 hover:bg-black text-white font-bold py-2.5 rounded-lg text-sm">Salvar</button>
                    </div>
                </form>
            </dialog>

            <!-- MODAL ÚNICA DE EXCLUIR PRODUTO -->
            <dialog id="modal_excluir_produto" class="p-0 rounded-2xl shadow-2xl border border-slate-200 w-[95%] max-w-sm bg-white backdrop:bg-slate-900/60 m-auto overflow-hidden">
                <div class="p-6 text-center">
                    <h3 class="text-base font-bold text-slate-800 mb-1.5">Excluir este produto?</h3>
                    <p class="text-xs font-medium text-slate-500 mb-6"><strong id="excluir_produto_nome"></strong> será removido. Se ele já tiver sido usado em alguma OP, a exclusão será bloqueada.</p>
                    <form method="POST" class="flex gap-3">
                        <input type="hidden" name="acao" value="excluir_produto">
                        <input type="hidden" name="id" id="excluir_produto_id">
                        <button type="button" onclick="this.closest('dialog').close()" class="flex-1 border border-slate-300 text-slate-600 font-bold py-2.5 rounded-lg text-sm">Voltar</button>
                        <button type="submit" class="flex-1 bg-rose-600 hover:bg-rose-700 text-white font-bold py-2.5 rounded-lg text-sm">Sim, Excluir</button>
                    </form>
                </div>
            </dialog>

            <!-- ============================ -->
            <!-- INSUMO / COMPONENTE          -->
            <!-- ============================ -->
            <div class="space-y-6">
                <form method="POST" class="bg-white p-6 md:p-8 rounded-2xl shadow-sm border border-slate-200/60 relative overflow-hidden">
                    <div class="absolute top-0 left-0 w-full h-1 bg-orange-500"></div>
                    <input type="hidden" name="tipo_cadastro" value="componente">

                    <div class="flex items-center gap-3 mb-6 border-b border-slate-100 pb-3">
                        <div class="bg-orange-100 p-2 rounded-lg text-orange-600">
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"></path>
                            </svg>
                        </div>
                        <h2 class="text-lg font-black text-slate-800">Insumo / Componente</h2>
                    </div>

                    <div class="space-y-4">
                        <div class="grid grid-cols-2 gap-4">
                            <div>
                                <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Código</label>
                                <input type="text" name="codigo" required placeholder="Ex: 746" class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-orange-100 focus:border-orange-400 bg-slate-50 focus:bg-white transition-colors">
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Classificação</label>
                                <div class="relative">
                                    <select name="tipo_item" required class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-orange-100 focus:border-orange-400 bg-slate-50 focus:bg-white transition-colors appearance-none">
                                        <option value="Lata">Lata</option>
                                        <option value="Tampa">Tampa</option>
                                        <option value="Valvula">Válvula</option>
                                        <option value="Atuador">Atuador</option>
                                        <option value="Bolinha">Bolinha</option>
                                        <option value="Caixa">Caixa</option>
                                        <option value="Granel">Granel</option>
                                        <option value="Outros">Outros</option>
                                    </select>
                                    <svg class="w-4 h-4 text-slate-400 absolute right-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path>
                                    </svg>
                                </div>
                            </div>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Descrição do Material</label>
                            <input type="text" name="descricao" required placeholder="Ex: LATA AE 57X166" class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-orange-100 focus:border-orange-400 bg-slate-50 focus:bg-white transition-colors uppercase">
                        </div>
                        <button type="submit" class="w-full bg-orange-500 hover:bg-orange-600 text-white font-bold py-3 rounded-xl transition-all shadow-sm mt-2">Salvar Insumo</button>
                    </div>
                </form>

                <div class="bg-white rounded-2xl shadow-sm border border-slate-200/60 overflow-hidden">
                    <div class="p-4 border-b border-slate-100 bg-slate-50/50">
                        <h3 class="text-sm font-bold text-slate-700 mb-3">Buscar Insumo (<?= number_format($total_componentes, 0, ',', '.') ?> cadastrados)</h3>
                        <div class="relative">
                            <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                            </svg>
                            <input type="text" id="busca_componente" oninput="buscarCadastro('componente')" placeholder="Digite o código ou a descrição..." class="w-full pl-9 pr-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-orange-100 focus:border-orange-400 bg-white transition-colors">
                        </div>
                    </div>
                    <div id="resultados_componente" class="divide-y divide-slate-100 max-h-[420px] overflow-y-auto">
                        <div class="p-6 text-center text-xs text-slate-400 font-medium">Digite pelo menos 2 caracteres pra buscar.</div>
                    </div>
                </div>
            </div>

            <!-- MODAL ÚNICA DE EDITAR INSUMO -->
            <dialog id="modal_editar_componente" class="p-0 rounded-2xl shadow-2xl border border-slate-200 w-[95%] max-w-md bg-white backdrop:bg-slate-900/60 m-auto overflow-hidden">
                <div class="bg-slate-50 border-b border-slate-100 p-5 flex justify-between items-center">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 rounded-full bg-orange-100 text-orange-600 flex items-center justify-center shrink-0">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"></path>
                            </svg>
                        </div>
                        <div>
                            <h3 class="text-sm font-bold text-slate-800 uppercase tracking-wide">Editar Insumo</h3>
                            <p class="text-xs font-medium text-slate-400" id="editar_componente_subtitulo">&nbsp;</p>
                        </div>
                    </div>
                    <button type="button" onclick="this.closest('dialog').close()" class="text-slate-400 hover:text-rose-500 hover:bg-rose-50 rounded-lg p-1.5 transition-colors">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                        </svg>
                    </button>
                </div>
                <form method="POST" class="p-6 space-y-4">
                    <input type="hidden" name="acao" value="editar_componente">
                    <input type="hidden" name="id" id="editar_componente_id">
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase">Código</label>
                            <input type="text" name="codigo" id="editar_componente_codigo" required class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold bg-slate-50 focus:bg-white">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase">Tipo</label>
                            <div class="relative">
                                <select name="tipo_item" id="editar_componente_tipo" required class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold bg-slate-50 focus:bg-white appearance-none">
                                    <?php foreach (['Lata', 'Tampa', 'Valvula', 'Atuador', 'Bolinha', 'Caixa', 'Granel', 'Outros'] as $t): ?>
                                        <option value="<?= $t ?>"><?= $t ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <svg class="w-4 h-4 text-slate-400 absolute right-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path>
                                </svg>
                            </div>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase">Descrição</label>
                        <input type="text" name="descricao" id="editar_componente_descricao" required class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold bg-slate-50 focus:bg-white uppercase">
                    </div>
                    <div class="flex gap-3 pt-2">
                        <button type="button" onclick="this.closest('dialog').close()" class="flex-1 border border-slate-300 text-slate-600 font-bold py-2.5 rounded-lg text-sm">Voltar</button>
                        <button type="submit" class="flex-1 bg-slate-800 hover:bg-black text-white font-bold py-2.5 rounded-lg text-sm">Salvar</button>
                    </div>
                </form>
            </dialog>

            <!-- MODAL ÚNICA DE EXCLUIR INSUMO -->
            <dialog id="modal_excluir_componente" class="p-0 rounded-2xl shadow-2xl border border-slate-200 w-[95%] max-w-sm bg-white backdrop:bg-slate-900/60 m-auto overflow-hidden">
                <div class="p-6 text-center">
                    <h3 class="text-base font-bold text-slate-800 mb-1.5">Excluir este insumo?</h3>
                    <p class="text-xs font-medium text-slate-500 mb-6"><strong id="excluir_componente_nome"></strong> será removido. Se ele já tiver sido usado em algum apontamento de perda, a exclusão será bloqueada.</p>
                    <form method="POST" class="flex gap-3">
                        <input type="hidden" name="acao" value="excluir_componente">
                        <input type="hidden" name="id" id="excluir_componente_id">
                        <button type="button" onclick="this.closest('dialog').close()" class="flex-1 border border-slate-300 text-slate-600 font-bold py-2.5 rounded-lg text-sm">Voltar</button>
                        <button type="submit" class="flex-1 bg-rose-600 hover:bg-rose-700 text-white font-bold py-2.5 rounded-lg text-sm">Sim, Excluir</button>
                    </form>
                </div>
            </dialog>
        </div>

    </div>

    <script>
        const inputExcelCadastros = document.getElementById('input_excel_cadastros');
        if (inputExcelCadastros) {
            inputExcelCadastros.addEventListener('change', function() {
                if (this.files && this.files.length > 0) {
                    document.getElementById('nome_excel_cadastros').textContent = this.files[0].name;
                    document.getElementById('label_excel_cadastros').classList.remove('border-dashed', 'border-slate-300');
                    document.getElementById('label_excel_cadastros').classList.add('border-solid', 'border-emerald-400', 'bg-emerald-50');
                }
            });
        }

        // ==========================================
        // BUSCA DE PRODUTOS/INSUMOS (sem carregar lista completa --
        // só mostra o que o usuário efetivamente procurar)
        // ==========================================
        let timeoutBusca = null;

        function escaparHtml(valor) {
            return String(valor ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        function buscarCadastro(tipo) {
            clearTimeout(timeoutBusca);
            timeoutBusca = setTimeout(() => executarBuscaCadastro(tipo), 300); // debounce -- não dispara 1 fetch por tecla
        }

        async function executarBuscaCadastro(tipo) {
            const termo = document.getElementById('busca_' + tipo).value.trim();
            const container = document.getElementById('resultados_' + tipo);

            if (termo.length < 2) {
                container.innerHTML = '<div class="p-6 text-center text-xs text-slate-400 font-medium">Digite pelo menos 2 caracteres pra buscar.</div>';
                return;
            }

            container.innerHTML = '<div class="p-6 text-center text-xs text-blue-500 font-medium">Buscando...</div>';

            try {
                const resp = await fetch(`busca_cadastro.php?tipo=${tipo}&termo=${encodeURIComponent(termo)}`);
                const dados = await resp.json();

                if (!dados.ok) throw new Error(dados.erro || 'Falha na busca');

                if (dados.itens.length === 0) {
                    container.innerHTML = '<div class="p-6 text-center text-xs text-rose-500 font-bold">Nenhum resultado encontrado.</div>';
                    return;
                }

                container.innerHTML = dados.itens.map(item => {
                    // Código/descrição vêm do cadastro (inclusive de planilha
                    // importada) -- sempre escapados antes de virar HTML. Nos
                    // onclick vão como JSON escapado, que o navegador decodifica
                    // de volta pro texto original (apóstrofo/aspas não quebram).
                    const id = Number(item.id);
                    const codigoJs = escaparHtml(JSON.stringify(String(item.codigo ?? '')));
                    const nomeJs = escaparHtml(JSON.stringify(String(item.descricao ?? '')));
                    const tipoJs = escaparHtml(JSON.stringify(String(item.tipo ?? '')));
                    if (tipo === 'produto') {
                        return `
                            <div class="p-3 flex items-center justify-between gap-3 hover:bg-slate-50">
                                <div class="min-w-0">
                                    <span class="text-xs font-black text-slate-500">[${escaparHtml(item.codigo)}]</span>
                                    <span class="text-sm text-slate-700 font-semibold ml-1">${escaparHtml(item.descricao)}</span>
                                </div>
                                <div class="flex items-center gap-1.5 shrink-0">
                                    <button type="button" onclick="abrirEditarProduto(${id}, ${codigoJs}, ${nomeJs})" title="Editar" class="w-7 h-7 rounded-md border border-slate-200 text-slate-400 hover:text-blue-600 hover:border-blue-300 flex items-center justify-center"><svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"></path></svg></button>
                                    <button type="button" onclick="abrirExcluirProduto(${id}, ${nomeJs})" title="Excluir" class="w-7 h-7 rounded-md border border-slate-200 text-slate-400 hover:text-rose-600 hover:border-rose-300 flex items-center justify-center"><svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg></button>
                                </div>
                            </div>`;
                    } else {
                        return `
                            <div class="p-3 flex items-center justify-between gap-3 hover:bg-slate-50">
                                <div class="min-w-0 flex items-center gap-2">
                                    <span class="text-xs font-black text-slate-500">[${escaparHtml(item.codigo)}]</span>
                                    <span class="text-sm text-slate-700 font-semibold">${escaparHtml(item.descricao)}</span>
                                    <span class="px-2 py-0.5 rounded text-[9px] font-bold uppercase bg-orange-100 text-orange-700 shrink-0">${escaparHtml(item.tipo)}</span>
                                </div>
                                <div class="flex items-center gap-1.5 shrink-0">
                                    <button type="button" onclick="abrirEditarComponente(${id}, ${codigoJs}, ${nomeJs}, ${tipoJs})" title="Editar" class="w-7 h-7 rounded-md border border-slate-200 text-slate-400 hover:text-blue-600 hover:border-blue-300 flex items-center justify-center"><svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"></path></svg></button>
                                    <button type="button" onclick="abrirExcluirComponente(${id}, ${nomeJs})" title="Excluir" class="w-7 h-7 rounded-md border border-slate-200 text-slate-400 hover:text-rose-600 hover:border-rose-300 flex items-center justify-center"><svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg></button>
                                </div>
                            </div>`;
                    }
                }).join('');
            } catch (e) {
                container.innerHTML = '<div class="p-6 text-center text-xs text-rose-500 font-bold">Erro ao buscar. Tente de novo.</div>';
            }
        }

        function abrirEditarProduto(id, codigo, descricao) {
            document.getElementById('editar_produto_id').value = id;
            document.getElementById('editar_produto_codigo').value = codigo;
            document.getElementById('editar_produto_descricao').value = descricao;
            document.getElementById('editar_produto_subtitulo').textContent = 'Cód. ' + codigo;
            document.getElementById('modal_editar_produto').showModal();
        }

        function abrirExcluirProduto(id, descricao) {
            document.getElementById('excluir_produto_id').value = id;
            document.getElementById('excluir_produto_nome').textContent = descricao;
            document.getElementById('modal_excluir_produto').showModal();
        }

        function abrirEditarComponente(id, codigo, descricao, tipo) {
            document.getElementById('editar_componente_id').value = id;
            document.getElementById('editar_componente_codigo').value = codigo;
            document.getElementById('editar_componente_descricao').value = descricao;
            document.getElementById('editar_componente_tipo').value = tipo;
            document.getElementById('editar_componente_subtitulo').textContent = 'Cód. ' + codigo;
            document.getElementById('modal_editar_componente').showModal();
        }

        function abrirExcluirComponente(id, descricao) {
            document.getElementById('excluir_componente_id').value = id;
            document.getElementById('excluir_componente_nome').textContent = descricao;
            document.getElementById('modal_excluir_componente').showModal();
        }
    </script>
</body>

</html>
