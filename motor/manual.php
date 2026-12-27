<?php
/**
 * Executorul băncilor manuale — rulează din cron, la fiecare minut.
 *
 * Execută ce au cerut oamenii (Cristi) și Claude din pagină / API:
 * take profit, stop loss, trailing și cumpărarea la preț. Nu ia nicio decizie proprie.
 * Din 27.12.2026, și INTRAREA AUTOMATĂ, dacă stăpânul băncii a pornit-o din pagină (tabela m_auto):
 * regula băncilor I–N pe o singură combinație (m_autoMinut, manual-calcul.php); la cumpărare pune
 * recomandarea (SL, trailing-ul sugerat cu pornirea lui) și bifează auto-update, ca butonul din pagină.
 * Singura potrivire automată e cea cerută din pagină: trailing-ul cu „auto-update” ia
 * distanța sugerată (2,5 × cât se mișcă ZEC pe oră), fără să vândă vreodată din cauza ei.
 *
 * O RULARE:
 *   1. pentru fiecare bancă, de la ultimul minut verificat (`verificat_pana`)
 *   2. aduce lumânările de 1 minut ÎNCHISE ale ZECUSDC de la Binance
 *   3. le trece prin m_pasMinut (manual-calcul.php), minut cu minut, în ordine
 *   4. scrie tranzacțiile, ordinele încheiate și soldurile, într-o tranzacție de bază
 *
 * Un minut prins între două rulări nu se pierde: se judecă după fapt, pe high/low-ul
 * lui. Un ordin se judecă doar pe minutele care încep DUPĂ ce a fost pus.
 *
 *     /opt/cpanel/ea-php83/root/usr/bin/php /home/marcelpa/autobot-motor/manual.php
 *
 * Probă locală: AUTOBOT_CONFIG=... (cu db.dsn sqlite:...) și, opțional,
 * AUTOBOT_LUMANARI=fisier.json în loc de Binance.
 */

declare(strict_types=1);
date_default_timezone_set('UTC');
require __DIR__ . '/manual-calcul.php';

const MIN_MS   = 60000;
const SIMBOL   = 'ZECUSDC';
const MAX_MIN  = 1000;            // maximul Binance pe o cerere; restul la rularea următoare

function spune(string $t): void { if (PHP_SAPI === 'cli') echo $t, "\n"; }
function dec(float $x, int $z = 10): string { return sprintf("%.{$z}F", $x); }
function decN(?float $x, int $z = 8): ?string { return $x === null ? null : dec($x, $z); }
function sus(int $ms): int { return intdiv($ms + MIN_MS - 1, MIN_MS) * MIN_MS; }   // începutul primului minut întreg de după

$caleConfig = getenv('AUTOBOT_CONFIG') ?: '/home/marcelpa/autobot-config.php';
if (!is_readable($caleConfig)) { fwrite(STDERR, "Configurarea lipsește: $caleConfig\n"); exit(1); }
$config = require $caleConfig;
$f = (float)($config['reguli']['comision_o_parte'] ?? 0.075) / 100.0;

