<?php
// ------------------------------------------------------------------
// Proteção contra CSRF (um site externo fazendo o navegador de quem
// está logado mandar um POST pro sistema). Incluído no topo do
// conexao.php -- todo endpoint que grava alguma coisa já inclui o
// conexao.php, então a checagem fica centralizada aqui: se o navegador
// informou de onde veio o POST (Origin, ou Referer como reserva) e esse
// host não é o próprio servidor, bloqueia.
// Compara só o nome do host (sem porta) pra não quebrar acesso por IP,
// por nome ou atrás de proxy que mude a porta.
// ------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $origem_csrf = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
    if ($origem_csrf !== '') {
        $host_origem_csrf = strtolower((string)parse_url($origem_csrf, PHP_URL_HOST));
        $hosts_validos_csrf = [];
        foreach ([$_SERVER['HTTP_HOST'] ?? '', $_SERVER['HTTP_X_FORWARDED_HOST'] ?? ''] as $h_csrf) {
            if ($h_csrf === '') continue;
            $primeiro_csrf = trim(explode(',', $h_csrf)[0]);
            $hosts_validos_csrf[] = strtolower((string)parse_url('http://' . $primeiro_csrf, PHP_URL_HOST));
        }
        if ($host_origem_csrf === '' || !in_array($host_origem_csrf, $hosts_validos_csrf, true)) {
            http_response_code(403);
            die("Requisição bloqueada: origem não autorizada.");
        }
    }
}
