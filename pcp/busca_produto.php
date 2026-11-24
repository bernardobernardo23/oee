<?php
session_start();
require __DIR__ . '/../shared/conexao.php';

header('Content-Type: application/json');

// Mesma trava da tela que chama este endpoint (programacao_pcp.php).
if (!isset($_SESSION['tipo_acesso']) || $_SESSION['tipo_acesso'] !== 'usuario' || !in_array($_SESSION['setor'] ?? '', ['PCP', 'ADMIN'], true)) {
    http_response_code(401);
    echo json_encode(['erro' => 'nao_autenticado']);
    exit;
}

$codigo = $_GET['codigo'] ?? '';

if (empty($codigo)) {
    echo json_encode(['erro' => 'vazio']);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT id, descricao FROM produtos WHERE codigo = :codigo");
    $stmt->execute(['codigo' => $codigo]);
    $produto = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($produto) {
        // Devolve JSON com ID e Descrição se encontrar
        echo json_encode(['id' => $produto['id'], 'descricao' => $produto['descricao']]);
    } else {
        echo json_encode(['erro' => 'nao_encontrado']);
    }
} catch (Exception $e) {
    echo json_encode(['erro' => 'erro_banco']);
}
?>