$d = $config['db'];
$pdo = new PDO($d['dsn'] ?? "mysql:host={$d['gazda']};dbname={$d['nume']};charset=utf8mb4",
               $d['user'] ?? null, $d['parola'] ?? null,
               [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$eMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
if ($eMysql) {
    $pdo->exec("SET time_zone = '+00:00'");
    // două rulări suprapuse ar putea executa același minut de două ori
    if ((int)$pdo->query("SELECT GET_LOCK('autobot_manual', 0)")->fetchColumn() !== 1) { spune('ocupat'); exit(0); }
}

$acum = (int)(microtime(true) * 1000);

/* ---- lumânările de 1 minut închise, de la cel mai vechi minut neverificat ---- */
$banci = $pdo->query("SELECT id, verificat_pana FROM m_banci ORDER BY id")->fetchAll();
if (!$banci) exit(0);
$ultimInchis = intdiv($acum, MIN_MS) * MIN_MS - MIN_MS;          // deschiderea ultimului minut închis
$deLa = PHP_INT_MAX;
foreach ($banci as $b) {
    $v = $b['verificat_pana'] === null ? $ultimInchis : (int)$b['verificat_pana'];
    $deLa = min($deLa, $v + MIN_MS);
}

$lum = [];
if ($deLa <= $ultimInchis) {
    if ($fis = getenv('AUTOBOT_LUMANARI')) {
        $k = json_decode((string)file_get_contents($fis), true);
    } else {
        $ch = curl_init('https://api.binance.com/api/v3/klines?symbol=' . SIMBOL . '&interval=1m&startTime=' . $deLa
                        . '&endTime=' . ($ultimInchis + MIN_MS - 1) . '&limit=' . MAX_MIN);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true]);
        $r = curl_exec($ch); $cod = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $k = $cod === 200 ? json_decode((string)$r, true) : null;
        if (!is_array($k)) { fwrite(STDERR, "Binance: HTTP $cod\n"); exit(1); }
    }
    foreach ($k as $x) {
        $t = (int)$x[0];
        if ($t < $deLa || $t > $ultimInchis) continue;
        $lum[] = ['t' => $t, 'o' => (float)$x[1], 'h' => (float)$x[2], 'l' => (float)$x[3], 'c' => (float)$x[4]];
    }
}

/* ---- lumânările de 1h (ultimele 26, ultima încă deschisă), cerute o dată, doar dacă e nevoie ---- */
function ore1h(): ?array {
    static $k = false;
    if ($k !== false) return $k;
    if ($fis = getenv('AUTOBOT_ORE')) {
        $k = json_decode((string)file_get_contents($fis), true);
    } else {
        $ch = curl_init('https://api.binance.com/api/v3/klines?symbol=' . SIMBOL . '&interval=1h&limit=26');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true]);
        $r = curl_exec($ch); $cod = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $k = $cod === 200 ? json_decode((string)$r, true) : null;
    }
    if (!is_array($k)) { fwrite(STDERR, "Binance 1h: fără date\n"); $k = null; }
    return $k;
}

/* ---- mișcarea pe oră și minimul pe 24 h, pentru recomandarea intrării automate ---- */
$miscareLa = function (int $t): ?array {
    // probă locală: AUTOBOT_ORE_DIN = minutele (JSON de klines) din care se fac lumânările de 1h de până la $t
    if ($fis = getenv('AUTOBOT_ORE_DIN')) {
        static $min = null;
        if ($min === null) { $min = json_decode((string)file_get_contents($fis), true); }
        $ore = [];
        foreach ($min as $x) {
            $tm = (int)$x[0];
            if ($tm > $t) break;
            if ($tm < $t - 27 * 3600000) continue;
            $h = intdiv($tm, 3600000);
            if (!isset($ore[$h])) $ore[$h] = ['h' => (float)$x[2], 'l' => (float)$x[3], 'c' => (float)$x[4]];
            else { $ore[$h]['h'] = max($ore[$h]['h'], (float)$x[2]); $ore[$h]['l'] = min($ore[$h]['l'], (float)$x[3]); $ore[$h]['c'] = (float)$x[4]; }
        }
        return m_miscareSiMinim(array_slice(array_values($ore), -26));
    }
    $k = ore1h();
    return $k === null ? null : m_miscareSiMinim(array_map(fn($x) => ['h' => (float)$x[2], 'l' => (float)$x[3], 'c' => (float)$x[4]], $k));
};

/* ---- trailing-ul sugerat, cerut doar dacă vreo bancă are auto-update ---- */
$sugerat = false;                                   // false = necerut; null = n-a mers
function trailSugerat(): ?float {
    $k = ore1h();
    if ($k === null) { fwrite(STDERR, "auto-update sărit\n"); return null; }
    $c = array_map(fn($x) => ['h' => (float)$x[2], 'l' => (float)$x[3], 'c' => (float)$x[4]], array_slice($k, 0, -1));  // ultima e încă deschisă
    $m = m_miscarePeOra($c);
    return $m === null ? null : m_trailSugerat($m);
}

