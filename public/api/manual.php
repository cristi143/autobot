<?php
/**
 * API-ul băncilor manuale: 4 = CR (Cristi), 10.000 USDC din 02.12.2026;
 * 6 = AD (contul `ad`), 10.000 USDC din 05.12.2026.
 * Arhivă, doar de citit: 1 = proba din 01.12, 2 și 3 = întrecerea de 1000 USDC,
 * 5 = CL (Claude), închisă pe 07.12.2026 la 9.341,74 USDC, fără poziție.
 *
 *   GET  ?banca=N                       -> soldurile, poziția, TP/SL, ordinul activ, istoricul,
 *                                          plus scorul ambelor bănci (`intrecere`)
 *   POST {banca, actiune:'piata',      parte:'buy'|'sell', mod:'procent'|'suma', valoare, nota?}
 *   POST {banca, actiune:'tpsl',       tp:pret|null, sl:pret|null, trail_pct:%|null, trail_activare:pret|null,
 *                                       trail_auto?:bool}
 *        (o cheie lipsă = șters, ca la TP/SL; trail_auto = executorul ține distanța la cea sugerată)
 *   POST {banca, actiune:'cumpara_la', pret, mod, valoare, tp?, sl?, trail_pct?, trail_activare?, nota?}
 *   POST {banca, actiune:'anuleaza'}   -> retrage cumpărarea la preț
 *   POST {banca, actiune:'auto', activ:bool, procent, tp_pct?, sl_pct?, trail_pct?, ore?, stag_h?, stag_x?}
 *                                      -> intrarea automată (27.12.2026, tabela m_auto): regula băncilor I–N
 *                                          pe combinația din M_AUTO_*; o execută motor/manual.php
 *   POST {banca, actiune:'reset'}      -> banca o ia de la zero: M_RESET_CAPITAL USDC, 0 ZEC,
 *                                          tranzacțiile și ordinele ei ȘTERSE, data pornirii = acum
 *                                          (doar CR și AD, M_RESETABILE; ireversibil)
 *
 * Ordinele „la piață” le execută API-ul pe loc, la prețul luat de server de la
 * Binance (ask la cumpărare, bid la vânzare). TP, SL, trailing-ul și cumpărarea la preț doar se
 * ÎNREGISTREAZĂ aici; le execută `motor/manual.php`, din cron, la fiecare minut.
 *
 * Fiecare bancă are un singur stăpân: banca 4 se scrie doar din contul `cristi`,
 * 5 doar din contul `claude`, 6 doar din contul `ad` (conturile site-ului, api/_cont.php). Arhiva nu se
 * mai scrie deloc. Citirea cere doar un cont oarecare.
 * Antetul X-Autobot-Ordin oprește formularele de pe alte site-uri.
 */

declare(strict_types=1);
require __DIR__ . '/_cont.php';
$m_cont = cont_cereApi();

/* Calculele stau lângă executor, ca amândoi să folosească aceeași copie. După
   deploy, motorul e în /home/marcelpa/autobot-motor/; în repo, e alături. */
$caleCalcul = '/home/marcelpa/autobot-motor/manual-calcul.php';
if (!is_readable($caleCalcul)) $caleCalcul = __DIR__ . '/../../motor/manual-calcul.php';
if (!is_readable($caleCalcul)) eroare('Calculele băncii manuale lipsesc de pe server — a rulat deploy-ul motorului?', 500);
require $caleCalcul;

const M_SIMBOL    = 'ZECUSDC';
const M_ISTORIC   = 300;
const M_INTRECERE = [4, 5];
const M_STAPAN    = [1 => 'claude', 2 => 'cristi', 3 => 'claude', 4 => 'cristi', 5 => 'claude', 6 => 'ad'];
const M_ARHIVA    = [1, 2, 3, 5];
const M_RESETABILE = [4, 6];
const M_RESET_CAPITAL = 10000;

function m_dec(float $x, int $z = 10): string { return sprintf("%.{$z}F", $x); }
function m_decN(?float $x, int $z = 8): ?string { return $x === null ? null : m_dec($x, $z); }
function m_fl($x): ?float { return $x === null ? null : (float)$x; }
function m_comision(): float { return (float)(config()['reguli']['comision_o_parte'] ?? 0.075); }

