<?php
// Rastreio de paradas do "Recorte Mensal" do dashboard_admin: em que dia,
// em qual linha e em qual OP os minutos parados aconteceram (com a quebra
// por motivo). Mesmo mês/ano e mesmo filtro de fábrica/linha da página,
// mais filtros opcionais de motivo e linha vindos do próprio modal.
session_start();
require __DIR__ . '/../shared/conexao.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['usuario_id']) || ($_SESSION['tipo_acesso'] ?? null) !== 'usuario' || $_SESSION['setor'] !== 'ADMIN') {
    http_response_code(403);
    echo json_encode(['erro' => 'Acesso negado.']);
    exit;
}

$mes_filtro = $_GET['mes'] ?? date('m');
$ano_filtro = $_GET['ano'] ?? date('Y');
if (!preg_match('/^(0[1-9]|1[0-2])$/', (string)$mes_filtro)) $mes_filtro = date('m');
if (!ctype_digit((string)$ano_filtro)) $ano_filtro = date('Y');

$params = [$mes_filtro, $ano_filtro];
$sql_filtro = "";

// Escopo da página (mesma regra do dashboard: linha tem prioridade sobre fábrica)
$fabrica_filtro = isset($_GET['fabrica']) && is_numeric($_GET['fabrica']) ? (int)$_GET['fabrica'] : null;
$linha_filtro = isset($_GET['linha']) && is_numeric($_GET['linha']) ? (int)$_GET['linha'] : null;
if ($linha_filtro) {
    $sql_filtro .= " AND l.id = ? ";
    $params[] = $linha_filtro;
} elseif (!empty($fabrica_filtro)) {
    $sql_filtro .= " AND l.fabrica = ? ";
    $params[] = $fabrica_filtro;
}

// Filtros do próprio modal (motivo / linha específica dentro do escopo)
$motivo_id = isset($_GET['motivo_id']) && ctype_digit((string)$_GET['motivo_id']) ? (int)$_GET['motivo_id'] : 0;
$linha_modal = isset($_GET['linha_modal']) && ctype_digit((string)$_GET['linha_modal']) ? (int)$_GET['linha_modal'] : 0;
if ($motivo_id) {
    $sql_filtro .= " AND m.id = ? ";
    $params[] = $motivo_id;
}
if ($linha_modal) {
    $sql_filtro .= " AND l.id = ? ";
    $params[] = $linha_modal;
}

try {
    // Uma linha por dia + linha de produção + OP + motivo. O agrupamento
    // em dia -> OP -> motivos é feito no PHP logo abaixo.
    $stmt = $pdo->prepare("
        SELECT a.data_registro, l.id AS linha_id, l.fabrica, l.login AS linha, a.ordem_producao,
               m.descricao AS motivo, m.tipo, SUM(ap.minutos_parados) AS minutos
        FROM apontamento_paradas ap
        JOIN apontamentos a ON ap.apontamento_id = a.id
        JOIN linhas l ON a.linha_id = l.id
        JOIN motivos_parada m ON ap.motivo_id = m.id
        WHERE MONTH(a.data_registro) = ? AND YEAR(a.data_registro) = ? {$sql_filtro}
        GROUP BY a.data_registro, l.id, l.fabrica, l.login, a.ordem_producao, m.id, m.descricao, m.tipo
        ORDER BY a.data_registro ASC, l.fabrica ASC, l.login ASC, a.ordem_producao ASC, minutos DESC
    ");
    $stmt->execute($params);

    $dias = [];
    $total = 0;
    $ops = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $minutos = (int)$r['minutos'];
        if ($minutos <= 0) continue;

        $data = $r['data_registro'];
        $chave_op = $r['linha_id'] . '|' . $r['ordem_producao'];
        if (!isset($dias[$data])) {
            $dias[$data] = ['data' => date('d/m/Y', strtotime($data)), 'minutos' => 0, 'ops' => []];
        }
        if (!isset($dias[$data]['ops'][$chave_op])) {
            $dias[$data]['ops'][$chave_op] = [
                'linha' => 'F' . $r['fabrica'] . ' - ' . strtoupper($r['linha']),
                'op' => $r['ordem_producao'],
                'minutos' => 0,
                'motivos' => [],
            ];
        }
        $dias[$data]['minutos'] += $minutos;
        $dias[$data]['ops'][$chave_op]['minutos'] += $minutos;
        $dias[$data]['ops'][$chave_op]['motivos'][] = [
            'motivo' => $r['motivo'],
            'planejada' => $r['tipo'] === 'Planejada',
            'minutos' => $minutos,
        ];
        $total += $minutos;
        $ops[$r['ordem_producao']] = true;
    }

    // Dentro de cada dia, a OP que mais parou aparece primeiro
    foreach ($dias as &$dia) {
        $dia['ops'] = array_values($dia['ops']);
        usort($dia['ops'], fn($a, $b) => $b['minutos'] <=> $a['minutos']);
    }
    unset($dia);

    echo json_encode([
        'total_minutos' => $total,
        'qtd_dias' => count($dias),
        'qtd_ops' => count($ops),
        'dias' => array_values($dias),
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['erro' => 'Erro ao buscar as paradas.']);
}
