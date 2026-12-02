<?php
/**
 * Conturile site-ului: intrarea cu nume + parolă, „ține-mă minte”, ieșirea.
 *
 * Înlocuiește parola HTTP Basic din cPanel (01–02.12.2026), care cerea parola
 * într-o fereastră a browserului și nu ținea minte nimic.
 *
 * TREI FELURI de a fi recunoscut, în ordinea asta:
 *   1. sesiunea PHP (cookie `autobot`, până se închide browserul)
 *   2. cookie-ul `autobot_tine` (30 de zile, prelungit la fiecare folosire) —
 *      „selector:validator”; în bază stă doar hash-ul validatorului, deci o
 *      copie a bazei nu dă acces
 *   3. antetul Authorization: Basic — DOAR pentru scripturi (curl --netrc al
 *      lui Claude). Serverul nu-l cere niciodată (fără WWW-Authenticate), deci
 *      browserul nu mai deschide fereastra de parolă.
 *
 * Încercările greșite se numără pe IP: după 10 în 15 minute, IP-ul așteaptă.
 */

declare(strict_types=1);
require_once __DIR__ . '/_comun.php';

const CONT_TINE_ZILE    = 30;
const CONT_COOKIE_TINE  = 'autobot_tine';
const CONT_MAX_GRESELI  = 10;
const CONT_FEREASTRA_MS = 15 * 60 * 1000;
// hash-ul unei parole aleatoare, uitate: un nume inexistent costă cât unul existent
const CONT_HASH_FALS    = '$2y$10$qxAthhaKK3dyTJj4z3SCeeXf.oJEJEnmMqAqjtrLUA2FI77FXrhDW';

function cont_https(): bool {
    $h = $_SERVER['HTTPS'] ?? '';
    return ($h !== '' && $h !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

function cont_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? '?'), 0, 45); }

function cont_cookie(string $nume, string $valoare, int $expira): void {
    setcookie($nume, $valoare, ['expires' => $expira, 'path' => '/', 'secure' => cont_https(),
                                'httponly' => true, 'samesite' => 'Lax']);
}

function cont_sesiune(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('autobot');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => cont_https(),
                               'httponly' => true, 'samesite' => 'Lax']);
    ini_set('session.use_strict_mode', '1');
    session_start();
}

