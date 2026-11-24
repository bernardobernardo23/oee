<?php
session_start();
require __DIR__ . '/../shared/conexao.php';

header('Content-Type: application/json');

// Mesma trava da tela que chama este endpoint (programacao_pcp.php).
if (!isset($_SESSION['tipo_acesso']) || $_SESSION['tipo_acesso'] !== 'usuario' || !in_array($_SESSION['setor'] ?? '', ['PCP', 'ADMIN'], true)) {
    http_response_code(401);
    echo json_encode([]);
    exit;
}

$termo = isset($_GET['termo']) ? trim($_GET['termo']) : '';
$tabela = $_GET['tabela'] ?? ''; // 'produto' ou 'insumo'

if ($termo === '' || !in_array($tabela, ['produto', 'insumo'])) {
    echo json_encode([]);
    exit;
}

$busca = "%$termo%";

try {
    if ($tabela === 'produto') {
        // Busca na tabela de Produtos Acabados
        $stmt = $pdo->prepare("SELECT id, codigo, descricao FROM produtos WHERE codigo LIKE ? OR descricao LIKE ? LIMIT 15");
        $stmt->execute([$busca, $busca]);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    } else {
        // Busca na tabela de Componentes/Insumos
        $stmt = $pdo->prepare("SELECT id, codigo, descricao, tipo FROM itens_componentes WHERE codigo LIKE ? OR descricao LIKE ? LIMIT 15");
        $stmt->execute([$busca, $busca]);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    }
} catch (PDOException $e) {
    echo json_encode([]);
}