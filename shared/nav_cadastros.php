<?php
// ================================================================
// NAVEGAÇÃO ENTRE AS PÁGINAS DE CADASTRO -- cada aba do antigo
// cadastros.php monolítico virou uma página própria (linhas.php,
// usuarios.php, paradas.php, produtos.php, logs_importacao.php).
// Esse partial centraliza a barra de abas, agora como links de
// verdade em vez de troca via JS.
// ================================================================
$abas_cadastro = [
    'linhas.php' => 'Linhas',
    'usuarios.php' => 'Usuários',
    'paradas.php' => 'Motivos de Parada',
    'produtos.php' => 'Produtos & Insumos',
    'logs_importacao.php' => 'Logs de Importação',
];
// PCP só gerencia Produtos & Insumos (e os logs das importações que
// ele mesmo faz) -- Linhas, Usuários e Motivos de Parada são do Admin.
if (($_SESSION['setor'] ?? '') !== 'ADMIN') {
    $abas_cadastro = array_intersect_key($abas_cadastro, array_flip(['produtos.php', 'logs_importacao.php']));
}
$pagina_atual_cadastro = basename($_SERVER['SCRIPT_NAME']);
?>
<div class="flex flex-wrap gap-2 border-b border-slate-200 pb-3">
    <?php foreach ($abas_cadastro as $arquivo => $label): ?>
        <a href="<?= $arquivo ?>" class="px-5 py-2.5 rounded-lg text-sm font-bold transition-colors <?= $pagina_atual_cadastro === $arquivo ? 'bg-slate-800 text-white' : 'bg-white text-slate-500 border border-slate-200 hover:bg-slate-100' ?>"><?= $label ?></a>
    <?php endforeach; ?>
</div>