/** Numele contului din care vine cererea. */
function m_utilizator(): string { return $GLOBALS['m_cont']['nume']; }

function m_poateScrie(int $banca): bool {
    return !in_array($banca, M_ARHIVA, true) && M_STAPAN[$banca] === strtolower(m_utilizator());
}

function m_banca(): int {
    $b = (int)($_GET['banca'] ?? 0);
    if ($b === 0) {
        $in = $GLOBALS['m_in'] ?? null;
        $b = (int)($in['banca'] ?? 4);
    }
    if (!isset(M_STAPAN[$b])) eroare('Bancă necunoscută.');
    return $b;
}

/** Starea unei bănci, cum o desenează pagina. */
function m_stare(PDO $pdo, int $banca): array {
    $st = $pdo->prepare("SELECT * FROM m_banci WHERE id = ?");
    $st->execute([$banca]);
    $b = $st->fetch();
    if (!$b) eroare('Banca nu există încă — rulează migrația 2026-12-02-banci-10000.sql.', 500);

    $st = $pdo->prepare("SELECT id, moment, parte, sursa, cantitate, pret, valoare, comision, cerere, nota
                         FROM m_tranzactii WHERE banca_id = ? ORDER BY id");   // ordinea în care s-au aplicat soldurilor
    $st->execute([$banca]);
    $toate = $st->fetchAll();
    $poz = m_pozitie($toate);
    $tr = [];
    foreach ($toate as $i => $t) {
        $tr[] = ['id' => (int)$t['id'], 'moment' => (int)$t['moment'], 'parte' => $t['parte'],
                 'sursa' => $t['sursa'], 'cantitate' => (float)$t['cantitate'], 'pret' => (float)$t['pret'],
                 'valoare' => (float)$t['valoare'], 'comision' => (float)$t['comision'],
                 'cerere' => $t['cerere'], 'nota' => $t['nota'], 'rezultat' => $poz['rezultate'][$i] ?? null];
    }

    $st = $pdo->prepare("SELECT * FROM m_ordine WHERE banca_id = ? ORDER BY id DESC LIMIT 20");
    $st->execute([$banca]);
    $activ = null; $inchise = [];
    foreach ($st as $o) {
        $x = ['id' => (int)$o['id'], 'stare' => $o['stare'], 'tip' => $o['tip'], 'pret' => (float)$o['pret'],
              'mod' => $o['mod_suma'], 'valoare' => (float)$o['valoare'], 'tp' => m_fl($o['tp']), 'sl' => m_fl($o['sl']),
              'trail_pct' => m_fl($o['trail_pct']), 'trail_activare' => m_fl($o['trail_activare']),
              'nota' => $o['nota'], 'creat' => (int)$o['creat_la'],
              'incheiat' => $o['incheiat_la'] === null ? null : (int)$o['incheiat_la'], 'motiv' => $o['motiv']];
        if ($o['stare'] === 'activ' && !$activ) $activ = $x; else $inchise[] = $x;
    }

    $intrecere = [];
    foreach ($pdo->query("SELECT id, nume, usdc, zec, capital_initial, pornita_la FROM m_banci
                          WHERE id IN (" . implode(',', M_INTRECERE) . ") ORDER BY id") as $r) {
        $intrecere[] = ['id' => (int)$r['id'], 'nume' => $r['nume'], 'usdc' => (float)$r['usdc'],
                        'zec' => (float)$r['zec'], 'initial' => (float)$r['capital_initial'],
                        'pornita' => (int)$r['pornita_la']];
    }

    return [
        'ok'    => true,
        'auto'  => m_autoStare($pdo, $banca),
        'banca' => [
            'id' => (int)$b['id'], 'nume' => $b['nume'],
            'usdc' => (float)$b['usdc'], 'zec' => (float)$b['zec'],
            'initial' => (float)$b['capital_initial'], 'pornita' => (int)$b['pornita_la'],
            'tp' => m_fl($b['tp']), 'sl' => m_fl($b['sl']),
            'trail' => $b['trail_pct'] === null ? null : [
                'pct' => (float)$b['trail_pct'], 'activare' => m_fl($b['trail_activare']),
                'varf' => m_fl($b['trail_varf']), 'auto' => !empty($b['trail_auto']),
                'prag' => m_trailStop(['pct' => (float)$b['trail_pct'], 'varf' => m_fl($b['trail_varf'])])],
            'verificat_pana' => $b['verificat_pana'] === null ? null : (int)$b['verificat_pana'],
        ],
        'pozitie'     => ['cost' => $poz['cost'], 'pret_mediu' => $poz['pret_mediu'], 'realizat' => $poz['realizat']],
        'ordin'       => $activ,
        'ordine_inchise' => array_slice($inchise, 0, 10),
        'comision'    => m_comision(),
        'numar'       => count($toate),
        'tranzactii'  => array_slice(array_reverse($tr), 0, M_ISTORIC),
        'intrecere'   => $intrecere,
        'utilizator'  => m_utilizator(),
        'poate_scrie' => m_poateScrie($banca),
        'acum'        => acum_ms(),
    ];
}

/** Intrarea automată a băncii, cum o desenează pagina; null = migrația nerulată. */
function m_autoStare(PDO $pdo, int $banca): ?array {
    try {
        $st = $pdo->prepare("SELECT * FROM m_auto WHERE banca_id = ?");
        $st->execute([$banca]);
        $a = $st->fetch() ?: null;
    } catch (PDOException $e) { return null; }
    return [
        'regula' => ['armare' => x_hhmm(M_AUTO_ARMARE), 'fereastra' => M_AUTO_FEREASTRA, 'astept' => X_ASTEPT,
                     'y' => X_Y, 'x' => X_X, 'atr_n' => X_ATR_N, 'text' => m_autoCombinatie()],
        'activ' => $a !== null && (int)$a['activ'] === 1,
        'procent' => $a === null ? null : (float)$a['procent'],
        'tp_pct' => $a === null ? null : m_fl($a['tp_pct']), 'sl_pct' => $a === null ? null : m_fl($a['sl_pct']),
        'trail_pct' => $a === null ? null : m_fl($a['trail_pct']),
        'ore' => $a === null ? null : m_fl($a['ore']), 'stag_h' => $a === null ? null : m_fl($a['stag_h']),
        'stag_x' => $a === null ? null : m_fl($a['stag_x']),
        'poz' => $a === null || $a['poz'] === null ? null : json_decode($a['poz'], true),
        'de_la' => $a === null ? null : (int)$a['de_la'],
        'armat' => $a === null || $a['armat'] === null ? null : json_decode($a['armat'], true),
        'ultima' => $a === null || $a['ultima'] === null ? null : json_decode($a['ultima'], true),
        'urmatoarea' => m_autoUrmatoarea(acum_ms()),
    ];
}

/** Următoarea armare (ms UTC), de acum încolo. */
function m_autoUrmatoarea(int $acum): int {
    $zi = x_ziUtc($acum);
    for ($i = 0; $i < 3; $i++) {
        $t0 = x_momentArmare($zi + $i * X_ZI_MS, M_AUTO_ARMARE);
        if ($t0 > $acum) return $t0;
    }
    return $t0;
}

/** bid/ask de la Binance, acum. */
function m_carte(): array {
    $ch = curl_init('https://api.binance.com/api/v3/ticker/bookTicker?symbol=' . M_SIMBOL);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
                            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_SSL_VERIFYPEER => true]);
    $r = curl_exec($ch);
    $cod = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $d = is_string($r) ? json_decode($r, true) : null;
    if ($cod !== 200 || !is_array($d) || !isset($d['bidPrice'], $d['askPrice'])) {
        eroare('Nu pot lua prețul de la Binance acum. Nimic nu s-a schimbat — încearcă din nou.', 502);
    }
    return ['bid' => (float)$d['bidPrice'], 'ask' => (float)$d['askPrice']];
}

