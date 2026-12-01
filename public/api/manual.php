<?php
/**
 * API-ul băncii manuale (tabul „Lucru").
 *
 *   GET                                         -> soldurile, poziția, istoricul
 *   POST {parte:'buy'|'sell', mod:'procent'|'suma', valoare}
 *                                               -> execută ordinul la piață, întoarce starea nouă
 *
 * Prețul îl ia SERVERUL de la Binance, în clipa ordinului — nu cel trimis de
 * pagină, care poate fi vechi de câteva secunde. Cumpărare la ask, vânzare la
 * bid, comision pe parte ca la băncile automate.
 *
 * Nu atinge băncile A–G: ele au tabelele lor (`b_*`) și le scrie doar motorul.
 * Site-ul e sub parolă (HTTP Basic); antetul X-Autobot-Ordin oprește în plus
 * un formular de pe alt site să trimită ordine în numele browserului logat.
 */

declare(strict_types=1);
require __DIR__ . '/_comun.php';
require __DIR__ . '/_manual-calcul.php';

const M_BANCA   = 1;
const M_SIMBOL  = 'ZECUSDC';
const M_ISTORIC = 300;

/** Numerele merg în DECIMAL ca text: fără zgomot de virgulă mobilă în coloane de bani. */
function m_dec(float $x, int $z = 10): string { return sprintf("%.{$z}F", $x); }

function m_comision(): float { return (float)(config()['reguli']['comision_o_parte'] ?? 0.075); }

/** Starea întreagă, cum o desenează pagina. */
function m_stare(PDO $pdo): array {
    $b = $pdo->query("SELECT * FROM m_banci WHERE id = " . M_BANCA)->fetch();
    if (!$b) eroare('Banca manuală nu există încă — rulează migrația 2026-12-01-banca-manuala.sql.', 500);

    $st = $pdo->prepare("SELECT id, moment, parte, cantitate, pret, valoare, comision, usdc_dupa, zec_dupa, cerere
                         FROM m_tranzactii WHERE banca_id = ? ORDER BY moment, id");
    $st->execute([M_BANCA]);
    $toate = $st->fetchAll();
    $poz = m_pozitie($toate);

    $tr = [];
    foreach ($toate as $i => $t) {
        $tr[] = [
            'id'        => (int)$t['id'],
            'moment'    => (int)$t['moment'],
            'parte'     => $t['parte'],
            'cantitate' => (float)$t['cantitate'],
            'pret'      => (float)$t['pret'],
            'valoare'   => (float)$t['valoare'],
            'comision'  => (float)$t['comision'],
            'cerere'    => $t['cerere'],
            'rezultat'  => $poz['rezultate'][$i] ?? null,
        ];
    }
    $tr = array_slice(array_reverse($tr), 0, M_ISTORIC);   // cele mai noi întâi

    return [
        'ok'    => true,
        'banca' => [
            'nume'    => $b['nume'],
            'usdc'    => (float)$b['usdc'],
            'zec'     => (float)$b['zec'],
            'initial' => (float)$b['capital_initial'],
            'pornita' => (int)$b['pornita_la'],
        ],
        'pozitie' => [
            'cost'       => $poz['cost'],
            'pret_mediu' => $poz['pret_mediu'],
            'realizat'   => $poz['realizat'],
        ],
        'comision'    => m_comision(),
        'numar'       => count($toate),
        'tranzactii'  => $tr,
    ];
}

/** bid/ask de la Binance, acum. */
function m_carte(): array {
    $ch = curl_init('https://api.binance.com/api/v3/ticker/bookTicker?symbol=' . M_SIMBOL);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
                            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_SSL_VERIFYPEER => true]);
    $r   = curl_exec($ch);
    $cod = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $d = is_string($r) ? json_decode($r, true) : null;
    if ($cod !== 200 || !is_array($d) || !isset($d['bidPrice'], $d['askPrice'])) {
        eroare('Nu pot lua prețul de la Binance acum. Ordinul nu s-a executat — încearcă din nou.', 502);
    }
    return ['bid' => (float)$d['bidPrice'], 'ask' => (float)$d['askPrice']];
}

$metoda = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    $pdo = baza();

    if ($metoda === 'GET') {
        raspunde(m_stare($pdo));
    }

    if ($metoda !== 'POST') eroare('Metodă nepermisă.', 405);
    if (($_SERVER['HTTP_X_AUTOBOT_ORDIN'] ?? '') !== '1') eroare('Cerere respinsă.', 403);

    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) eroare('Cerere necitibilă.');
    $parte   = (string)($in['parte'] ?? '');
    $mod     = (string)($in['mod'] ?? '');
    $valoare = is_numeric($in['valoare'] ?? null) ? (float)$in['valoare'] : NAN;

    $carte = m_carte();               // înaintea tranzacției: nu ținem baza blocată pe rețea
    $f = m_comision() / 100;

    $pdo->beginTransaction();
    // Rândul băncii se blochează: două click-uri rapide nu pot cheltui același USDC de două ori.
    $blocare = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $b = $pdo->query("SELECT usdc, zec FROM m_banci WHERE id = " . M_BANCA . $blocare)->fetch();
    if (!$b) { $pdo->rollBack(); eroare('Banca manuală nu există încă — rulează migrația.', 500); }

    $o = m_ordin($parte, $mod, $valoare, (float)$b['usdc'], (float)$b['zec'],
                 $carte['bid'], $carte['ask'], $f);
    if (!$o['ok']) { $pdo->rollBack(); eroare($o['eroare']); }

    $acum = acum_ms();
    $pdo->prepare("INSERT INTO m_tranzactii
        (banca_id, moment, parte, cantitate, pret, valoare, comision, usdc_dupa, zec_dupa, bid, ask, cerere)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([M_BANCA, $acum, $o['parte'], m_dec($o['cantitate']), m_dec($o['pret'], 8),
                   m_dec($o['valoare']), m_dec($o['comision']), m_dec($o['usdc']), m_dec($o['zec']),
                   m_dec($carte['bid'], 8), m_dec($carte['ask'], 8), $o['cerere']]);
    $pdo->prepare("UPDATE m_banci SET usdc = ?, zec = ?, actualizat_la = ? WHERE id = ?")
        ->execute([m_dec($o['usdc']), m_dec($o['zec']), $acum, M_BANCA]);
    $pdo->commit();

    $s = m_stare($pdo);
    $s['executat'] = ['parte' => $o['parte'], 'cantitate' => $o['cantitate'], 'pret' => $o['pret'],
                      'valoare' => $o['valoare'], 'comision' => $o['comision']];
    raspunde($s);

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('autobot manual: ' . $e->getMessage());
    if ($e->getCode() === '42S02') {
        eroare('Tabelele băncii manuale lipsesc — rulează migrația 2026-12-01-banca-manuala.sql.', 500);
    }
    eroare('Eroare la baza de date. Ordinul nu s-a executat.', 500);
}
