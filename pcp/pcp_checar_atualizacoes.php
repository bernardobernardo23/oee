<?php
session_start();
require __DIR__ . '/../shared/conexao.php';

// Mesma checagem de acesso do programacao_pcp.php -- esse endpoint só
// devolve UM timestamp, nada de dado sensível, mas ainda assim
// mantém a mesma trava de quem pode ver.
if (!isset($_SESSION['tipo_acesso']) || $_SESSION['tipo_acesso'] !== 'usuario' || !in_array($_SESSION['setor'], ['PCP', 'ADMIN'])) {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}

header('Content-Type: application/json');

try {
    // Query propositalmente barata -- só um MAX() num índice, sem
    // JOIN nenhum. É pra isso rodar a cada ~20s sem pesar no banco.
    $assinatura = $pdo->query("SELECT MAX(atualizado_em) FROM ordens_producao")->fetchColumn();
    echo json_encode(['ok' => true, 'assinatura' => $assinatura]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['ok' => false]);
}