function cont_dupaId(int $id): ?array {
    $st = baza()->prepare("SELECT id, nume FROM c_utilizatori WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Cine e la tastatură, sau null. Închide sesiunea pentru scriere: cererile paralele nu se mai așteaptă una pe alta. */
function cont_utilizator(): ?array {
    static $gata = false, $u = null;
    if ($gata) return $u;
    $gata = true;

    cont_sesiune();
    if (!empty($_SESSION['uid'])) $u = cont_dupaId((int)$_SESSION['uid']);

    if ($u === null && ($c = $_COOKIE[CONT_COOKIE_TINE] ?? '') !== '' && str_contains($c, ':')) {
        [$sel, $val] = explode(':', $c, 2);
        $st = baza()->prepare("SELECT * FROM c_tine_minte WHERE selector = ? AND expira_la > ?");
        $st->execute([$sel, acum_ms()]);
        $t = $st->fetch();
        if ($t && hash_equals((string)$t['validator_hash'], hash('sha256', $val))) {
            $u = cont_dupaId((int)$t['utilizator_id']);
            if ($u) {
                session_regenerate_id(true);
                $_SESSION['uid'] = (int)$u['id'];
                // prelungit, nu rotit: la încărcarea paginii pleacă mai multe cereri deodată cu același cookie
                $expira = acum_ms() + CONT_TINE_ZILE * 86400000;
                baza()->prepare("UPDATE c_tine_minte SET expira_la = ?, folosit_la = ? WHERE id = ?")
                      ->execute([$expira, acum_ms(), $t['id']]);
                cont_cookie(CONT_COOKIE_TINE, $c, intdiv($expira, 1000));
            }
        } else {
            cont_cookie(CONT_COOKIE_TINE, '', 1);
        }
    }
    session_write_close();

    if ($u === null) {
        $nume = $_SERVER['PHP_AUTH_USER'] ?? null; $parola = $_SERVER['PHP_AUTH_PW'] ?? null;
        $antet = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($nume === null && stripos($antet, 'Basic ') === 0) {
            $d = base64_decode(substr($antet, 6), true);
            if ($d !== false && str_contains($d, ':')) [$nume, $parola] = explode(':', $d, 2);
        }
        if ($nume !== null) {
            $r = cont_verifica((string)$nume, (string)$parola);
            if (is_array($r)) $u = $r;
        }
    }
    return $u;
}

/**
 * Verifică numele și parola. Întoarce utilizatorul, 'gresit' sau 'blocat'.
 */
function cont_verifica(string $nume, string $parola): array|string {
    $pdo = baza(); $acum = acum_ms();
    $st = $pdo->prepare("SELECT COUNT(*) FROM c_incercari WHERE ip = ? AND moment > ?");
    $st->execute([cont_ip(), $acum - CONT_FEREASTRA_MS]);
    if ((int)$st->fetchColumn() >= CONT_MAX_GRESELI) return 'blocat';

    $st = $pdo->prepare("SELECT * FROM c_utilizatori WHERE nume = ?");
    $st->execute([strtolower(trim($nume))]);
    $u = $st->fetch() ?: null;
    $bun = password_verify($parola, $u['parola_hash'] ?? CONT_HASH_FALS) && $u !== null;
    if (!$bun) {
        $pdo->prepare("INSERT INTO c_incercari (ip, nume, moment) VALUES (?, ?, ?)")
            ->execute([cont_ip(), substr($nume, 0, 40), $acum]);
        if (random_int(1, 20) === 1) $pdo->prepare("DELETE FROM c_incercari WHERE moment < ?")->execute([$acum - 86400000]);
        return 'gresit';
    }
    if (password_needs_rehash($u['parola_hash'], PASSWORD_DEFAULT)) {
        $pdo->prepare("UPDATE c_utilizatori SET parola_hash = ? WHERE id = ?")
            ->execute([password_hash($parola, PASSWORD_DEFAULT), $u['id']]);
    }
    return ['id' => (int)$u['id'], 'nume' => $u['nume']];
}

/** După o parolă bună: sesiune nouă și, la cerere, cookie-ul de 30 de zile. */
function cont_intra(array $u, bool $tine): void {
    cont_sesiune();
    session_regenerate_id(true);
    $_SESSION['uid'] = $u['id'];
    session_write_close();
    $acum = acum_ms();
    baza()->prepare("UPDATE c_utilizatori SET ultima_intrare = ? WHERE id = ?")->execute([$acum, $u['id']]);
    if ($tine) {
        $sel = bin2hex(random_bytes(12)); $val = bin2hex(random_bytes(32));
        $expira = $acum + CONT_TINE_ZILE * 86400000;
        baza()->prepare("INSERT INTO c_tine_minte (utilizator_id, selector, validator_hash, creat_la, folosit_la, expira_la, agent)
                         VALUES (?, ?, ?, ?, ?, ?, ?)")
              ->execute([$u['id'], $sel, hash('sha256', $val), $acum, $acum, $expira,
                         substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
        cont_cookie(CONT_COOKIE_TINE, "$sel:$val", intdiv($expira, 1000));
    }
}

/** Selectorul cookie-ului „ține-mă minte” din cererea curentă, dacă există. */
function cont_selectorCurent(): ?string {
    $c = $_COOKIE[CONT_COOKIE_TINE] ?? '';
    return str_contains($c, ':') ? explode(':', $c, 2)[0] : null;
}

function cont_iesi(): void {
    if ($sel = cont_selectorCurent()) baza()->prepare("DELETE FROM c_tine_minte WHERE selector = ?")->execute([$sel]);
    cont_cookie(CONT_COOKIE_TINE, '', 1);
    cont_sesiune();
    $_SESSION = [];
    session_destroy();
    cont_cookie('autobot', '', 1);
}

/** Pentru API: utilizatorul sau 401 în JSON (pagina trimite atunci la /login.php). */
function cont_cereApi(): array {
    $u = cont_utilizator();
    if ($u === null) eroare('Trebuie să intri în cont.', 401);
    return $u;
}

/** Pentru pagini: utilizatorul sau trimitere la /login.php. */
function cont_cerePagina(): array {
    $u = cont_utilizator();
    if ($u === null) {
        header('Location: /login.php', true, 302);
        header('Cache-Control: no-store');
        exit;
    }
    return $u;
}

/** Un POST de pe alt site nu trece (pe lângă cookie-urile SameSite=Lax). */
function cont_acelasiSite(): bool {
    $o = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($o === '' || $o === 'null') return true;
    return parse_url($o, PHP_URL_HOST) === parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
}

function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** Pagina mică, centrată, a formularelor de cont (intrare, schimbarea parolei). */
function cont_afiseaza(string $titlu, string $corp): never {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="ro"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<meta name="robots" content="noindex, nofollow"><title>' . h($titlu) . ' — Autobot</title>'
       . '<link rel="icon" href="/favicon.svg" type="image/svg+xml">'
       . '<link rel="stylesheet" href="/bot.css"><link rel="stylesheet" href="/lucru.css"><link rel="stylesheet" href="/cont.css">'
       . '</head><body class="pagina-cont"><main class="cont-cutie m-card">'
       . '<div class="cont-marca">Autobot</div>' . $corp . '</main></body></html>';
    exit;
}
