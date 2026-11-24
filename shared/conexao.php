<?php
// Fuso horário (São Paulo) + checagem anti-CSRF -- ver shared/config.php.
require_once __DIR__ . '/config.php';

$host = 'localhost';
$dbname = 'oee_dev';
$user = 'root';
$pass = '';
try {
    // Cria a conexão PDO
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8", $user, $pass);

    // Configura o PDO para relatar erros de forma clara (modo de exceção)
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

} catch (PDOException $e) {
    // Detalhe técnico vai pro log do servidor, não pra tela -- a
    // mensagem do PDO expõe host/usuário do banco pra quem estiver vendo.
    error_log("Erro na conexão com o banco de dados: " . $e->getMessage());
    die("Erro na conexão com o banco de dados. Avise o administrador do sistema.");
}
?>