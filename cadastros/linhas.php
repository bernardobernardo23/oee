<?php
session_start();
require __DIR__ . '/../shared/conexao.php';
require_once __DIR__ . '/../shared/notificacoes.php';

// Segurança: só ADMIN gerencia Linhas (PCP fica só com Produtos)
if (!isset($_SESSION['tipo_acesso']) || $_SESSION['tipo_acesso'] !== 'usuario' || ($_SESSION['setor'] ?? '') !== 'ADMIN') {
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

// ========================================================================
// MOTOR DE CRUD -- Linhas
// ========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tipo_cadastro']) && $_POST['tipo_cadastro'] === 'linha') {
    try {
        // Senha da linha com hash (index.php valida com password_verify,
        // igual aos usuários -- gravar em texto puro deixava a linha nova
        // sem conseguir logar). A tabela `linhas` não tem coluna de nome de
        // exibição -- o sistema inteiro usa strtoupper(login) pra isso.
        $stmt = $pdo->prepare("INSERT INTO linhas (login, senha, fabrica, capacidade_dia) VALUES (?, ?, ?, ?)");
        $stmt->execute([
            strtolower(trim($_POST['login'])),
            password_hash(trim($_POST['senha']), PASSWORD_DEFAULT),
            (int)$_POST['fabrica'],
            (int)$_POST['capacidade_dia']
        ]);
        $mensagem = "Nova linha de produção cadastrada com sucesso!";
        $tipo_msg = 'sucesso';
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
        if ($acao === 'editar_linha') {
            if (!empty($_POST['senha'])) {
                $stmt = $pdo->prepare("UPDATE linhas SET login = ?, senha = ?, fabrica = ?, capacidade_dia = ? WHERE id = ?");
                $stmt->execute([strtolower(trim($_POST['login'])), password_hash(trim($_POST['senha']), PASSWORD_DEFAULT), (int)$_POST['fabrica'], (int)$_POST['capacidade_dia'], $id]);
            } else {
                $stmt = $pdo->prepare("UPDATE linhas SET login = ?, fabrica = ?, capacidade_dia = ? WHERE id = ?");
                $stmt->execute([strtolower(trim($_POST['login'])), (int)$_POST['fabrica'], (int)$_POST['capacidade_dia'], $id]);
            }
            $mensagem = "Linha atualizada com sucesso!";
            $tipo_msg = 'sucesso';
        } elseif ($acao === 'excluir_linha') {
            $pdo->prepare("DELETE FROM linhas WHERE id = ?")->execute([$id]);
            $mensagem = "Linha excluída com sucesso!";
            $tipo_msg = 'sucesso';
        }
    } catch (PDOException $e) {
        $tipo_msg = 'erro';
        // 1451 = violação de FK ao tentar excluir algo que já está em uso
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
    $linhas_lista = $pdo->query("SELECT id, login, fabrica, capacidade_dia, created_at FROM linhas ORDER BY fabrica ASC, login ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die("Erro ao carregar listagens: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Linhas - Master Data - MES/OEE</title>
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
            <a href="../dashboard/dashboard_admin.php" class="bg-slate-800 hover:bg-black text-white font-bold py-2.5 px-5 rounded-lg text-sm transition-all shadow-sm flex items-center gap-2">
                <svg class="w-4 h-4 text-slate-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path>
                </svg>
                Voltar ao Painel
            </a>
        </div>

        <?php if ($mensagem): ?>
            <div class="px-4 py-3 rounded-xl shadow-sm text-sm font-semibold flex items-center gap-2 border <?= $tipo_msg == 'sucesso' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-rose-50 text-rose-700 border-rose-200' ?>">
                <?php if ($tipo_msg == 'sucesso'): ?>
                    <svg class="w-5 h-5 text-emerald-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                    </svg>
                <?php else: ?>
                    <svg class="w-5 h-5 text-rose-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                    </svg>
                <?php endif; ?>
                <?= htmlspecialchars($mensagem) ?>
            </div>
        <?php endif; ?>

        <?php include __DIR__ . '/../shared/nav_cadastros.php'; ?>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <!-- FORMULÁRIO DE NOVA LINHA -->
            <form method="POST" class="bg-white p-6 rounded-2xl shadow-sm border border-slate-200/60 relative overflow-hidden lg:col-span-1">
                <div class="absolute top-0 left-0 w-full h-1 bg-purple-500"></div>
                <input type="hidden" name="tipo_cadastro" value="linha">

                <div class="flex items-center gap-3 mb-6 border-b border-slate-100 pb-3">
                    <div class="bg-purple-100 p-2 rounded-lg text-purple-600">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"></path>
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                        </svg>
                    </div>
                    <h2 class="text-lg font-black text-slate-800">Nova Linha / Máquina</h2>
                </div>

                <div class="space-y-4">
                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Login da Máquina</label>
                        <input type="text" name="login" required placeholder="Ex: f1l1" class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-purple-100 focus:border-purple-400 bg-slate-50 focus:bg-white transition-colors lowercase">
                        <p class="text-[10px] text-slate-400 mt-1">O login vira o nome de exibição da linha no sistema todo (ex: F1L1).</p>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Senha p/ Operador</label>
                        <input type="password" name="senha" required placeholder="***" class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-purple-100 focus:border-purple-400 bg-slate-50 focus:bg-white transition-colors">
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Fábrica</label>
                            <input type="number" name="fabrica" required min="1" max="10" placeholder="Ex: 1" class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-purple-100 focus:border-purple-400 bg-slate-50 focus:bg-white transition-colors text-center">
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Capacidade/Dia</label>
                            <input type="number" name="capacidade_dia" required min="1" placeholder="Ex: 42000" class="w-full px-4 py-2.5 border border-purple-200 rounded-xl text-sm focus:ring-2 focus:ring-purple-100 focus:border-purple-400 bg-purple-50 focus:bg-white transition-colors text-purple-700 font-bold">
                        </div>
                    </div>
                    <button type="submit" class="w-full bg-purple-600 hover:bg-purple-700 text-white font-bold py-3 rounded-xl transition-all shadow-sm mt-2">Criar Máquina</button>
                </div>
            </form>

            <!-- TABELA DE LINHAS -->
            <div class="bg-white rounded-2xl shadow-sm border border-slate-200/60 overflow-hidden lg:col-span-2">
                <div class="p-5 border-b border-slate-100 bg-slate-50/50">
                    <h3 class="text-sm font-bold text-slate-700">Linhas Cadastradas (<?= count($linhas_lista) ?>)</h3>
                </div>
                <div class="overflow-x-auto max-h-[420px] overflow-y-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-slate-50 border-b border-slate-200 text-slate-500 text-[10px] uppercase tracking-wider font-bold sticky top-0 z-10">
                            <tr>
                                <th class="p-3">Login</th>
                                <th class="p-3 text-center">Fábrica</th>
                                <th class="p-3 text-right">Capacidade/Dia</th>
                                <th class="p-3">Criada em</th>
                                <th class="p-3 text-center">Ações</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (empty($linhas_lista)): ?>
                                <tr>
                                    <td colspan="5" class="p-6 text-center text-slate-400">Nenhuma linha cadastrada ainda.</td>
                                </tr>
                            <?php endif; ?>
                            <?php foreach ($linhas_lista as $l): ?>
                                <tr class="hover:bg-slate-50">
                                    <td class="p-3 font-bold text-slate-800 uppercase"><?= htmlspecialchars($l['login']) ?></td>
                                    <td class="p-3 text-center font-semibold text-purple-700">F<?= $l['fabrica'] ?></td>
                                    <td class="p-3 text-right font-semibold text-slate-600"><?= number_format($l['capacidade_dia'], 0, ',', '.') ?> un</td>
                                    <td class="p-3 text-slate-400 text-xs"><?= date('d/m/Y', strtotime($l['created_at'])) ?></td>
                                    <td class="p-3">
                                        <div class="flex items-center justify-center gap-1.5">
                                            <button type="button" onclick="abrirEditarLinha(<?= $l['id'] ?>, '<?= htmlspecialchars($l['login'], ENT_QUOTES) ?>', <?= $l['fabrica'] ?>, <?= $l['capacidade_dia'] ?>)" title="Editar" class="w-7 h-7 rounded-md border border-slate-200 text-slate-400 hover:text-blue-600 hover:border-blue-300 flex items-center justify-center">
                                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"></path>
                                                </svg>
                                            </button>
                                            <button type="button" onclick="document.getElementById('modal_ex_linha_<?= $l['id'] ?>').showModal()" title="Excluir" class="w-7 h-7 rounded-md border border-slate-200 text-slate-400 hover:text-rose-600 hover:border-rose-300 flex items-center justify-center">
                                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                                                </svg>
                                            </button>
                                        </div>
                                    </td>
                                </tr>

                                <dialog id="modal_ex_linha_<?= $l['id'] ?>" class="p-0 rounded-2xl shadow-2xl border border-slate-200 w-[95%] max-w-sm bg-white backdrop:bg-slate-900/60 m-auto overflow-hidden">
                                    <div class="p-6 text-center">
                                        <h3 class="text-base font-bold text-slate-800 mb-1.5">Excluir esta linha?</h3>
                                        <p class="text-xs font-medium text-slate-500 mb-6">A linha <strong><?= htmlspecialchars(strtoupper($l['login'])) ?></strong> será removida. Se ela já tiver apontamentos registrados, a exclusão será bloqueada.</p>
                                        <form method="POST" class="flex gap-3">
                                            <input type="hidden" name="acao" value="excluir_linha">
                                            <input type="hidden" name="id" value="<?= $l['id'] ?>">
                                            <button type="button" onclick="this.closest('dialog').close()" class="flex-1 border border-slate-300 text-slate-600 font-bold py-2.5 rounded-lg text-sm">Voltar</button>
                                            <button type="submit" class="flex-1 bg-rose-600 hover:bg-rose-700 text-white font-bold py-2.5 rounded-lg text-sm">Sim, Excluir</button>
                                        </form>
                                    </div>
                                </dialog>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- MODAL ÚNICA DE EDIÇÃO DE LINHA -->
        <dialog id="modal_editar_linha" class="p-0 rounded-[1.5rem] shadow-2xl border border-slate-100 w-[95%] max-w-md bg-white backdrop:bg-slate-900/60 m-auto overflow-hidden">
            <div class="p-6 pb-5 flex justify-between items-start">
                <div class="flex items-center gap-4">
                    <div class="w-12 h-12 rounded-full bg-purple-50 text-purple-600 flex items-center justify-center shrink-0">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"></path>
                        </svg>
                    </div>
                    <div>
                        <h3 class="text-[15px] font-black text-slate-800 uppercase tracking-wide leading-tight">Editar Linha</h3>
                        <p id="editar_linha_subtitulo" class="text-sm font-bold text-slate-400 mt-0.5 uppercase"></p>
                    </div>
                </div>
                <button type="button" onclick="this.closest('dialog').close()" class="w-9 h-9 border-2 border-slate-800 rounded-[10px] flex items-center justify-center text-slate-700 hover:bg-slate-100 transition-colors shrink-0">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>
            <form method="POST" class="px-6 pb-6 space-y-5">
                <input type="hidden" name="acao" value="editar_linha">
                <input type="hidden" name="id" id="editar_linha_id">
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-widest mb-2">Login</label>
                    <input type="text" name="login" id="editar_linha_login" required class="w-full px-4 py-3.5 border border-slate-200 rounded-xl text-sm font-bold text-slate-800 bg-white focus:border-purple-400 focus:ring-1 focus:ring-purple-400 outline-none transition-all lowercase">
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-widest mb-2">Nova Senha (Opcional)</label>
                    <input type="password" name="senha" placeholder="Deixe em branco para manter" class="w-full px-4 py-3.5 border border-slate-200 rounded-xl text-sm font-bold text-slate-800 bg-white focus:border-purple-400 focus:ring-1 focus:ring-purple-400 outline-none transition-all">
                </div>
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-widest mb-2">Fábrica</label>
                        <input type="number" name="fabrica" id="editar_linha_fabrica" required min="1" class="w-full px-4 py-3.5 border border-slate-200 rounded-xl text-sm font-bold text-slate-800 bg-white focus:border-purple-400 focus:ring-1 focus:ring-purple-400 outline-none transition-all text-center">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-widest mb-2">Capacidade/Dia</label>
                        <input type="number" name="capacidade_dia" id="editar_linha_capacidade_dia" required min="1" class="w-full px-4 py-3.5 border border-slate-200 rounded-xl text-sm font-bold text-purple-700 bg-white focus:border-purple-400 focus:ring-1 focus:ring-purple-400 outline-none transition-all">
                    </div>
                </div>
                <div class="flex gap-3 pt-2">
                    <button type="button" onclick="this.closest('dialog').close()" class="flex-1 bg-white border border-slate-300 text-slate-700 hover:bg-slate-50 font-bold py-3.5 rounded-xl transition-colors text-sm">Voltar</button>
                    <button type="submit" class="flex-1 bg-slate-800 hover:bg-black text-white font-bold py-3.5 rounded-xl transition-colors shadow-md text-sm">Salvar</button>
                </div>
            </form>
        </dialog>

    </div>

    <script>
        function abrirEditarLinha(id, login, fabrica, capacidadeDia) {
            document.getElementById('editar_linha_id').value = id;
            document.getElementById('editar_linha_login').value = login;
            document.getElementById('editar_linha_fabrica').value = fabrica;
            document.getElementById('editar_linha_capacidade_dia').value = capacidadeDia;
            document.getElementById('editar_linha_subtitulo').textContent = login.toUpperCase();
            document.getElementById('modal_editar_linha').showModal();
        }
    </script>
</body>

</html>
