<?php
// Detalhe completo de UMA OP pro dashboard_admin (aberto ao clicar numa OP
// no rastreio de paradas ou no detalhe de produto): dados da OP, produtos
// planejado x apontado e todos os turnos com produção e paradas.
// A OP é identificada pelo número (op_sistema), que é como os apontamentos
// guardam a OP (apontamentos.ordem_producao).
session_start();
require __DIR__ . '/../shared/conexao.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['usuario_id']) || ($_SESSION['tipo_acesso'] ?? null) !== 'usuario' || $_SESSION['setor'] !== 'ADMIN') {
    http_response_code(403);
    echo json_encode(['erro' => 'Acesso negado.']);
    exit;
}

$numero_op = trim((string)($_GET['op'] ?? ''));
if ($numero_op === '' || mb_strlen($numero_op) > 50) {
    http_response_code(400);
    echo json_encode(['erro' => 'OP inválida.']);
    exit;
}

try {
    // Dados da OP (pode não existir mais no cadastro -- ex.: apontamento
    // antigo de OP apagada. Nesse caso mostra só os turnos.)
    $stmt_op = $pdo->prepare("
        SELECT op.id, op.op_sistema, op.status, op.data_planejada, op.data_criado,
               op.data_separacao, op.data_formulacao,
               l.fabrica, l.login AS linha, u.nome_completo AS criador
        FROM ordens_producao op
        LEFT JOIN linhas l ON op.linha_id = l.id
        LEFT JOIN usuarios u ON op.criador_id = u.id
        WHERE op.op_sistema = ?
    ");
    $stmt_op->execute([$numero_op]);
    $op = $stmt_op->fetch(PDO::FETCH_ASSOC) ?: null;

    $produtos = [];
    if ($op) {
        $stmt_prods = $pdo->prepare("
            SELECT p.codigo, p.descricao, op_p.quantidade_planejada, op_p.quantidade_apontada
            FROM op_produtos op_p JOIN produtos p ON op_p.produto_id = p.id
            WHERE op_p.op_id = ? ORDER BY op_p.id
        ");
        $stmt_prods->execute([$op['id']]);
        $produtos = $stmt_prods->fetchAll(PDO::FETCH_ASSOC);

        $fmt = fn($d) => $d ? date('d/m/Y H:i', strtotime($d)) : null;
        $op['linha'] = $op['linha'] !== null ? 'F' . $op['fabrica'] . ' - ' . strtoupper($op['linha']) : null;
        $op['data_planejada'] = $op['data_planejada'] ? date('d/m/Y', strtotime($op['data_planejada'])) : null;
        $op['data_criado'] = $fmt($op['data_criado']);
        $op['data_separacao'] = $fmt($op['data_separacao']);
        $op['data_formulacao'] = $fmt($op['data_formulacao']);
        unset($op['fabrica']);
    }

    // Turnos (apontamentos) da OP, do mais antigo pro mais recente
    $stmt_turnos = $pdo->prepare("
        SELECT a.id, a.data_registro, a.hora_inicio, a.hora_fim, a.nome_operador, a.situacao,
               a.motivo_interrupcao, a.oee_geral, l.fabrica, l.login AS linha
        FROM apontamentos a JOIN linhas l ON a.linha_id = l.id
        WHERE a.ordem_producao = ?
        ORDER BY a.data_registro ASC, a.hora_inicio ASC, a.id ASC
    ");
    $stmt_turnos->execute([$numero_op]);
    $turnos = $stmt_turnos->fetchAll(PDO::FETCH_ASSOC);

    $producao_por_turno = [];
    $paradas_por_turno = [];
    if ($turnos) {
        $ids = array_column($turnos, 'id');
        $ph = implode(',', array_fill(0, count($ids), '?'));

        $stmt_p = $pdo->prepare("
            SELECT apontamento_id, SUM(producao_boas) AS boas, SUM(producao_refugo) AS refugo
            FROM apontamento_producao WHERE apontamento_id IN ($ph) GROUP BY apontamento_id
        ");
        $stmt_p->execute($ids);
        foreach ($stmt_p->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $producao_por_turno[$r['apontamento_id']] = $r;
        }

        $stmt_pa = $pdo->prepare("
            SELECT ap.apontamento_id, m.descricao AS motivo, m.tipo, SUM(ap.minutos_parados) AS minutos
            FROM apontamento_paradas ap JOIN motivos_parada m ON ap.motivo_id = m.id
            WHERE ap.apontamento_id IN ($ph)
            GROUP BY ap.apontamento_id, m.id, m.descricao, m.tipo
            ORDER BY minutos DESC
        ");
        $stmt_pa->execute($ids);
        foreach ($stmt_pa->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ((int)$r['minutos'] <= 0) continue;
            $paradas_por_turno[$r['apontamento_id']][] = [
                'motivo' => $r['motivo'],
                'planejada' => $r['tipo'] === 'Planejada',
                'minutos' => (int)$r['minutos'],
            ];
        }
    }

    $total_boas = 0;
    $total_refugo = 0;
    $total_parado = 0;
    $lista_turnos = [];
    foreach ($turnos as $t) {
        $prod = $producao_por_turno[$t['id']] ?? ['boas' => 0, 'refugo' => 0];
        $paradas = $paradas_por_turno[$t['id']] ?? [];
        $minutos_parados = array_sum(array_column($paradas, 'minutos'));
        $total_boas += (int)$prod['boas'];
        $total_refugo += (int)$prod['refugo'];
        $total_parado += $minutos_parados;

        $lista_turnos[] = [
            'data' => date('d/m/Y', strtotime($t['data_registro'])),
            'inicio' => $t['hora_inicio'] ? date('H:i', strtotime($t['hora_inicio'])) : null,
            'fim' => $t['hora_fim'] ? date('H:i', strtotime($t['hora_fim'])) : null,
            'linha' => 'F' . $t['fabrica'] . ' - ' . strtoupper($t['linha']),
            'operador' => $t['nome_operador'],
            'interrompido' => $t['situacao'] === 'INTERROMPIDO',
            'motivo_interrupcao' => $t['motivo_interrupcao'],
            'oee' => $t['oee_geral'] !== null ? (float)$t['oee_geral'] : null,
            'boas' => (int)$prod['boas'],
            'refugo' => (int)$prod['refugo'],
            'minutos_parados' => $minutos_parados,
            'paradas' => $paradas,
        ];
    }

    echo json_encode([
        'numero_op' => $numero_op,
        'op' => $op,
        'produtos' => $produtos,
        'total_boas' => $total_boas,
        'total_refugo' => $total_refugo,
        'total_parado' => $total_parado,
        'turnos' => $lista_turnos,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['erro' => 'Erro ao buscar a OP.']);
}