/** Un preț opțional din cerere: lipsă / gol / null = null; altfel număr pozitiv. */
function m_pretOptional(array $in, string $k): ?float {
    if (!array_key_exists($k, $in) || $in[$k] === null || $in[$k] === '') return null;
    if (!is_numeric($in[$k]) || (float)$in[$k] <= 0) eroare('Preț greșit la ' . strtoupper($k) . '.');
    return (float)$in[$k];
}

/** Distanța trailing-ului, în %: lipsă / gol / null = fără trailing. */
function m_procentOptional(array $in, string $k): ?float {
    if (!array_key_exists($k, $in) || $in[$k] === null || $in[$k] === '') return null;
    if (!is_numeric($in[$k])) eroare('Distanța trailing-ului trebuie să fie un număr (%).');
    return (float)$in[$k];
}

function m_trailText(float $pct, ?float $activare): string {
    return 'trailing ' . m_procentText($pct) . ($activare !== null ? ' de la ' . m_nr($activare) : '');
}

function m_nota(array $in): ?string {
    $n = trim((string)($in['nota'] ?? ''));
    return $n === '' ? null : mb_substr($n, 0, 500);
}

$metoda = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    $pdo = baza();

    if ($metoda === 'GET') raspunde(m_stare($pdo, m_banca()));

    if ($metoda !== 'POST') eroare('Metodă nepermisă.', 405);
    if (($_SERVER['HTTP_X_AUTOBOT_ORDIN'] ?? '') !== '1') eroare('Cerere respinsă.', 403);
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) eroare('Cerere necitibilă.');
    $GLOBALS['m_in'] = $in;
    $banca = m_banca();
    if (in_array($banca, M_ARHIVA, true)) eroare('Banca asta e în arhivă: se poate doar citi.', 403);
    if (!m_poateScrie($banca)) eroare('Banca asta nu e a ta: o vezi, dar nu o poți schimba.', 403);

    $actiune = (string)($in['actiune'] ?? 'piata');
    if (!in_array($actiune, ['piata', 'tpsl', 'cumpara_la', 'anuleaza', 'reset', 'auto'], true)) eroare('Acțiune necunoscută.');
    if ($actiune === 'reset' && !in_array($banca, M_RESETABILE, true)) eroare('Banca asta nu se poate reseta.', 403);

    $carte = in_array($actiune, ['anuleaza', 'reset', 'auto'], true) ? null : m_carte();   // înaintea blocării: nu ținem baza pe rețea
    $f = m_comision() / 100;
    $acum = acum_ms();
    $mesaj = null;

    $pdo->beginTransaction();
    // Rândul băncii se blochează: două click-uri rapide, sau un click și executorul din
    // cron, nu pot folosi același sold de două ori.
    $blocare = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $st = $pdo->prepare("SELECT usdc, zec, tp, sl, trail_pct, trail_activare, trail_varf FROM m_banci WHERE id = ?" . $blocare);
    $st->execute([$banca]);
    $b = $st->fetch();
    if (!$b) { $pdo->rollBack(); eroare('Banca nu există încă — rulează migrația.', 500); }
    $usdc = (float)$b['usdc']; $zec = (float)$b['zec'];
    $nu = function (string $m) use ($pdo): never { $pdo->rollBack(); eroare($m); };

    if ($actiune === 'piata') {
        $valoare = is_numeric($in['valoare'] ?? null) ? (float)$in['valoare'] : NAN;
        $o = m_ordin((string)($in['parte'] ?? ''), (string)($in['mod'] ?? ''), $valoare, $usdc, $zec,
                     $carte['bid'], $carte['ask'], $f);
        if (!$o['ok']) $nu($o['eroare']);
        $pdo->prepare("INSERT INTO m_tranzactii
            (banca_id, moment, parte, sursa, cantitate, pret, valoare, comision, usdc_dupa, zec_dupa, bid, ask, cerere, nota)
            VALUES (?, ?, ?, 'manual', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$banca, $acum, $o['parte'], m_dec($o['cantitate']), m_dec($o['pret'], 8),
                       m_dec($o['valoare']), m_dec($o['comision']), m_dec($o['usdc']), m_dec($o['zec']),
                       m_dec($carte['bid'], 8), m_dec($carte['ask'], 8), $o['cerere'], m_nota($in)]);
        // fără ZEC nu mai e poziție: TP și SL nu mai au ce păzi
        $golit = $o['zec'] <= 0;
        $pdo->prepare("UPDATE m_banci SET usdc = ?, zec = ?, actualizat_la = ?"
                      . ($golit ? ", tp = NULL, sl = NULL, trail_pct = NULL, trail_activare = NULL, trail_varf = NULL, trail_auto = 0, tpsl_de_la = NULL" : "")
                      . " WHERE id = ?")
            ->execute([m_dec($o['usdc']), m_dec($o['zec']), $acum, $banca]);
        $mesaj = ($o['parte'] === 'buy' ? 'Cumpărat ' : 'Vândut ') . number_format($o['cantitate'], 4, ',', '.')
               . ' ZEC la ' . m_nr($o['pret']) . ' · comision ' . m_nr($o['comision']) . ' USDC'
               . ($golit && ($b['tp'] !== null || $b['sl'] !== null || $b['trail_pct'] !== null) ? ' · TP/SL/trailing șterse, poziția e închisă' : '');
    }

    if ($actiune === 'tpsl') {
        $tp = m_pretOptional($in, 'tp'); $sl = m_pretOptional($in, 'sl');
        $tpc = m_procentOptional($in, 'trail_pct'); $tac = m_pretOptional($in, 'trail_activare');
        if (($tp !== null || $sl !== null || $tpc !== null) && !($zec > 0)) $nu('Nu ai ZEC: TP, SL și trailing-ul se pun pe o poziție deschisă.');
        if ($e = m_verificaTrail($tpc, $tac)) $nu($e);
        // Trailing: cu aceeași activare, vârful de până acum rămâne (doar distanța se
        // schimbă); altfel pornește de la prețul de vânzare de acum.
        $trail = null; $trailNou = false;
        if ($tpc !== null) {
            $vechi = $b['trail_pct'] !== null ? ['pct' => (float)$b['trail_pct'], 'activare' => m_fl($b['trail_activare']),
                                                 'varf' => m_fl($b['trail_varf'])] : null;
            $aceeasiActivare = $vechi !== null && (($vechi['activare'] === null && $tac === null)
                               || ($vechi['activare'] !== null && $tac !== null && abs($vechi['activare'] - $tac) < 1e-9));
            $trail = $aceeasiActivare ? ['pct' => $tpc, 'activare' => $tac, 'varf' => $vechi['varf']]
                                      : m_trailPornit($tpc, $tac, $carte['bid']);
            $trailNou = !$aceeasiActivare || abs($vechi['pct'] - $tpc) > 1e-9;
            $prag = m_trailStop($trail);
            if ($trailNou && $prag !== null && $prag >= $carte['bid']) {
                $nu('Trailing-ul ar avea pragul la ' . m_nr($prag) . ', peste prețul de acum (' . m_nr($carte['bid']) . '): s-ar vinde imediat.');
            }
        }
        // un prag neschimbat nu se reverifică: poate prețul a trecut între timp aproape de el
        $tpNou = $tp !== null && ($b['tp'] === null || abs($tp - (float)$b['tp']) > 1e-9) ? $tp : null;
        $slNou = $sl !== null && ($b['sl'] === null || abs($sl - (float)$b['sl']) > 1e-9) ? $sl : null;
        if ($e = m_verificaTpSl($tpNou, $slNou, $carte['bid'])) $nu($e);
        if ($tp !== null && $sl !== null && $sl >= $tp) $nu('Stop loss trebuie să fie sub take profit.');
        $nimic = $tp === null && $sl === null && $trail === null;
        $auto = $trail !== null && !empty($in['trail_auto']);
        $pdo->prepare("UPDATE m_banci SET tp = ?, sl = ?, trail_pct = ?, trail_activare = ?, trail_varf = ?, trail_auto = ?,
                       tpsl_de_la = ?, actualizat_la = ? WHERE id = ?")
            ->execute([m_decN($tp), m_decN($sl), $trail === null ? null : m_dec($trail['pct'], 3),
                       m_decN($trail['activare'] ?? null), m_decN($trail['varf'] ?? null), $auto ? 1 : 0,
                       $nimic ? null : $acum, $acum, $banca]);
        $mesaj = $nimic ? 'TP, SL și trailing șterse.'
               : 'Salvat: ' . ($tp !== null ? 'TP ' . m_nr($tp) : 'fără TP') . ' · ' . ($sl !== null ? 'SL ' . m_nr($sl) : 'fără SL')
                 . ' · ' . ($trail !== null ? m_trailText($trail['pct'], $trail['activare']) . ($auto ? ' (auto-update)' : '') : 'fără trailing') . '.';
    }

    if ($actiune === 'cumpara_la') {
        $pret = m_pretOptional($in, 'pret');
        if ($pret === null) $nu('Scrie prețul la care vrei să cumperi.');
        $mod = (string)($in['mod'] ?? '');
        $valoare = is_numeric($in['valoare'] ?? null) ? (float)$in['valoare'] : NAN;
        // aceleași reguli ca la o cumpărare acum, cu soldul de acum; la declanșare se refac
        $proba = m_ordin('buy', $mod, $valoare, $usdc, $zec, $pret, $pret, $f);
        if (!$proba['ok']) $nu($proba['eroare']);
        $tp = m_pretOptional($in, 'tp'); $sl = m_pretOptional($in, 'sl');
        if ($e = m_verificaAtasate($tp, $sl, $pret)) $nu($e);
        $tpc = m_procentOptional($in, 'trail_pct'); $tac = m_pretOptional($in, 'trail_activare');
        if ($e = m_verificaTrail($tpc, $tac)) $nu($e);
        $tip = m_tipCumparare($pret, $carte['ask']);
        $pdo->prepare("UPDATE m_ordine SET stare = 'anulat', incheiat_la = ?, motiv = 'înlocuit cu un ordin nou'
                       WHERE banca_id = ? AND stare = 'activ'")->execute([$acum, $banca]);
        $pdo->prepare("INSERT INTO m_ordine (banca_id, stare, tip, pret, mod_suma, valoare, tp, sl, trail_pct, trail_activare, nota, creat_la)
                       VALUES (?, 'activ', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$banca, $tip, m_dec($pret, 8), $mod, m_dec($valoare), m_decN($tp), m_decN($sl),
                       $tpc === null ? null : m_dec($tpc, 3), m_decN($tac), m_nota($in), $acum]);
        $mesaj = 'Ordin plasat: cumpără ' . ($mod === 'procent' ? m_procentText($valoare) . ' din USDC' : m_nr($valoare) . ' USDC')
               . ($tip === 'limita' ? ' dacă prețul scade la ' : ' dacă prețul urcă la ') . m_nr($pret)
               . ($tpc !== null ? ', cu ' . m_trailText($tpc, $tac) : '') . '.';
    }

    if ($actiune === 'anuleaza') {
        $st = $pdo->prepare("UPDATE m_ordine SET stare = 'anulat', incheiat_la = ?, motiv = 'anulat din pagină'
                             WHERE banca_id = ? AND stare = 'activ'");
        $st->execute([$acum, $banca]);
        $mesaj = $st->rowCount() ? 'Ordinul de cumpărare a fost anulat.' : 'Nu era niciun ordin activ.';
    }

    if ($actiune === 'auto') {
        $activ = !empty($in['activ']);
        $procent = is_numeric($in['procent'] ?? null) ? (float)$in['procent'] : NAN;
        $num = function (string $k, string $ce) use ($in, $nu): ?float {
            if (!array_key_exists($k, $in) || $in[$k] === null || $in[$k] === '') return null;
            if (!is_numeric($in[$k])) $nu("$ce trebuie să fie un număr (%).");
            return (float)$in[$k];
        };
        $tpp = $num('tp_pct', 'Take profit'); $slp = $num('sl_pct', 'Stop loss'); $trp = $num('trail_pct', 'Trailing-ul');
        $ore = $num('ore', 'Limita de timp'); $sth = $num('stag_h', '«Nu merge»'); $stx = $num('stag_x', 'Pragul «nu merge»');
        if ($sth !== null && $stx === null) $stx = 0.0;
        if ($e = m_verificaAuto(is_nan($procent) ? 0.0 : $procent, $tpp, $slp, $trp, $ore, $sth, $stx)) $nu($e);
        $st = $pdo->prepare("SELECT activ, de_la, armat FROM m_auto WHERE banca_id = ?");
        $st->execute([$banca]);
        $vechi = $st->fetch() ?: null;
        $eraActiv = $vechi !== null && (int)$vechi['activ'] === 1;
        // pornită acum: armările de acum încolo; oprită: armarea în curs se retrage
        $deLa = $activ && !$eraActiv ? $acum : ($vechi === null ? $acum : (int)$vechi['de_la']);
        $armat = $activ && $eraActiv ? $vechi['armat'] : null;
        // poziția deschisă (`poz`) își păstrează ieșirile de la intrare, oricum s-ar schimba setările
        if ($vechi === null) {
            $pdo->prepare("INSERT INTO m_auto (banca_id, activ, procent, tp_pct, sl_pct, trail_pct, ore, stag_h, stag_x, de_la, armat, actualizat_la)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$banca, $activ ? 1 : 0, m_dec($procent, 2), m_decN($tpp, 3), m_decN($slp, 3), m_decN($trp, 3),
                           m_decN($ore, 2), m_decN($sth, 2), m_decN($stx, 3), $deLa, $armat, $acum]);
        } else {
            $pdo->prepare("UPDATE m_auto SET activ = ?, procent = ?, tp_pct = ?, sl_pct = ?, trail_pct = ?, ore = ?, stag_h = ?, stag_x = ?,
                           de_la = ?, armat = ?, actualizat_la = ? WHERE banca_id = ?")
                ->execute([$activ ? 1 : 0, m_dec($procent, 2), m_decN($tpp, 3), m_decN($slp, 3), m_decN($trp, 3),
                           m_decN($ore, 2), m_decN($sth, 2), m_decN($stx, 3), $deLa, $armat, $acum, $banca]);
        }
        $iesiri = [];
        if ($ore !== null) $iesiri[] = 'vinde după ' . m_scurt($ore) . ' h';
        if ($sth !== null) $iesiri[] = 'nu merge la ' . m_scurt($sth) . ' h (+' . m_scurt($stx) . ' ATR)';
        if ($tpp !== null) $iesiri[] = 'TP +' . m_procentText($tpp);
        if ($slp !== null) $iesiri[] = 'SL −' . m_procentText($slp);
        if ($trp !== null) $iesiri[] = 'trailing ' . m_procentText($trp);
        $mesaj = $activ
            ? 'Intrarea automată e pornită: ' . m_autoCombinatie() . ', ' . m_procentText($procent) . ' din USDC · '
              . ($iesiri ? implode(' · ', $iesiri) . '.' : 'fără ieșire automată: poziția rămâne până o vinzi tu.')
            : 'Intrarea automată e oprită.' . ($eraActiv && $vechi['armat'] !== null ? ' Armarea de azi a fost retrasă.' : '');
    }

    if ($actiune === 'reset') {
        // Rândul băncii e deja blocat mai sus, deci executorul din cron nu poate lucra pe
        // jumătate peste ștergere. `verificat_pana` = acum: minutele de dinainte nu se mai judecă.
        $pdo->prepare("DELETE FROM m_ordine WHERE banca_id = ?")->execute([$banca]);
        $pdo->prepare("DELETE FROM m_tranzactii WHERE banca_id = ?")->execute([$banca]);
        $pdo->prepare("UPDATE m_banci SET usdc = ?, zec = 0, capital_initial = ?, pornita_la = ?, actualizat_la = ?,
                       verificat_pana = ?, tp = NULL, sl = NULL, trail_pct = NULL, trail_activare = NULL,
                       trail_varf = NULL, trail_auto = 0, tpsl_de_la = NULL WHERE id = ?")
            ->execute([m_dec(M_RESET_CAPITAL), m_dec(M_RESET_CAPITAL), $acum, $acum, $acum, $banca]);
        try {      // armarea de dinainte nu mai are ce căuta în banca nouă; setările rămân
            $pdo->prepare("UPDATE m_auto SET armat = NULL, poz = NULL, ultima = NULL, de_la = ? WHERE banca_id = ?")
                ->execute([$acum, $banca]);
        } catch (PDOException $e) { if ($e->getCode() !== '42S02') throw $e; }
        $mesaj = 'Banca a pornit de la zero: ' . m_nr(M_RESET_CAPITAL) . ' USDC, nicio tranzacție.';
    }

    $pdo->commit();
    $s = m_stare($pdo, $banca);
    $s['mesaj'] = $mesaj;
    raspunde($s);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('autobot manual: ' . $e->getMessage());
    if ($e->getCode() === '42S02' || $e->getCode() === '42S22') {
        eroare('Tabelele băncilor manuale nu sunt la zi — rulează migrația 2026-12-02-trailing.sql.', 500);
    }
    eroare('Eroare la baza de date. Nimic nu s-a schimbat.', 500);
}
