<?php
session_start();
require __DIR__ . '/../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Segurança: mesmo grupo que tem acesso às importações que esses
// modelos alimentam (ADMIN e PCP).
if (!isset($_SESSION['tipo_acesso']) || $_SESSION['tipo_acesso'] !== 'usuario' || !in_array($_SESSION['setor'], ['ADMIN', 'PCP'], true)) {
    header("Location: ../index.php");
    exit;
}

$tipo = $_GET['tipo'] ?? '';

if ($tipo === 'geral') {
    // Layout esperado por importa_cadastros.php: Codigo(A) | Descricao(B) | Tipo(C)
    $nome_arquivo = 'modelo_importacao_planilha_geral.xlsx';
    $cabecalho = ['Codigo', 'Descricao', 'Tipo'];
    $exemplos = [
        ['5860', 'TINTA UG BEIGE 210G EXEMPLO', 'PA'],
        ['1200', 'LATA 18L REDONDA EXEMPLO', 'EM'],
    ];
    $nota = 'Tipo: PA = Produto Acabado, EM = Insumo/Componente (Lata, Tampa, Válvula). Qualquer outro Tipo é ignorado na importação.';
} else {
    die("Tipo de modelo inválido.");
}

$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();

$sheet->fromArray($cabecalho, null, 'A1');
$sheet->getStyle('A1:' . $sheet->getHighestColumn() . '1')->getFont()->setBold(true);

$sheet->fromArray($exemplos, null, 'A2');

foreach (range('A', $sheet->getHighestColumn()) as $coluna) {
    $sheet->getColumnDimension($coluna)->setAutoSize(true);
}

$linha_nota = count($exemplos) + 3;
$sheet->setCellValue('A' . $linha_nota, $nota);
$sheet->getStyle('A' . $linha_nota)->getFont()->setItalic(true)->setSize(9);
$sheet->getStyle('A' . $linha_nota)->getFont()->getColor()->setRGB('808080');

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $nome_arquivo . '"');
header('Cache-Control: max-age=0');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
exit;
