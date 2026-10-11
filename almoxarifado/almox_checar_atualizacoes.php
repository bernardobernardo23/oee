<?php
session_start();
require __DIR__ . '/../shared/conexao.php';

// Mesma checagem de acesso do separacao_almoxarifado.php
if (!isset($_SESSION['tipo_acesso']) || $_SESSION['tipo_acesso'] !== 'usuario' || !in_array($_SESSION['setor'], ['ALMOXARIFADO', 'ADMIN'])) {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}

header('Content-Type: application/json');

try {
    $assinatura = $pdo->query("SELECT MAX(atualizado_em) FROM ordens_producao")->fetchColumn();
    echo json_encode(['ok' => true, 'assinatura' => $assinatura]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['ok' => false]);
}