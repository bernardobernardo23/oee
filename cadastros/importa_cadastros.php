<?php
session_start();
require __DIR__ . '/../shared/conexao.php';
require __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;

// Segurança: ADMIN e PCP importam cadastros em massa
if (!isset($_SESSION['tipo_acesso']) || $_SESSION['tipo_acesso'] !== 'usuario' || !in_array($_SESSION['setor'], ['ADMIN', 'PCP'], true)) {
    header("Location: ../index.php");
    exit;
}

// Infere o subtipo de itens_componentes (Lata/Tampa/Valvula/Atuador/
// Bolinha/Caixa/Granel/Outros) a partir de palavras-chave na descrição.
// A planilha só diz "EM" (Embalagem) -- não diz qual subtipo é.
function inferir_subtipo_componente(string $descricao): string
{
    $d = strtoupper($descricao);
    if (str_contains($d, 'LATA')) return 'Lata';
    if (str_contains($d, 'TAMPA')) return 'Tampa';
    if (str_contains($d, 'VALVULA') || str_contains($d, 'VÁLVULA')) return 'Valvula';
    if (str_contains($d, 'ATUADOR')) return 'Atuador';
    if (str_contains($d, 'BOLINHA')) return 'Bolinha';
    if (str_contains($d, 'CAIXA')) return 'Caixa';
    if (str_contains($d, 'GRANEL')) return 'Granel';
    return 'Outros';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['arquivo_excel'])) {
    $file = $_FILES['arquivo_excel'];

    $extensao = pathinfo($file['name'], PATHINFO_EXTENSION);
    if (strtolower($extensao) !== 'xlsx') {
        $_SESSION['flash_mensagem'] = "Por favor, envie apenas planilhas no formato .XLSX (Excel).";
        $_SESSION['flash_tipo'] = 'erro';
        header("Location: produtos.php");
        exit;
    }

    try {
        $spreadsheet = IOFactory::load($file['tmp_name']);
        $sheet = $spreadsheet->getActiveSheet();
        $linhas = $sheet->toArray();

        // Detecta se a primeira linha é cabeçalho (contém "codigo" ou
        // "tipo" em qualquer capitalização) e pula ela nesse caso.
        $primeira = array_map(fn($v) => strtolower(trim((string)$v)), $linhas[0] ?? []);
        $cabecalho_removido = in_array('codigo', $primeira) || in_array('tipo', $primeira);
        if ($cabecalho_removido) {
            array_shift($linhas);
        }

        $pdo->beginTransaction();

        // Cache dos códigos já existentes -- consultamos uma vez só em
        // vez de rodar um SELECT por linha da planilha (que pode ter
        // milhares de linhas). Guarda a descrição (e o tipo, no caso de
        // componente) atual pra podermos comparar com o que veio na
        // planilha e decidir se precisa UPDATE.
        $produtos_existentes = [];
        foreach ($pdo->query("SELECT codigo, descricao FROM produtos") as $row) {
            $produtos_existentes[$row['codigo']] = $row['descricao'];
        }
        $componentes_existentes = [];
        foreach ($pdo->query("SELECT codigo, descricao, tipo FROM itens_componentes") as $row) {
            $componentes_existentes[$row['codigo']] = ['descricao' => $row['descricao'], 'tipo' => $row['tipo']];
        }

        $stmt_insere_produto = $pdo->prepare("INSERT INTO produtos (codigo, descricao) VALUES (?, ?)");
        $stmt_insere_componente = $pdo->prepare("INSERT INTO itens_componentes (codigo, descricao, tipo) VALUES (?, ?, ?)");
        $stmt_atualiza_produto = $pdo->prepare("UPDATE produtos SET descricao = ? WHERE codigo = ?");
        $stmt_atualiza_componente = $pdo->prepare("UPDATE itens_componentes SET descricao = ?, tipo = ? WHERE codigo = ?");

        $produtos_inseridos = 0;
        $produtos_atualizados = 0;
        $produtos_sem_alteracao = 0;
        $componentes_inseridos = 0;
        $componentes_atualizados = 0;
        $componentes_sem_alteracao = 0;
        $linhas_tipo_nao_tratado = 0;
        $linhas_invalidas = 0;

        // Log detalhado -- uma entrada por linha ignorada/inválida, com
        // o motivo exato. É o que permite responder "por que meu produto
        // X não entrou?" sem precisar adivinhar a partir de um número
        // agregado. $numero_linha acompanha a posição REAL na planilha
        // (conta o cabeçalho removido, se houve, pra bater com o Excel).
        $log_itens = [];
        $numero_linha = $cabecalho_removido ? 1 : 0;

        foreach ($linhas as $linha) {
            $numero_linha++;

            // Layout esperado: Codigo(A) | Descricao(B) | Tipo(C)
            $codigo = trim((string)($linha[0] ?? ''));
            $descricao = trim((string)($linha[1] ?? ''));
            $tipo_planilha = strtoupper(trim((string)($linha[2] ?? '')));

            if ($codigo === '' || $descricao === '') {
                $linhas_invalidas++;
                $motivo_invalida = $codigo === '' ? 'Linha sem código' : 'Linha sem descrição';
                $log_itens[] = [$numero_linha, $codigo ?: null, $descricao ?: null, $tipo_planilha ?: null, 'LINHA_INVALIDA', $motivo_invalida];
                continue;
            }

            if ($tipo_planilha === 'PA') {
                if (isset($produtos_existentes[$codigo])) {
                    $descricao_atual = $produtos_existentes[$codigo];
                    if ($descricao_atual !== $descricao) {
                        $stmt_atualiza_produto->execute([$descricao, $codigo]);
                        $produtos_existentes[$codigo] = $descricao; // evita reprocessar se o código repetir dentro da própria planilha
                        $produtos_atualizados++;
                        $log_itens[] = [$numero_linha, $codigo, $descricao, $tipo_planilha, 'ATUALIZADO_PRODUTO', "Descrição atualizada de \"{$descricao_atual}\" para \"{$descricao}\""];
                    } else {
                        $produtos_sem_alteracao++;
                    }
                    continue;
                }
                $stmt_insere_produto->execute([$codigo, $descricao]);
                $produtos_existentes[$codigo] = $descricao;
                $produtos_inseridos++;
            } elseif ($tipo_planilha === 'EM') {
                $subtipo = inferir_subtipo_componente($descricao);
                if (isset($componentes_existentes[$codigo])) {
                    $atual = $componentes_existentes[$codigo];
                    if ($atual['descricao'] !== $descricao || $atual['tipo'] !== $subtipo) {
                        $stmt_atualiza_componente->execute([$descricao, $subtipo, $codigo]);
                        $componentes_existentes[$codigo] = ['descricao' => $descricao, 'tipo' => $subtipo];
                        $componentes_atualizados++;
                        $motivo = $atual['descricao'] !== $descricao
                            ? "Descrição atualizada de \"{$atual['descricao']}\" para \"{$descricao}\""
                            : "Subtipo atualizado de \"{$atual['tipo']}\" para \"{$subtipo}\" (descrição igual)";
                        $log_itens[] = [$numero_linha, $codigo, $descricao, $tipo_planilha, 'ATUALIZADO_COMPONENTE', $motivo];
                    } else {
                        $componentes_sem_alteracao++;
                    }
                    continue;
                }
                $stmt_insere_componente->execute([$codigo, $descricao, $subtipo]);
                $componentes_existentes[$codigo] = ['descricao' => $descricao, 'tipo' => $subtipo];
                $componentes_inseridos++;
            } else {
                // Qualquer outro Tipo (MP, PI, OI, MC, AI, SV, ME, GN, GG, KT...)
                // é ignorado -- o sistema hoje só sabe tratar PA e EM.
                $linhas_tipo_nao_tratado++;
                $tipo_exibido = $tipo_planilha !== '' ? $tipo_planilha : '(vazio)';
                $log_itens[] = [$numero_linha, $codigo, $descricao, $tipo_planilha, 'TIPO_NAO_TRATADO', "Tipo '{$tipo_exibido}' não é reconhecido pelo sistema (só PA e EM)"];
            }
        }

        // Grava o log permanente da importação -- resumo + cada item
        // ignorado com motivo. $log_importacao_id fica na sessão pra
        // produtos.php oferecer o link de download logo em seguida.
        $stmt_log_cabecalho = $pdo->prepare("
            INSERT INTO importacoes_log (usuario_id, nome_arquivo, total_produtos_inseridos, total_produtos_atualizados, total_componentes_inseridos, total_componentes_atualizados, total_ignorados)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        // "Ignorado" agora só sobra pra Tipo não tratado e linha inválida --
        // código já existente não é mais ignorado, é atualizado (ou fica
        // sem alteração se a descrição/subtipo já batiam).
        $total_ignorados_geral = $linhas_tipo_nao_tratado + $linhas_invalidas;
        $stmt_log_cabecalho->execute([
            $_SESSION['usuario_id'],
            $file['name'],
            $produtos_inseridos,
            $produtos_atualizados,
            $componentes_inseridos,
            $componentes_atualizados,
            $total_ignorados_geral,
        ]);
        $log_importacao_id = $pdo->lastInsertId();

        if (!empty($log_itens)) {
            $stmt_log_item = $pdo->prepare("
                INSERT INTO importacoes_log_itens (importacao_id, linha_planilha, codigo, descricao, tipo_planilha, categoria, motivo)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($log_itens as $item) {
                $stmt_log_item->execute([$log_importacao_id, $item[0], $item[1], $item[2], $item[3], $item[4], $item[5]]);
            }
        }

        $pdo->commit();

        $partes = [];
        $partes[] = "{$produtos_inseridos} produto(s) acabado(s) novo(s)";
        $partes[] = "{$componentes_inseridos} insumo(s)/componente(s) novo(s)";
        if ($produtos_atualizados > 0) $partes[] = "{$produtos_atualizados} produto(s) com descrição atualizada";
        if ($componentes_atualizados > 0) $partes[] = "{$componentes_atualizados} insumo(s) atualizado(s)";
        $mensagem = "Importação concluída! " . implode(', ', $partes) . ".";

        $sem_alteracao = $produtos_sem_alteracao + $componentes_sem_alteracao;
        if ($sem_alteracao > 0) {
            $mensagem .= " {$sem_alteracao} item(ns) já estavam com o cadastro em dia.";
        }

        $detalhes = [];
        if ($linhas_tipo_nao_tratado > 0) $detalhes[] = "{$linhas_tipo_nao_tratado} linha(s) com Tipo não tratado pelo sistema (ignoradas)";
        if ($linhas_invalidas > 0) $detalhes[] = "{$linhas_invalidas} linha(s) sem código ou descrição (ignoradas)";

        if (!empty($detalhes)) {
            $mensagem .= " Também foram ignoradas: " . implode(', ', $detalhes) . ".";
        }
        if ($total_ignorados_geral > 0) {
            $mensagem .= " Baixe o log detalhado pra ver linha por linha o que foi ignorado e o motivo.";
        }

        $_SESSION['flash_mensagem'] = $mensagem;
        $_SESSION['flash_tipo'] = 'sucesso';
        $_SESSION['flash_log_importacao_id'] = $log_importacao_id;
        header("Location: produtos.php");
        exit;
    } catch (Exception $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['flash_mensagem'] = "Erro ao processar a planilha: " . $e->getMessage();
        $_SESSION['flash_tipo'] = 'erro';
        header("Location: produtos.php");
        exit;
    }
}

header("Location: produtos.php");
exit;