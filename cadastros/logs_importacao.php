<?php
session_start();
require __DIR__ . '/../shared/conexao.php';
require_once __DIR__ . '/../shared/notificacoes.php';

if (!isset($_SESSION['tipo_acesso']) || $_SESSION['tipo_acesso'] !== 'usuario' || !in_array($_SESSION['setor'], ['ADMIN', 'PCP'], true)) {
    header("Location: ../index.php");
    exit;
}

try {
    // Cada importação por planilha geral feita em produtos.php gera uma
    // linha aqui.
    $logs = $pdo->query("
        SELECT il.id, il.nome_arquivo, il.total_produtos_inseridos, il.total_produtos_atualizados,
               il.total_componentes_inseridos, il.total_componentes_atualizados,
               il.total_ignorados, il.criado_em,
               u.nome_completo
        FROM importacoes_log il
        JOIN usuarios u ON il.usuario_id = u.id
        ORDER BY il.criado_em DESC
        LIMIT 200
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die("Erro ao carregar logs de importação: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="pt-br">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Logs de Importação - Master Data - MES/OEE</title>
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

        <?php include __DIR__ . '/../shared/nav_cadastros.php'; ?>

        <div class="bg-white rounded-2xl shadow-sm border border-slate-200/60 overflow-hidden">
            <div class="p-5 border-b border-slate-100 bg-slate-50/50">
                <h3 class="text-sm font-bold text-slate-700">Histórico de Importações (últimas <?= count($logs) ?>)</h3>
                <p class="text-xs text-slate-400 font-medium mt-0.5">Toda importação por planilha feita em <a href="produtos.php" class="text-indigo-600 hover:underline font-bold">Produtos &amp; Insumos</a> aparece aqui.</p>
            </div>
            <?php if (empty($logs)): ?>
                <div class="p-10 text-center text-sm text-slate-400 font-medium">Nenhuma importação foi feita ainda.</div>
            <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-slate-50 border-b border-slate-200 text-slate-500 text-[10px] uppercase tracking-wider font-bold">
                            <tr>
                                <th class="p-3">Data/Hora</th>
                                <th class="p-3">Arquivo</th>
                                <th class="p-3">Importado por</th>
                                <th class="p-3 text-right">Produtos</th>
                                <th class="p-3 text-right">Insumos</th>
                                <th class="p-3 text-right">Ignorados</th>
                                <th class="p-3 text-center">Log</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php foreach ($logs as $log): ?>
                                <?php
                                    $produtos_total = $log['total_produtos_inseridos'] + $log['total_produtos_atualizados'];
                                    $componentes_total = $log['total_componentes_inseridos'] + $log['total_componentes_atualizados'];
                                ?>
                                <tr class="hover:bg-slate-50">
                                    <td class="p-3 text-slate-500 text-xs whitespace-nowrap"><?= date('d/m/Y H:i', strtotime($log['criado_em'])) ?></td>
                                    <td class="p-3 font-semibold text-slate-700"><?= htmlspecialchars($log['nome_arquivo']) ?></td>
                                    <td class="p-3 text-slate-600"><?= htmlspecialchars($log['nome_completo']) ?></td>
                                    <td class="p-3 text-right font-semibold text-slate-600">
                                        <?= $produtos_total > 0 ? number_format($produtos_total, 0, ',', '.') : '&mdash;' ?>
                                        <?php if ($log['total_produtos_atualizados'] > 0): ?><span class="text-[10px] text-amber-600 font-bold block">(<?= $log['total_produtos_atualizados'] ?> atualiz.)</span><?php endif; ?>
                                    </td>
                                    <td class="p-3 text-right font-semibold text-slate-600">
                                        <?= $componentes_total > 0 ? number_format($componentes_total, 0, ',', '.') : '&mdash;' ?>
                                        <?php if ($log['total_componentes_atualizados'] > 0): ?><span class="text-[10px] text-amber-600 font-bold block">(<?= $log['total_componentes_atualizados'] ?> atualiz.)</span><?php endif; ?>
                                    </td>
                                    <td class="p-3 text-right font-semibold <?= $log['total_ignorados'] > 0 ? 'text-rose-600' : 'text-slate-400' ?>"><?= $log['total_ignorados'] > 0 ? number_format($log['total_ignorados'], 0, ',', '.') : '&mdash;' ?></td>
                                    <td class="p-3 text-center">
                                        <a href="baixar_log_importacao.php?id=<?= $log['id'] ?>" title="Baixar log detalhado (CSV)" class="inline-flex w-7 h-7 rounded-md border border-slate-200 text-slate-400 hover:text-indigo-600 hover:border-indigo-300 items-center justify-center">
                                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v12m0 0l-4-4m4 4l4-4M4 20h16"></path>
                                            </svg>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

    </div>
</body>

</html>