/* ---- ATR-ul zilnic, cerut doar la o armare a intrării automate ---- */
$serieAtr = false;                                  // false = necerut; null = n-a mers
$atrLa = function (int $t0) use (&$serieAtr): ?float {
    if ($serieAtr === false) {
        if ($fis = getenv('AUTOBOT_ZILE')) {
            $k = json_decode((string)file_get_contents($fis), true);
        } else {
            $ch = curl_init('https://api.binance.com/api/v3/klines?symbol=' . SIMBOL . '&interval=1d&limit=1000');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => true]);
            $r = curl_exec($ch); $cod = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
            $k = $cod === 200 ? json_decode((string)$r, true) : null;
        }
        $serieAtr = is_array($k) ? x_atrZilnic(array_map(fn($x) => ['t' => (int)$x[0], 'h' => (float)$x[2], 'l' => (float)$x[3],
                                                                    'c' => (float)$x[4]], $k)) : null;
        if ($serieAtr === null) fwrite(STDERR, "Binance 1d: fără date, armarea automată e sărită\n");
    }
    return $serieAtr === null ? null : x_atrLa($serieAtr, $t0);
};
$areAutoTabela = true;
try { $pdo->query("SELECT 1 FROM m_auto LIMIT 1"); }
catch (PDOException $e) { $areAutoTabela = false; }   // migrația 2026-12-27-intrare-automata.sql încă nerulată

