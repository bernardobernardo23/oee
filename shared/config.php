<?php
// ------------------------------------------------------------------
// Configuração global -- incluída no topo do conexao.php, então vale
// pra todo endpoint do sistema, independente do php.ini do servidor.
// ------------------------------------------------------------------

// Fuso de São Paulo pra tudo que o PHP gera de data/hora (date(),
// new DateTime() -- horários de apontamento, paradas, OEE, datas de
// notificação). Sem isso vale o date.timezone do php.ini, que no XAMPP
// vem como Europe/Berlin (+5h em relação ao horário da fábrica).
date_default_timezone_set('America/Sao_Paulo');

// Checagem anti-CSRF centralizada (ver comentário no próprio arquivo).
require_once __DIR__ . '/seguranca.php';
