<?php
session_start();
require __DIR__ . '/../shared/conexao.php';
require_once __DIR__ . '/../shared/notificacoes.php';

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
// MOTOR DE CRUD -- Usuários
// ========================================================================
// Valores aceitos -- iguais aos ENUMs da tabela. Valida no servidor pra
// ninguém mandar um setor/status inventado via DevTools.
$setores_validos = ['ADMIN', 'PCP', 'ALMOXARIFADO', 'FORMULACAO', 'QUALIDADE', 'DIRETORIA'];
$status_validos = ['ATIVO', 'INATIVO'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tipo_cadastro']) && $_POST['tipo_cadastro'] === 'usuario') {
    try {
        if (!in_array($_POST['setor'] ?? '', $setores_validos, true)) {
            throw new InvalidArgumentException("Setor inválido.");
        }
        // Usuários corporativos usam senha com hash.
        $stmt = $pdo->prepare("INSERT INTO usuarios (nome_completo, login, senha, setor) VALUES (?, ?, ?, ?)");
        $stmt->execute([
            trim($_POST['nome_completo']),
            strtolower(trim($_POST['login'])),
            password_hash(trim($_POST['senha']), PASSWORD_DEFAULT),
            $_POST['setor']
        ]);
        $mensagem = "Novo usuário cadastrado com sucesso!";
        $tipo_msg = 'sucesso';
    } catch (InvalidArgumentException $e) {
        $tipo_msg = 'erro';
        $mensagem = "Erro: " . $e->getMessage();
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
        if ($acao === 'editar_usuario') {
            if (!in_array($_POST['setor'] ?? '', $setores_validos, true) || !in_array($_POST['status'] ?? '', $status_validos, true)) {
                throw new InvalidArgumentException("Setor ou status inválido.");
            }
            // Trava anti-trancamento: o Admin logado não pode tirar o
            // próprio acesso (mudar o próprio setor ou se inativar) --
            // senão o sistema pode ficar sem nenhum Admin.
            if ($id === (int)($_SESSION['usuario_id'] ?? 0) && ($_POST['setor'] !== 'ADMIN' || $_POST['status'] !== 'ATIVO')) {
                throw new InvalidArgumentException("Você não pode alterar o próprio setor nem se inativar. Peça pra outro Admin fazer isso.");
            }
            if (!empty($_POST['senha'])) {
                $stmt = $pdo->prepare("UPDATE usuarios SET nome_completo = ?, login = ?, senha = ?, setor = ?, status = ? WHERE id = ?");
                $stmt->execute([trim($_POST['nome_completo']), strtolower(trim($_POST['login'])), password_hash(trim($_POST['senha']), PASSWORD_DEFAULT), $_POST['setor'], $_POST['status'], $id]);
            } else {
                $stmt = $pdo->prepare("UPDATE usuarios SET nome_completo = ?, login = ?, setor = ?, status = ? WHERE id = ?");
                $stmt->execute([trim($_POST['nome_completo']), strtolower(trim($_POST['login'])), $_POST['setor'], $_POST['status'], $id]);
            }
            $mensagem = "Usuário atualizado com sucesso!";
            $tipo_msg = 'sucesso';
        } elseif ($acao === 'excluir_usuario') {
            if ($id === (int)($_SESSION['usuario_id'] ?? 0)) {
                throw new InvalidArgumentException("Você não pode excluir o próprio usuário.");
            }
            $pdo->prepare("DELETE FROM usuarios WHERE id = ?")->execute([$id]);
            $mensagem = "Usuário excluído com sucesso!";
            $tipo_msg = 'sucesso';
        }
    } catch (InvalidArgumentException $e) {
        $tipo_msg = 'erro';
        $mensagem = "Erro: " . $e->getMessage();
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
    $usuarios_lista = $pdo->query("SELECT id, nome_completo, login, setor, status, criado_em FROM usuarios ORDER BY setor ASC, nome_completo ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die("Erro ao carregar listagens: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Usuários - Master Data - MES/OEE</title>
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

            <!-- FORMULÁRIO DE NOVO USUÁRIO -->
            <form method="POST" class="bg-white p-6 rounded-2xl shadow-sm border border-slate-200/60 relative overflow-hidden lg:col-span-1">
                <div class="absolute top-0 left-0 w-full h-1 bg-teal-500"></div>
                <input type="hidden" name="tipo_cadastro" value="usuario">

                <div class="flex items-center gap-3 mb-6 border-b border-slate-100 pb-3">
                    <div class="bg-teal-100 p-2 rounded-lg text-teal-600">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path>
                        </svg>
                    </div>
                    <h2 class="text-lg font-black text-slate-800">Novo Usuário Corporativo</h2>
                </div>

                <div class="space-y-4">
                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Nome Completo</label>
                        <input type="text" name="nome_completo" required placeholder="Ex: Maria Souza" class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-teal-100 focus:border-teal-400 bg-slate-50 focus:bg-white transition-colors">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Login</label>
                        <input type="text" name="login" required placeholder="Ex: maria.souza" class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-teal-100 focus:border-teal-400 bg-slate-50 focus:bg-white transition-colors lowercase">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Senha</label>
                        <input type="password" name="senha" required placeholder="***" class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-teal-100 focus:border-teal-400 bg-slate-50 focus:bg-white transition-colors">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1.5 uppercase tracking-wide">Setor</label>
                        <div class="relative">
                            <select name="setor" required class="w-full px-4 py-2.5 border border-slate-300 rounded-xl text-sm font-semibold focus:ring-2 focus:ring-teal-100 focus:border-teal-400 bg-slate-50 focus:bg-white transition-colors appearance-none">
                                <option value="PCP">PCP</option>
                                <option value="ALMOXARIFADO">Almoxarifado</option>
                                <option value="FORMULACAO">Formulação</option>
                                <option value="ADMIN">Admin</option>
                            </select>
                            <svg class="w-4 h-4 text-slate-400 absolute right-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </div>
                    </div>
                    <button type="submit" class="w-full bg-teal-600 hover:bg-teal-700 text-white font-bold py-3 rounded-xl transition-all shadow-sm mt-2">Criar Usuário</button>
                </div>
            </form>

            <!-- TABELA DE USUÁRIOS -->
            <div class="bg-white rounded-2xl shadow-sm border border-slate-200/60 overflow-hidden lg:col-span-2">
                <div class="p-5 border-b border-slate-100 bg-slate-50/50">
                    <h3 class="text-sm font-bold text-slate-700">Usuários Cadastrados (<?= count($usuarios_lista) ?>)</h3>
                </div>
                <div class="overflow-x-auto max-h-[420px] overflow-y-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-slate-50 border-b border-slate-200 text-slate-500 text-[10px] uppercase tracking-wider font-bold sticky top-0 z-10">
                            <tr>
                                <th class="p-3">Nome</th>
                                <th class="p-3">Login</th>
                                <th class="p-3">Setor</th>
                                <th class="p-3 text-center">Status</th>
                                <th class="p-3 text-center">Ações</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (empty($usuarios_lista)): ?>
                                <tr>
                                    <td colspan="5" class="p-6 text-center text-slate-400">Nenhum usuário cadastrado ainda.</td>
                                </tr>
                            <?php endif; ?>
                            <?php foreach ($usuarios_lista as $u): ?>
                                <tr class="hover:bg-slate-50">
                                    <td class="p-3 font-bold text-slate-800"><?= htmlspecialchars($u['nome_completo']) ?></td>
                                    <td class="p-3 text-slate-600"><?= htmlspecialchars($u['login']) ?></td>
                                    <td class="p-3"><span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase bg-teal-100 text-teal-700"><?= htmlspecialchars($u['setor']) ?></span></td>
                                    <td class="p-3 text-center">
                                        <span class="px-2 py-0.5 rounded text-[10px] font-bold uppercase <?= $u['status'] === 'ATIVO' ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-200 text-slate-500' ?>"><?= htmlspecialchars($u['status']) ?></span>
                                    </td>
                                    <td class="p-3">
                                        <div class="flex items-center justify-center gap-1.5">
                                            <button type="button" onclick="abrirEditarUsuario(<?= $u['id'] ?>, '<?= htmlspecialchars($u['nome_completo'], ENT_QUOTES) ?>', '<?= htmlspecialchars($u['login'], ENT_QUOTES) ?>', '<?= htmlspecialchars($u['setor'], ENT_QUOTES) ?>', '<?= htmlspecialchars($u['status'], ENT_QUOTES) ?>')" title="Editar" class="w-7 h-7 rounded-md border border-slate-200 text-slate-400 hover:text-blue-600 hover:border-blue-300 flex items-center justify-center">
                                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"></path>
                                                </svg>
                                            </button>
                                            <button type="button" onclick="document.getElementById('modal_ex_usuario_<?= $u['id'] ?>').showModal()" title="Excluir" class="w-7 h-7 rounded-md border border-slate-200 text-slate-400 hover:text-rose-600 hover:border-rose-300 flex items-center justify-center">
                                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path>
                                                </svg>
                                            </button>
                                        </div>
                                    </td>
                                </tr>

                                <dialog id="modal_ex_usuario_<?= $u['id'] ?>" class="p-0 rounded-2xl shadow-2xl border border-slate-200 w-[95%] max-w-sm bg-white backdrop:bg-slate-900/60 m-auto overflow-hidden">
                                    <div class="p-6 text-center">
                                        <h3 class="text-base font-bold text-slate-800 mb-1.5">Excluir este usuário?</h3>
                                        <p class="text-xs font-medium text-slate-500 mb-6"><strong><?= htmlspecialchars($u['nome_completo']) ?></strong> será removido. Se ele já tiver ações registradas no sistema (separações, formulações, OPs criadas), a exclusão será bloqueada -- nesse caso, considere só marcar como Inativo.</p>
                                        <form method="POST" class="flex gap-3">
                                            <input type="hidden" name="acao" value="excluir_usuario">
                                            <input type="hidden" name="id" value="<?= $u['id'] ?>">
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

        <!-- MODAL ÚNICA DE EDIÇÃO DE USUÁRIO -->
        <dialog id="modal_editar_usuario" class="p-0 rounded-[1.5rem] shadow-2xl border border-slate-100 w-[95%] max-w-md bg-white backdrop:bg-slate-900/60 m-auto overflow-hidden">
            <div class="p-6 pb-5 flex justify-between items-start">
                <div class="flex items-center gap-4">
                    <div class="w-12 h-12 rounded-full bg-teal-50 text-teal-600 flex items-center justify-center shrink-0">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"></path>
                        </svg>
                    </div>
                    <div>
                        <h3 class="text-[15px] font-black text-slate-800 uppercase tracking-wide leading-tight">Editar Usuário</h3>
                        <p id="editar_usuario_subtitulo" class="text-sm font-bold text-slate-400 mt-0.5"></p>
                    </div>
                </div>
                <button type="button" onclick="this.closest('dialog').close()" class="w-9 h-9 border-2 border-slate-800 rounded-[10px] flex items-center justify-center text-slate-700 hover:bg-slate-100 transition-colors shrink-0">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>
            <form method="POST" class="px-6 pb-6 space-y-5">
                <input type="hidden" name="acao" value="editar_usuario">
                <input type="hidden" name="id" id="editar_usuario_id">
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-widest mb-2">Nome Completo</label>
                    <input type="text" name="nome_completo" id="editar_usuario_nome" required class="w-full px-4 py-3.5 border border-slate-200 rounded-xl text-sm font-bold text-slate-800 bg-white focus:border-teal-400 focus:ring-1 focus:ring-teal-400 outline-none transition-all">
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-widest mb-2">Login</label>
                    <input type="text" name="login" id="editar_usuario_login" required class="w-full px-4 py-3.5 border border-slate-200 rounded-xl text-sm font-bold text-slate-800 bg-white focus:border-teal-400 focus:ring-1 focus:ring-teal-400 outline-none transition-all lowercase">
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-widest mb-2">Nova Senha (Opcional)</label>
                    <input type="password" name="senha" placeholder="Deixe em branco para manter" class="w-full px-4 py-3.5 border border-slate-200 rounded-xl text-sm font-bold text-slate-800 bg-white focus:border-teal-400 focus:ring-1 focus:ring-teal-400 outline-none transition-all">
                </div>
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-widest mb-2">Setor</label>
                        <div class="relative">
                            <select name="setor" id="editar_usuario_setor" required class="w-full px-4 py-3.5 border border-slate-200 rounded-xl text-sm font-bold text-slate-800 bg-white focus:border-teal-400 focus:ring-1 focus:ring-teal-400 outline-none transition-all appearance-none cursor-pointer">
                                <?php foreach (['PCP', 'ALMOXARIFADO', 'FORMULACAO', 'QUALIDADE', 'DIRETORIA', 'ADMIN'] as $s): ?>
                                    <option value="<?= $s ?>"><?= ucfirst(strtolower($s)) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <svg class="w-4 h-4 text-slate-400 absolute right-4 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </div>
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-widest mb-2">Status</label>
                        <div class="relative">
                            <select name="status" id="editar_usuario_status" required class="w-full px-4 py-3.5 border border-slate-200 rounded-xl text-sm font-bold text-slate-800 bg-white focus:border-teal-400 focus:ring-1 focus:ring-teal-400 outline-none transition-all appearance-none cursor-pointer">
                                <option value="ATIVO">Ativo</option>
                                <option value="INATIVO">Inativo</option>
                            </select>
                            <svg class="w-4 h-4 text-slate-400 absolute right-4 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </div>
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
        function abrirEditarUsuario(id, nome, login, setor, status) {
            document.getElementById('editar_usuario_id').value = id;
            document.getElementById('editar_usuario_nome').value = nome;
            document.getElementById('editar_usuario_login').value = login;
            document.getElementById('editar_usuario_setor').value = setor;
            document.getElementById('editar_usuario_status').value = status;
            document.getElementById('editar_usuario_subtitulo').textContent = nome;
            document.getElementById('modal_editar_usuario').showModal();
        }
    </script>
</body>

</html>