/* ---- fiecare bancă, în tranzacția ei ---- */
foreach ($banci as $bRand) {
    $id = (int)$bRand['id'];
    $pdo->beginTransaction();
    $st = $pdo->prepare("SELECT * FROM m_banci WHERE id = ?" . ($eMysql ? ' FOR UPDATE' : ''));
    $st->execute([$id]);
    $b = $st->fetch();
    // o bancă nouă începe de acum, nu din trecut
    $verificat = $b['verificat_pana'] === null ? $ultimInchis : (int)$b['verificat_pana'];

    $st = $pdo->prepare("SELECT * FROM m_ordine WHERE banca_id = ? AND stare = 'activ' ORDER BY id LIMIT 1");
    $st->execute([$id]);
    $o = $st->fetch() ?: null;

    $fl = fn($x) => $x === null ? null : (float)$x;
    $s = ['usdc' => (float)$b['usdc'], 'zec' => (float)$b['zec'], 'tp' => $fl($b['tp']), 'sl' => $fl($b['sl']),
          'trail' => $b['trail_pct'] === null ? null
                   : ['pct' => (float)$b['trail_pct'], 'activare' => $fl($b['trail_activare']), 'varf' => $fl($b['trail_varf'])],
          'ordin' => $o ? ['tip' => $o['tip'], 'pret' => (float)$o['pret'], 'mod' => $o['mod_suma'],
                           'valoare' => (float)$o['valoare'], 'tp' => $fl($o['tp']), 'sl' => $fl($o['sl']),
                           'trail_pct' => $fl($o['trail_pct']), 'trail_activare' => $fl($o['trail_activare'])] : null];
    $tpslDeLa = $b['tpsl_de_la'] === null ? 0 : sus((int)$b['tpsl_de_la']);
    $ordinDeLa = $o ? sus((int)$o['creat_la']) : 0;
    $schimbat = false; $ultim = $verificat;
    $ar = null;
    if ($areAutoTabela) {                            // după blocarea rândului băncii: API-ul schimbă setările tot sub ea
        $st = $pdo->prepare("SELECT * FROM m_auto WHERE banca_id = ?");
        $st->execute([$id]);
        $ar = $st->fetch() ?: null;
    }
    $ia = $ar === null ? null : ['activ' => (int)$ar['activ'] === 1, 'procent' => (float)$ar['procent'],
        'de_la' => (int)$ar['de_la'], 'armat' => $ar['armat'] === null ? null : json_decode($ar['armat'], true)];
    $autoUltima = null; $prev = $verificat;

    foreach ($lum as $m) {
        if ($m['t'] <= $verificat) continue;
        $ultim = $m['t'];
        // ce e pus după începutul minutului nu se judecă pe minutul ăsta
        $intrare = $s;
        if ($m['t'] < $tpslDeLa)  { $intrare['tp'] = null; $intrare['sl'] = null; $intrare['trail'] = null; }
        if ($m['t'] < $ordinDeLa) { $intrare['ordin'] = null; }
        $r = m_pasMinut($intrare, $m, $f);
        $n = $r['stare'];
        if ($m['t'] < $tpslDeLa)  { $n['tp'] = $s['tp']; $n['sl'] = $s['sl']; $n['trail'] = $s['trail']; }
        if ($m['t'] < $ordinDeLa) { $n['ordin'] = $s['ordin']; }
        $s = $n;                                         // vârful trailing-ului urcă și fără tranzacții
        if ($ia !== null) {                              // intrarea automată, după TP/SL/ordin în același minut
            [$ia, $s, $evA] = m_autoMinut($ia, $s, $m, $prev, $f, $atrLa, $miscareLa);
            foreach ($evA as $e) {
                if ($e['fel'] === 'auto_armat') {
                    spune("banca $id: intrare automată armată, p0 {$e['armat']['p0']}, sus " . round($e['armat']['sus'], 4)
                          . ', jos ' . round($e['armat']['jos'], 4));
                    $autoUltima = ['rezultat' => 'armat', 't0' => $e['armat']['t0'], 't' => $e['t']];
                    continue;
                }
                if ($e['fel'] === 'auto_rezultat') {
                    spune("banca $id: intrare automată: {$e['rezultat']}" . (isset($e['motiv']) ? " ({$e['motiv']})" : ''));
                    $autoUltima = ['rezultat' => $e['rezultat'], 't0' => $e['t0'], 't' => $e['t'], 'motiv' => $e['motiv'] ?? null];
                    continue;
                }
                $r['evenimente'][] = $e;                 // 'auto' = o cumpărare, scrisă mai jos
            }
        }
        $prev = $m['t'];
        if (!$r['evenimente']) continue;
        $schimbat = true;
        $moment = $m['t'] + MIN_MS - 1;                                  // sfârșitul minutului

        foreach ($r['evenimente'] as $e) {
            if ($e['fel'] === 'anulat') {
                $pdo->prepare("UPDATE m_ordine SET stare = 'anulat', incheiat_la = ?, motiv = ? WHERE id = ?")
                    ->execute([$moment, 'la declanșare: ' . $e['motiv'], $o['id']]);
                spune("banca $id: ordin {$o['id']} anulat ({$e['motiv']})");
                continue;
            }
            $x = $e['ordin'];
            $sursa = $e['fel'] === 'cumparare' ? 'ordin' : $e['fel'];
            $cerere = $e['fel'] === 'auto'
                ? 'Auto ' . x_hhmm(M_AUTO_ARMARE) . ' NY/' . M_AUTO_FEREASTRA . '′ · ' . $x['cerere']
                : ($e['fel'] === 'cumparare'
                ? ($o['tip'] === 'limita' ? 'Limită ' : 'Stop ') . m_nr((float)$o['pret']) . ' · ' . $x['cerere']
                : ($e['fel'] === 'trailing'
                    ? 'Trailing ' . m_procentText((float)$e['trail']['pct']) . ' · vârf ' . m_nr((float)$e['trail']['varf'])
                      . ' · prag ' . m_nr((float)$e['prag'])
                    : strtoupper($e['fel']) . ' ' . m_nr((float)$e['prag'])));
            $pdo->prepare("INSERT INTO m_tranzactii
                (banca_id, moment, parte, sursa, cantitate, pret, valoare, comision, usdc_dupa, zec_dupa, bid, ask, cerere, nota)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$id, $moment, $x['parte'], $sursa, dec($x['cantitate']), dec($x['pret'], 8), dec($x['valoare']),
                           dec($x['comision']), dec($x['usdc']), dec($x['zec']), dec($x['pret'], 8), dec($x['pret'], 8),
                           $cerere, $e['fel'] === 'cumparare' ? $o['nota']
                                    : ($e['fel'] === 'auto' ? 'armare ' . gmdate('d.m H:i', intdiv($e['armat']['t0'], 1000)) . ' UTC, p0 '
                                       . m_nr($e['armat']['p0']) . ', prag ' . m_nr($e['armat']['sus']) . ' (+' . X_Y . ' ATR) · recomandarea: SL '
                                       . ($s['sl'] === null ? '—' : m_nr($e['rec']['sl'])) . ', trailing ' . m_procentText($e['rec']['pct'])
                                       . ' de la ' . m_nr($e['rec']['act']) . ', auto-update (ZEC ~' . number_format($e['miscare'], 2, ',', '') . '%/oră)' : null)]);
            if ($e['fel'] === 'auto') {
                $autoUltima = ['rezultat' => 'intrare', 't0' => $e['armat']['t0'], 't' => $e['t'], 'pret' => $e['pret']];
                $tpslDeLa = $m['t'] + MIN_MS;                // SL și trailing-ul se judecă din minutul următor
                $b['trail_auto'] = 1;                        // auto-update bifat, ca după „Pune recomandarea”
            }
            if ($e['fel'] === 'cumparare') {
                $pdo->prepare("UPDATE m_ordine SET stare = 'executat', incheiat_la = ?, tranzactie_id = ? WHERE id = ?")
                    ->execute([$moment, (int)$pdo->lastInsertId(), $o['id']]);
                if ($s['tp'] !== null || $s['sl'] !== null || $s['trail'] !== null) $tpslDeLa = $m['t'] + MIN_MS;   // din minutul următor
                $o = null; $ordinDeLa = 0;
            }
            spune("banca $id: {$e['fel']} " . number_format($x['cantitate'], 4) . " ZEC la {$x['pret']}");
        }
    }

    // auto-update: după minutele de azi, cu vârful la zi; prețul = închiderea ultimului minut
    $areAuto = array_key_exists('trail_auto', $b);          // coloana vine din migrația 2026-12-05
    $auto = $areAuto && (int)$b['trail_auto'] === 1 && $s['trail'] !== null;
    if ($auto && $s['zec'] > 0 && $lum) {
        if ($sugerat === false) {
            // probă locală pe istoric: sugestia din lumânările de 1h de la sfârșitul rulării, nu de azi
            $mi = getenv('AUTOBOT_ORE_DIN') ? $miscareLa(end($lum)['t']) : null;
            $sugerat = getenv('AUTOBOT_ORE_DIN') ? ($mi === null ? null : m_trailSugerat($mi['pct'])) : trailSugerat();
        }
        if ($sugerat !== null) {
            $nou = m_trailAuto($s['trail'], $sugerat, end($lum)['c']);
            if (abs($nou['pct'] - $s['trail']['pct']) > 1e-9) {
                spune("banca $id: trailing auto " . m_procentText($s['trail']['pct']) . ' → ' . m_procentText($nou['pct']));
                $s['trail'] = $nou;
            }
        }
    }

    $t = $s['trail'];
    $sql = "UPDATE m_banci SET verificat_pana = ?, trail_pct = ?, trail_activare = ?, trail_varf = ?";
    $par = [$ultim, $t === null ? null : dec($t['pct'], 3), $t === null ? null : decN($t['activare']), $t === null ? null : decN($t['varf'])];
    if ($areAuto) { $sql .= ", trail_auto = ?"; $par[] = $auto ? 1 : 0; }    // fără trailing, fără auto
    if ($schimbat) {
        $sql .= ", usdc = ?, zec = ?, tp = ?, sl = ?, tpsl_de_la = ?, actualizat_la = ?";
        array_push($par, dec($s['usdc']), dec($s['zec']), decN($s['tp']), decN($s['sl']),
                   $s['tp'] === null && $s['sl'] === null && $t === null ? null : max((int)($b['tpsl_de_la'] ?? 0), $tpslDeLa), $acum);
    }
    $par[] = $id;
    $pdo->prepare("$sql WHERE id = ?")->execute($par);
    if ($ia !== null) {
        $sqlA = "UPDATE m_auto SET armat = ?" . ($autoUltima !== null ? ", ultima = ?" : "") . " WHERE banca_id = ?";
        $parA = [$ia['armat'] === null ? null : json_encode($ia['armat'])];
        if ($autoUltima !== null) $parA[] = json_encode($autoUltima);
        $parA[] = $id;
        $pdo->prepare($sqlA)->execute($parA);
    }
    $pdo->commit();
}
spune('gata: ' . count($lum) . ' minute');
