<?php
/**
 * Ieșirea din cont, din butonul „Ieși” al paginii:
 *   POST, cu antetul X-Autobot-Ordin: 1 (un formular de pe alt site nu-l poate pune)
 * Intrarea și schimbarea parolei sunt pagini: /login.php și /parola.php.
 */
declare(strict_types=1);
require __DIR__ . '/_cont.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') eroare('Doar POST.', 405);
if (($_SERVER['HTTP_X_AUTOBOT_ORDIN'] ?? '') !== '1') eroare('Lipsește antetul X-Autobot-Ordin.', 403);
cont_iesi();
raspunde(['ok' => true]);
