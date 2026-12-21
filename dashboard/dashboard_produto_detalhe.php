<?php
// Detalhe de produção de UM produto no período/escopo do "Panorama
// Operacional Global" do dashboard_admin: total, refugo e a quebra por dia
// (com linha e OP de cada lançamento). Chamado via fetch pelo modal
// "Ver Todos" e pelo gráfico do Top 10.
session_start();
require __DIR__ . '/../shared/conexao.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['usuario_id']) || ($_SESSION['tipo_acesso'] ?? null) !== 'usuario' || $_SESSION['setor'] !== 'ADMIN') {
    http_response_code(403);
    echo json_encode(['erro' => 'Acesso negado.']);
    exit;
}

$produto_id = isset($_GET['produto_id']) && ctype_digit((string)$_GET['produto_id']) ? (int)$_GET['produto_id'] : 0;
if (!$produto_id) {
    http_response_code(400);
    echo json_encode(['erro' => 'Produto inválido.']);
    exit;
}

// Mesmos filtros (e mesmas regras de validação) do dashboard_admin.php,
// pra o total do detalhe bater com o número mostrado na lista/gráfico.
$mes_filtro = $_GET['mes'] ?? date('m');
$ano_filtro = $_GET['ano'] ?? date('Y');
if (!preg_match('/^(0[1-9]|1[0-2])$/', (string)$mes_filtro)) $mes_filtro = date('m');
if (!ctype_digit((string)$ano_filtro)) $ano_filtro = date('Y');

$fabrica_filtro = isset($_GET['fabrica']) && is_numeric($_GET['fabrica']) ? (int)$_GET['fabrica'] : null;
$linha_filtro = isset($_GET['linha']) && is_numeric($_GET['linha']) ? (int)$_GET['linha'] : null;

$sql_filtro = "";
$params = [$produto_id];
if ($linha_filtro) {
    $sql_filtro .= " AND l.id = ? ";
    $params[] = $linha_filtro;
} elseif (!empty($fabrica_filtro)) {
    $sql_filtro .= " AND l.fabrica = ? ";
    $params[] = $fabrica_filtro;
}

$escopo_geral = $_GET['escopo_geral'] ?? 'total';
if (!in_array($escopo_geral, ['total', 'mes', 'personalizado'], true)) $escopo_geral = 'total';
$data_inicio = $_GET['data_inicio'] ?? '';
$data_fim = $_GET['data_fim'] ?? '';
if ($escopo_geral === 'personalizado' && (!$data_inicio || !$data_fim || $data_inicio > $data_fim)) {
    $escopo_geral = 'total';
}
if ($escopo_geral === 'mes') {
    $sql_filtro .= " AND MONTH(a.data_registro) = ? AND YEAR(a.data_registro) = ? ";
    array_push($params, $mes_filtro, $ano_filtro);
} elseif ($escopo_geral === 'personalizado') {
    $sql_filtro .= " AND a.data_registro BETWEEN ? AND ? ";
    array_push($params, $data_inicio, $data_fim);
}

try {
    $stmt_prod = $pdo->prepare("SELECT id, codigo, descricao FROM produtos WHERE id = ?");
    $stmt_prod->execute([$produto_id]);
    $produto = $stmt_prod->fetch(PDO::FETCH_ASSOC);
    if (!$produto) {
        http_response_code(404);
        echo json_encode(['erro' => 'Produto não encontrado.']);
        exit;
    }

    // Uma linha por dia + linha de produção + OP. O agrupamento por dia é
    // feito no PHP logo abaixo.
    $stmt = $pdo->prepare("
        SELECT a.data_registro, l.fabrica, l.login AS linha, a.ordem_producao,
               SUM(ap.producao_boas) AS boas, SUM(ap.producao_refugo) AS refugo
        FROM apontamento_producao ap
        JOIN apontamentos a ON ap.apontamento_id = a.id
        JOIN linhas l ON a.linha_id = l.id
        WHERE ap.produto_id = ? {$sql_filtro}
        GROUP BY a.data_registro, l.id, l.fabrica, l.login, a.ordem_producao
        ORDER BY a.data_registro ASC, l.fabrica ASC, l.login ASC, a.ordem_producao ASC
    ");
    $stmt->execute($params);

    $dias = [];
    $total_boas = 0;
    $total_refugo = 0;
    $ops = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $data = $r['data_registro'];
        if (!isset($dias[$data])) {
            $dias[$data] = ['data' => date('d/m/Y', strtotime($data)), 'boas' => 0, 'refugo' => 0, 'lancamentos' => []];
        }
        $boas = (int)$r['boas'];
        $refugo = (int)$r['refugo'];
        $dias[$data]['boas'] += $boas;
        $dias[$data]['refugo'] += $refugo;
        $dias[$data]['lancamentos'][] = [
            'linha' => 'F' . $r['fabrica'] . ' - ' . strtoupper($r['linha']),
            'op' => $r['ordem_producao'],
            'boas' => $boas,
            'refugo' => $refugo,
        ];
        $total_boas += $boas;
        $total_refugo += $refugo;
        $ops[$r['ordem_producao']] = true;
    }

    echo json_encode([
        'produto' => $produto,
        'total_boas' => $total_boas,
        'total_refugo' => $total_refugo,
        'qtd_dias' => count($dias),
        'qtd_ops' => count($ops),
        'dias' => array_values($dias),
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['erro' => 'Erro ao buscar o detalhe do produto.']);
}
