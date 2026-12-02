<?php
/**
 * Poarta aplicației: pagina (pagina.html) se dă doar cuiva intrat în cont;
 * altfel, trimitere la /login.php. pagina.html nu se poate cere direct (.htaccess).
 */
declare(strict_types=1);
require __DIR__ . '/api/_cont.php';

$u = cont_cerePagina();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');
echo str_replace('{{UTILIZATOR}}', h($u['nume']), (string)file_get_contents(__DIR__ . '/pagina.html'));
