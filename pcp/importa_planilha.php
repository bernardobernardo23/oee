<?php
session_start();
require __DIR__ . '/../shared/conexao.php';
require_once __DIR__ . '/../shared/card_op.php';
require_once __DIR__ . '/../shared/notificacoes.php';

// É OBRIGATÓRIO ter rodado "composer require phpoffice/phpspreadsheet" antes
require __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

// Segurança de acesso
if (!isset($_SESSION['tipo_acesso']) || $_SESSION['tipo_acesso'] !== 'usuario' || !in_array($_SESSION['setor'], ['PCP', 'ADMIN'])) {
    header("Location: ../index.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['arquivo_excel'])) {
    $file = $_FILES['arquivo_excel'];

    // Valida extensão
    $extensao = pathinfo($file['name'], PATHINFO_EXTENSION);
    if (strtolower($extensao) !== 'xlsx') {
        $_SESSION['flash_mensagem'] = "Por favor, envie apenas planilhas no formato .XLSX (Excel).";
        $_SESSION['flash_tipo'] = 'erro';
        header("Location: programacao_pcp.php");
        exit;
    }

    try {
        // Carrega o arquivo Excel
        $spreadsheet = IOFactory::load($file['tmp_name']);

        // Extrai todas as abas presentes no arquivo
        $sheetNames = $spreadsheet->getSheetNames();

        $pdo->beginTransaction();

        $ops_criadas_no_lote = [];  // Cache local: op_sistema (do arquivo) => op_id, evita reconsultar o banco a cada linha
        $ops_ja_existentes   = [];  // op_sistema que já existiam no banco ANTES desta importação (duplicatas)
        $criador_id = $_SESSION['usuario_id'];
        $ops_inseridas = 0;
        $ops_novas_lista = [];     // números das OPs criadas, pra notificação-resumo no final

        // Preparação das Queries de inserção
        $stmt_busca_prod  = $pdo->prepare("SELECT id FROM produtos WHERE codigo = ? LIMIT 1");
        $stmt_busca_linha = $pdo->prepare("SELECT id FROM linhas WHERE login = ? LIMIT 1");
        $stmt_max_ordem   = $pdo->prepare("SELECT COALESCE(MAX(ordem_fila), 0) FROM ordens_producao WHERE linha_id = ?");
        $stmt_insere_op   = $pdo->prepare("INSERT INTO ordens_producao (op_sistema, linha_id, criador_id, data_planejada, status, observacao_almoxarifado, ordem_fila) VALUES (?, ?, ?, ?, 'PROGRAMADO', ?, ?)");
        $stmt_insere_pa   = $pdo->prepare("INSERT INTO op_produtos (op_id, produto_id, quantidade_planejada) VALUES (?, ?, ?)");

        // Percorre aba por aba do arquivo
        foreach ($sheetNames as $nomeAba) {

            // O nome da aba TEM que bater com o login da linha (ex: "l1f1")
            $stmt_busca_linha->execute([strtolower(trim($nomeAba))]);
            $linha_id = $stmt_busca_linha->fetchColumn();

            // Se a aba for genérica (ex: "Instruções", "Planilha1"), o sistema ignora e passa para a próxima
            if (!$linha_id) continue;

            $sheet = $spreadsheet->getSheetByName($nomeAba);
            // formatData=false é o que importa aqui: sem isso, células de
            // data verdadeiras (formatadas como data no Excel) voltam como
            // TEXTO já formatado conforme a config regional de quem editou
            // a planilha -- se for mm/dd/yyyy (padrão americano), a gente
            // recebe "08/04/2026" pra uma data que é 4 de agosto, e nosso
            // parser d/m/Y (corretamente brasileiro) lê isso invertido.
            // Com formatData=false, recebemos sempre o número de série do
            // Excel (uma contagem de dias, sem formato/idioma nenhum) pra
            // qualquer célula que seja uma data de verdade -- 100% imune
            // a esse tipo de ambiguidade regional.
            $linhasExcel = $sheet->toArray(null, true, false, false);

            // Remove o cabeçalho (Primeira linha)
            array_shift($linhasExcel);

            // Prioridade da esteira: a esteira já usa "ordem_fila ASC" pra
            // decidir quem vem primeiro (1 = maior prioridade). Sem
            // preencher esse campo aqui, toda OP importada nascia com
            // ordem_fila NULL -- e NULL sempre ordena ANTES de qualquer
            // número no MySQL/PHP, então toda importação furava a fila na
            // frente de tudo que já estava priorizado manualmente.
            // Começa do que já existe pra essa linha (novas OPs entram
            // no FIM da fila atual, não pulam pra frente) e vai
            // incrementando na mesma ordem das linhas da planilha --
            // a primeira linha da aba vira a de maior prioridade entre as
            // importadas, a última vira a de menor.
            $stmt_max_ordem->execute([$linha_id]);
            $proxima_ordem_fila = (int)$stmt_max_ordem->fetchColumn() + 1;

            $numero_linha_arquivo = 1;

            foreach ($linhasExcel as $dados) {
                $numero_linha_arquivo++;

                // Ignora linhas totalmente vazias no meio da aba
                if (empty(array_filter($dados))) continue;

                // Layout Excel: OP(0), Data(1), Cód_Produto(2), Qtd(3), Obs(4)
                $op_sistema  = trim($dados[0] ?? '');
                $data_excel  = trim($dados[1] ?? '');
                $codigo_prod = trim($dados[2] ?? '');
                $quantidade  = (int)($dados[3] ?? 0);
                $observacao  = trim($dados[4] ?? '');

                if (empty($op_sistema) || empty($codigo_prod) || $quantidade <= 0) continue;

                // Converte a data do formato bizarro do Excel para o formato do banco (Y-m-d)
                $data_planejada = date('Y-m-d');
                if (is_numeric($data_excel)) {
                    $data_planejada = Date::excelToDateTimeObject($data_excel)->format('Y-m-d');
                } else {
                    $dt = DateTime::createFromFormat('d/m/Y', $data_excel);
                    if ($dt) $data_planejada = $dt->format('Y-m-d');
                }

                // Valida Produto
                $stmt_busca_prod->execute([$codigo_prod]);
                $produto_id = $stmt_busca_prod->fetchColumn();

                if (!$produto_id) {
                    throw new Exception("Erro na Aba '{$nomeAba}', linha {$numero_linha_arquivo}: Produto '{$codigo_prod}' não cadastrado no sistema.");
                }

                // Sistema de Lote: Evita recriar a mesma OP se ela tiver 2 produtos nas linhas seguintes
                $op_ja_existia = false;

                if (!isset($ops_criadas_no_lote[$op_sistema])) {

                    $chk = $pdo->prepare("SELECT id, status FROM ordens_producao WHERE op_sistema = ?");
                    $chk->execute([$op_sistema]);
                    $existente = $chk->fetch(PDO::FETCH_ASSOC);

                    // Se a OP existente está CANCELADA, ela não deve travar o
                    // reaproveitamento do número (mesma lógica de
                    // programacao_pcp.php na criação manual) -- renomeia a
                    // cancelada (mantém o histórico intacto) e importa a nova
                    // normalmente, em vez de contar como duplicata ignorada.
                    if ($existente && normalizaStatus($existente['status']) === 'CANCELADO') {
                        $novo_nome_antiga = $op_sistema . '-CANC-' . $existente['id'];
                        $pdo->prepare("UPDATE ordens_producao SET op_sistema = ? WHERE id = ?")->execute([$novo_nome_antiga, $existente['id']]);
                        $existente = null;
                    }

                    if ($existente) {
                        // OP já existia no banco ANTES desta importação -> registra como duplicata
                        $op_id = $existente['id'];
                        $op_ja_existia = true;

                        if (!in_array($op_sistema, $ops_ja_existentes)) {
                            $ops_ja_existentes[] = $op_sistema;
                        }
                    } else {
                        $stmt_insere_op->execute([$op_sistema, $linha_id, $criador_id, $data_planejada, $observacao, $proxima_ordem_fila]);
                        $op_id = $pdo->lastInsertId();
                        $ops_inseridas++;
                        $ops_novas_lista[] = $op_sistema;
                        $proxima_ordem_fila++;
                    }

                    // Guarda no cache tanto o id quanto se já existia, pra próximas linhas da mesma OP no arquivo
                    $ops_criadas_no_lote[$op_sistema] = ['id' => $op_id, 'ja_existia' => $op_ja_existia];
                } else {
                    $op_id = $ops_criadas_no_lote[$op_sistema]['id'];
                    $op_ja_existia = $ops_criadas_no_lote[$op_sistema]['ja_existia'];
                }

                // Se a OP já existia antes da importação, NÃO insere produtos de novo nela.
                // Isso evita duplicar linhas em op_produtos a cada vez que a mesma planilha é reenviada.
                if ($op_ja_existia) continue;

                // Insere os produtos daquela OP (somente para OPs novas, criadas nesta importação)
                $stmt_insere_pa->execute([$op_id, $produto_id, $quantidade]);
            }
        }

        $pdo->commit();

        // Mesmos setores avisados na criação manual de OP (programacao_pcp.php),
        // mas numa notificação-resumo por setor -- uma por OP inundaria o sino
        // numa importação grande. Fica fora da transação: se a notificação
        // falhar, as OPs já importadas continuam valendo.
        if (!empty($ops_novas_lista)) {
            $qtd_novas = count($ops_novas_lista);
            $lista_novas = implode(', ', array_slice($ops_novas_lista, 0, 15)) . ($qtd_novas > 15 ? ' e mais ' . ($qtd_novas - 15) : '');
            try {
                notificar_setor($pdo, 'ALMOXARIFADO', null, 'OP_NOVA', "{$qtd_novas} nova(s) OP(s) importada(s) por planilha, aguardando separação: {$lista_novas}.");
                notificar_setor($pdo, 'FORMULACAO', null, 'OP_NOVA', "{$qtd_novas} nova(s) OP(s) importada(s) por planilha, aguardando formulação: {$lista_novas}.");
                notificar_setor($pdo, 'ADMIN', null, 'OP_NOVA', "{$qtd_novas} nova(s) OP(s) importada(s) por planilha: {$lista_novas}.");
            } catch (PDOException $e) {
                error_log("Falha ao notificar importação de OPs: " . $e->getMessage());
            }
        }

        // Monta a mensagem final, avisando também sobre duplicatas ignoradas
        $mensagem = "Planilha de lote processada! {$ops_inseridas} nova(s) OP(s) distribuída(s) entre as linhas de produção.";

        if (!empty($ops_ja_existentes)) {
            $qtd_duplicadas = count($ops_ja_existentes);
            $lista_duplicadas = implode(', ', $ops_ja_existentes);
            $mensagem .= " Atenção: {$qtd_duplicadas} OP(s) já existiam no sistema e foram ignoradas (nenhum produto foi duplicado): {$lista_duplicadas}.";
        }

        $_SESSION['flash_mensagem'] = $mensagem;
        $_SESSION['flash_tipo'] = !empty($ops_ja_existentes) && $ops_inseridas === 0 ? 'erro' : 'sucesso';
        header("Location: programacao_pcp.php");
        exit;
    } catch (Exception $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['flash_mensagem'] = $e->getMessage();
        $_SESSION['flash_tipo'] = 'erro';
        header("Location: programacao_pcp.php");
        exit;
    }
}
?>