<?php
/**
 * Executorul băncilor I, J, K, L, M și N (ZEC 08:00–10:00 New York, iterația din 26.12.2026) — din cron,
 * LA FIECARE MINUT. Regulile: ijkl-reguli.php; planul: docs/plan-banci-ijkl.md.
 *
 * O RULARE:
 *   1. aduce lumânările de 1 minut ZECUSDC de la ultimul minut judecat (`x_motor.verificat_pana`)
 *   2. pe fiecare minut ÎNCHIS: armările (prețul de referință = deschiderea minutului, ATR15 pe zile
 *      închise) și pragurile feliilor armate. Dacă lumânarea atinge un prag, cere TICK-URILE minutului
 *      și decide pe ele: primul trade ≥ prag = cumpărare (la primul trade cumpărat la piață de acolo
 *      încolo, adică la ask), primul ≤ pragul de jos = renunțare. Așa ar fi mers un ordin stop real.
 *   3. ieșirile scadente ACUM (24/28 h, «nu merge» la 11 h): vinde la bid-ul de acum din cartea de
 *      ordine; verificarea «nu merge» se face tot pe bid
 *   4. o dată pe oră, valoarea fiecărei bănci (pentru cea mai mare scădere)
 * Pentru fiecare tranzacție se scrie și prețul pe care l-ar fi folosit simularea (Sim13, lumânări de
 * 1m + 0,05% alunecare), ca să se vadă cât greșește simulatorul.
 *
 * Un minut prins între rulări nu se pierde: armările și intrările se judecă după fapt, pe datele
 * Binance (un ordin stop pus pe bursă s-ar fi executat și cu serverul oprit). Ieșirile, în schimb,
 * sunt ordine la piață date de server: o ieșire ratată se face la prima rulare, la prețul de atunci,
 * și se notează întârzierea.
 *
 *     /opt/cpanel/ea-php83/root/usr/bin/php /home/marcelpa/autobot-motor/ijkl.php
 *
 * Probă locală: AUTOBOT_CONFIG=... (db.dsn sqlite:...), AUTOBOT_ACUM=<ms> și AUTOBOT_ISTORIC=<dosar
 * ZECUSDC din historical_data>: datele vin atunci din fișiere, nu de la Binance (motor/probe/ijkl-reluare.sh).
 */

declare(strict_types=1);
date_default_timezone_set('UTC');
@ini_set('serialize_precision', '-1');
require __DIR__ . '/ijkl-reguli.php';

const X_SIMBOL = 'ZECUSDC';
const X_MAX_MIN = 1000;                 // minute pe rulare (maximul Binance pe o cerere)

function spune(string $t): void { if (PHP_SAPI === 'cli') echo $t, "\n"; }
function dec(?float $x, int $z = 10): ?string { return $x === null ? null : sprintf("%.{$z}F", $x); }

$caleConfig = getenv('AUTOBOT_CONFIG') ?: '/home/marcelpa/autobot-config.php';
if (!is_readable($caleConfig)) { fwrite(STDERR, "Configurarea lipsește: $caleConfig\n"); exit(1); }
$config = require $caleConfig;
$d = $config['db'];
$pdo = new PDO($d['dsn'] ?? "mysql:host={$d['gazda']};dbname={$d['nume']};charset=utf8mb4",
               $d['user'] ?? null, $d['parola'] ?? null,
               [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$eMysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
if ($eMysql) {
    $pdo->exec("SET time_zone = '+00:00'");
    if ((int)$pdo->query("SELECT GET_LOCK('autobot_ijkl', 0)")->fetchColumn() !== 1) { spune('ocupat'); exit(0); }
}

$ACUM = getenv('AUTOBOT_ACUM') ? (int)getenv('AUTOBOT_ACUM') : (int)(microtime(true) * 1000);
$ISTORIC = getenv('AUTOBOT_ISTORIC') ?: null;
$cereri = 0;

/* ================================================================ sursa datelor */

/** GET la Binance; null la orice eroare. */
function binance(string $cale): ?array {
    global $cereri;
    $cereri++;
    $ch = curl_init('https://api.binance.com' . $cale);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_SSL_VERIFYPEER => true]);
    $r = curl_exec($ch); $cod = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $j = $cod === 200 ? json_decode((string)$r, true) : null;
    if (!is_array($j)) { fwrite(STDERR, "Binance $cale: HTTP $cod\n"); return null; }
    return $j;
}

/** Proba locală: o zi de fișier (lumânări sau tick-uri) din historical_data, citită o dată. */
function istoric(string $fel, int $zi): array {
    static $cache = [];
    global $ISTORIC;
    $k = "$fel$zi";
    if (isset($cache[$k])) return $cache[$k];
    if (count($cache) > 6) $cache = [];
    $fis = $fel === 'm' ? "$ISTORIC/candles_1m/" . gmdate('Y-m-d', intdiv($zi, 1000)) . '_candles_1m.csv'
                        : "$ISTORIC/trades/" . gmdate('Y-m-d', intdiv($zi, 1000)) . '_trades.csv';
    $o = [];
    if (is_readable($fis)) {
        $f = fopen($fis, 'r'); fgets($f);
        while (($r = fgets($f)) !== false) { $o[] = explode(',', rtrim($r)); }
        fclose($f);
    }
    return $cache[$k] = $o;
}

/** Lumânările de 1m de la $deLa (inclusiv), cel mult X_MAX_MIN; ultima poate fi minutul în curs. */
function minute(int $deLa): ?array {
    global $ISTORIC, $ACUM;
    $o = [];
    if ($ISTORIC) {
        for ($zi = x_ziUtc($deLa) - X_ZI_MS; $zi <= x_ziUtc($ACUM) && count($o) < X_MAX_MIN; $zi += X_ZI_MS) {
            foreach (istoric('m', $zi) as $r) {
                $t = (int)$r[0];
                if ($t >= $deLa && $t <= $ACUM && (!$o || $t > end($o)['t']) && count($o) < X_MAX_MIN) {
                    $o[] = ['t' => $t, 'o' => (float)$r[1], 'h' => (float)$r[2], 'l' => (float)$r[3], 'c' => (float)$r[4]];
                }
            }
        }
        return $o;
    }
    $k = binance('/api/v3/klines?symbol=' . X_SIMBOL . "&interval=1m&startTime=$deLa&limit=" . X_MAX_MIN);
    if ($k === null) return null;
    foreach ($k as $x) { $o[] = ['t' => (int)$x[0], 'o' => (float)$x[1], 'h' => (float)$x[2], 'l' => (float)$x[3], 'c' => (float)$x[4]]; }
    return $o;
}

/** Lumânările zilnice închise (pentru ATR). */
function zile(): ?array {
    global $ISTORIC, $ACUM;
    $o = [];
    if ($ISTORIC) {
        $cache = sys_get_temp_dir() . '/ijkl-zile-' . md5($ISTORIC) . '.json';
        $toate = is_readable($cache) ? json_decode((string)file_get_contents($cache), true) : null;
        if (!$toate) {
            $toate = [];
            foreach (glob("$ISTORIC/candles_1m/*_candles_1m.csv") as $fis) {
                $zi = strtotime(substr(basename($fis), 0, 10) . ' UTC') * 1000;
                foreach (istoric('m', $zi) as $r) {
                    $t = (int)$r[0]; $s = x_ziUtc($t);
                    if (!isset($toate[$s])) { $toate[$s] = ['t' => $s, 'h' => (float)$r[2], 'l' => (float)$r[3], 'c' => (float)$r[4]]; }
                    else { $toate[$s]['h'] = max($toate[$s]['h'], (float)$r[2]); $toate[$s]['l'] = min($toate[$s]['l'], (float)$r[3]); $toate[$s]['c'] = (float)$r[4]; }
                }
            }
            ksort($toate);
            file_put_contents($cache, json_encode(array_values($toate)));
            $toate = array_values($toate);
        }
        foreach ($toate as $z) { if ($z['t'] + X_ZI_MS <= $ACUM) $o[] = $z; }
        return $o;
    }
    $k = binance('/api/v3/klines?symbol=' . X_SIMBOL . '&interval=1d&limit=1000');
    if ($k === null) return null;
    foreach ($k as $x) {
        if ((int)$x[0] + X_ZI_MS > $ACUM) continue;          // ziua de azi e încă deschisă
        $o[] = ['t' => (int)$x[0], 'h' => (float)$x[2], 'l' => (float)$x[3], 'c' => (float)$x[4]];
    }
    return $o;
}

/** Tick-urile (aggTrades) unui minut, în ordine: [['t','p','m'], ...]; null la eroare. */
function ticks(int $minut): ?array {
    global $ISTORIC;
    $o = [];
    if ($ISTORIC) {
        foreach (istoric('t', x_ziUtc($minut)) as $r) {
            $t = (int)$r[0];
            if ($t >= $minut && $t < $minut + X_MIN_MS) $o[] = ['t' => $t, 'p' => (float)$r[1], 'm' => null];
        }
        return $o;
    }
    $k = binance('/api/v3/aggTrades?symbol=' . X_SIMBOL . "&startTime=$minut&endTime=" . ($minut + X_MIN_MS - 1) . '&limit=1000');
    for ($pag = 0; $k !== null; $pag++) {
        foreach ($k as $x) { if ((int)$x['T'] < $minut + X_MIN_MS) $o[] = ['t' => (int)$x['T'], 'p' => (float)$x['p'], 'm' => (bool)$x['m'], 'a' => (int)$x['a']]; }
        if (count($k) < 1000 || (int)end($k)['T'] >= $minut + X_MIN_MS - 1 || $pag >= 30) break;
        $k = binance('/api/v3/aggTrades?symbol=' . X_SIMBOL . '&fromId=' . ((int)end($k)['a'] + 1) . '&limit=1000');
    }
    return $k === null ? null : $o;
}

/** Bid-ul de acum (cartea de ordine). */
function bidAcum(): ?float {
    global $ISTORIC, $ACUM;
    if ($ISTORIC) {                                     // proba: ultimul trade de dinainte de acum
        $p = null;
        foreach ([x_ziUtc($ACUM) - X_ZI_MS, x_ziUtc($ACUM)] as $zi) {
            foreach (istoric('t', $zi) as $r) { if ((int)$r[0] <= $ACUM) $p = (float)$r[1]; }
        }
        return $p;
    }
    $j = binance('/api/v3/ticker/bookTicker?symbol=' . X_SIMBOL);
    $b = $j ? (float)$j['bidPrice'] : 0.0;
    return $b > 0 ? $b : null;
}

/* ================================================================ starea */

function citesteFelii(PDO $pdo): array {
    $o = [];
    foreach ($pdo->query("SELECT banca, felie, date_felie FROM x_felii ORDER BY banca, felie") as $r) {
        $o[$r['banca']][(int)$r['felie']] = json_decode($r['date_felie'], true);
    }
    return $o;
}

$motor = $pdo->query("SELECT * FROM x_motor WHERE id = 1")->fetch() ?: null;
$ultimInchis = intdiv($ACUM, X_MIN_MS) * X_MIN_MS - X_MIN_MS;     // deschiderea ultimului minut închis

$pdo->beginTransaction();
try {
    /* ---- prima rulare: băncile pornesc acum, de la zero ---- */
    if ($motor === null) {
        $pdo->prepare("INSERT INTO x_motor (id, verificat_pana, ultima_rulare, rezultat, detaliu) VALUES (1, ?, ?, 'pornit', 'băncile pornesc acum')")
            ->execute([$ultimInchis, $ACUM]);
        $motor = ['verificat_pana' => $ultimInchis, 'ora_evolutie' => null, 'pret' => null];
    }
    /* ---- o bancă din X_BANCI care nu e încă în bază pornește acum, de la zero (așa a venit M) ---- */
    $pornite = [];
    foreach ($pdo->query("SELECT banca, pornita_la FROM x_banci") as $r) { $pornite[$r['banca']] = (int)$r['pornita_la']; }
    foreach (X_BANCI as $b => $_) {
        if (isset($pornite[$b])) continue;
        $pf = X_CAPITAL / count(x_felii($b));
        $pdo->prepare("INSERT INTO x_banci (banca, capital, pornita_la) VALUES (?, ?, ?)")->execute([$b, dec(X_CAPITAL, 2), $ACUM]);
        foreach (x_felii($b) as $k => $fd) {
            $f = x_felieNoua($pf, $ACUM);
            $pdo->prepare("INSERT INTO x_felii (banca, felie, armare, fereastra, stare, usdc, zec, date_felie) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$b, $k, $fd['armare'], $fd['fereastra'], 'liber', dec($pf), dec(0.0), json_encode($f)]);
        }
        $pornite[$b] = $ACUM;
        spune("banca $b pornită cu " . X_CAPITAL . ' USDC');
    }
    $felii = citesteFelii($pdo);
    $verificat = (int)$motor['verificat_pana'];
    $note = [];
    $nTr = 0;

    $scrieTr = function (string $b, int $k, array $x, ?float $pretSim, ?int $scadenta, ?int $t0, string $nota = '') use ($pdo, &$nTr) {
        $pdo->prepare("INSERT INTO x_tranzactii (banca, felie, moment, parte, motiv, cantitate, pret, pret_simulare, valoare, comision,
                       usdc_dupa, dobanda, pret_intrare, scadenta, armare_t0, nota) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$b, $k, $x['t'], $x['parte'], $x['motiv'], dec($x['cantitate'], 12), dec($x['pret'], 8), dec($pretSim, 8),
                       dec($x['valoare'], 8), dec($x['comision'], 8), dec($x['usdc_dupa'], 8), dec($x['dobanda'], 8),
                       dec($x['pret_intrare'] ?? null, 8), $scadenta, $t0, $nota === '' ? null : $nota]);
        $nTr++;
    };
    $rezArmare = function (string $b, int $k, int $t0, string $rez, int $t) use ($pdo) {
        $pdo->prepare("UPDATE x_armari SET rezultat = ?, t_rezultat = ? WHERE banca = ? AND felie = ? AND t0 = ?")->execute([$rez, $t, $b, $k, $t0]);
    };

    /* ---- 1. minutele închise: armările și pragurile ---- */
    $lum = [];
    if ($verificat < $ultimInchis) {
        $lum = minute($verificat + X_MIN_MS);
        if ($lum === null) throw new RuntimeException('Binance: lumânările de 1m n-au venit');
    }
    $curent = null;                                    // minutul în curs (doar deschiderea lui, pentru prețul simulării)
    if ($lum && end($lum)['t'] > $ultimInchis) { $curent = array_pop($lum); }
    $atr = null; $tickCache = [];
    $prev = $verificat;
    foreach ($lum as $m) {
        $arm = x_armariInMinut($m['t'], $prev);
        foreach ($felii as $b => &$fl) {
            foreach ($fl as $k => &$f) {
                $fd = x_felii($b)[$k];
                // armarea (nu înainte de pornirea băncii)
                if (isset($arm[$fd['armare']]) && $arm[$fd['armare']] >= $pornite[$b] && x_poateArma($f, $arm[$fd['armare']])) {
                    $t0 = $arm[$fd['armare']];
                    if ($atr === null) {
                        $z = zile();
                        if ($z === null) throw new RuntimeException('Binance: lumânările zilnice n-au venit');
                        $atr = x_atrZilnic($z);
                    }
                    $a = x_atrLa($atr, $t0);
                    if ($a === null) { $note[] = "fără ATR la " . gmdate('H:i', intdiv($t0, 1000)); }
                    else {
                        $f = x_armeaza($f, $t0, $m['o'], $a, $fd['fereastra']);
                        $pdo->prepare("INSERT INTO x_armari (banca, felie, t0, p0, atr, sus, jos) VALUES (?, ?, ?, ?, ?, ?, ?)")
                            ->execute([$b, $k, $t0, dec($m['o'], 8), dec($a, 8), dec($f['armat']['sus'], 8), dec($f['armat']['jos'], 8)]);
                    }
                }
                // pragurile
                if ($f['stare'] !== 'armat') continue;
                $a = $f['armat'];
                if ($m['t'] >= $a['tw']) {
                    $rezArmare($b, $k, $a['t0'], 'nimic', $a['tw']);
                    $f['stare'] = 'liber'; $f['armat'] = null;
                    continue;
                }
                if (!x_atingeUnPrag($a, $m)) continue;
                if (!array_key_exists($m['t'], $tickCache)) { $tickCache[$m['t']] = ticks($m['t']); }
                $tk = $tickCache[$m['t']];
                if ($tk === null) throw new RuntimeException('Binance: tick-urile minutului ' . gmdate('H:i', intdiv($m['t'], 1000)) . ' n-au venit');
                $dt = x_judecaTicks($a, $tk);
                $dl = x_judecaLumanare($a, $m);
                $nota = '';
                if ($dt === null) {                    // lumânarea zice prag, tick-urile nu: rămâne lumânarea
                    $dt = $dl['fel'] === 'intrare' ? ['fel' => 'intrare', 'pret' => $dl['pret'], 't' => $m['t'] + X_MIN_MS - 1]
                                                   : ['fel' => 'renunt', 't' => $m['t']];
                    $nota = 'fără tick-uri: după lumânare';
                }
                if ($dt['fel'] === 'intrare') {
                    $pretSim = $dl !== null && $dl['fel'] === 'intrare' ? $dl['pret'] * (1 + X_ALUNECARE_SIM) : null;
                    $comun = X_BANCI[$b]['comun'] ?? 0;
                    $suma = null;
                    if ($comun) {                       // banca N: tot USDC-ul băncii vine în felia asta, cumpără 1/7 din valoare
                        $dobC = x_comunAduna($fl, $k, $m['t']);
                        $suma = x_comunSuma($fl, $k, $m['t'], $m['o'], $comun);
                    }
                    [$f, $x] = x_intra($f, $b, $m['t'], $dt['t'], $dt['pret'], $suma);
                    if ($comun) $x['dobanda'] += $dobC;
                    if ($suma !== null && $suma <= 0.0) {
                        $rezArmare($b, $k, $a['t0'], 'sarit', $dt['t']);
                        spune("$b/$k: semnal, dar fără USDC liber: sărită");
                        continue;
                    }
                    if ($nota === '' && isset($dt['declansare']) && $dt['declansare'] != $dt['pret']) {
                        $nota = 'declanșat la ' . rtrim(rtrim(sprintf('%.4f', $dt['declansare']), '0'), '.');
                    }
                    $scrieTr($b, $k, $x, $pretSim, null, $a['t0'], $nota);
                    $rezArmare($b, $k, $a['t0'], 'intrare', $dt['t']);
                    spune("$b/$k: cumpărat la {$dt['pret']}");
                } else {
                    $rezArmare($b, $k, $a['t0'], 'renunt', $dt['t']);
                    $f['stare'] = 'liber'; $f['armat'] = null;
                }
            }
            unset($f);
        }
        unset($fl);
        $prev = $m['t'];
    }
    $verificatNou = $lum ? end($lum)['t'] : $verificat;

    /* ---- 2. ieșirile scadente acum, la bid ---- */
    $bid = null; $deVerificat = false;
    foreach ($felii as $fl) { foreach ($fl as $f) { if (x_scadenta($f, $ACUM) !== null) $deVerificat = true; } }
    if ($deVerificat) {
        $bid = bidAcum();
        if ($bid === null) throw new RuntimeException('Binance: bid-ul n-a venit; ieșirile rămân pe rularea următoare');
        $pretSim = $curent !== null ? $curent['o'] * (1 - X_ALUNECARE_SIM) : null;
        foreach ($felii as $b => &$fl) {
            foreach ($fl as $k => &$f) {
                $s = x_scadenta($f, $ACUM);
                if ($s === null) continue;
                $scad = $s === 'timp' ? $f['poz']['scad_timp'] : $f['poz']['scad_stag'];
                if ($s === 'verifica') {
                    if (!x_nuMerge($f, $bid)) { $f = x_treceVerificarea($f); spune("$b/$k: la 11 h merge, rămâne"); continue; }
                    $s = 'nu merge';
                }
                $t0 = $f['poz']['t0'];
                $fantoma = !empty($f['poz']['fantoma']);
                [$f, $x] = x_iese($f, $ACUM, $bid, $s);
                if ($fantoma) { spune("$b/$k: tranzacția sărită s-a încheiat ($s)"); continue; }
                $intarziere = $ACUM - $scad;
                $scrieTr($b, $k, $x, $pretSim, $scad, $t0, $intarziere > 2 * X_MIN_MS ? 'întârziat ' . round($intarziere / 60000) . ' min' : '');
                spune("$b/$k: vândut la $bid ($s)");
            }
            unset($f);
        }
        unset($fl);
    }

    /* ---- 3. starea feliilor ---- */
    foreach ($felii as $b => $fl) {
        foreach ($fl as $k => $f) {
            $pdo->prepare("UPDATE x_felii SET stare = ?, usdc = ?, zec = ?, date_felie = ? WHERE banca = ? AND felie = ?")
                ->execute([$f['stare'], dec($f['usdc']), dec($f['zec'], 12), json_encode($f), $b, $k]);
        }
    }

    /* ---- 4. prețul de acum și, o dată pe oră, valoarea băncilor ---- */
    $pret = $bid ?? ($curent['o'] ?? ($lum ? end($lum)['c'] : ($motor['pret'] !== null ? (float)$motor['pret'] : null)));
    $ora = intdiv($ACUM, X_ORA_MS) * X_ORA_MS;
    if ($pret !== null && ($motor['ora_evolutie'] === null || (int)$motor['ora_evolutie'] < $ora)) {
        foreach ($felii as $b => $fl) {
            $v = 0.0; $n = 0;
            foreach ($fl as $f) { $v += x_valoare($f, $ACUM, $pret); $n += $f['stare'] === 'pozitie' && empty($f['poz']['fantoma']) ? 1 : 0; }
            $pdo->prepare("INSERT INTO x_evolutie (banca, ora, valoare, pret, in_pozitie) VALUES (?, ?, ?, ?, ?)")
                ->execute([$b, $ora, dec($v, 8), dec($pret, 8), $n]);
        }
        $pdo->prepare("UPDATE x_motor SET ora_evolutie = ? WHERE id = 1")->execute([$ora]);
    }
    $pdo->prepare("UPDATE x_motor SET verificat_pana = ?, ultima_rulare = ?, rezultat = 'ok', detaliu = ?, pret = ?, pret_la = ? WHERE id = 1")
        ->execute([$verificatNou, $ACUM, mb_substr(count($lum) . " minute, $nTr tranzacții, $cereri cereri" . ($note ? ' · ' . implode('; ', array_unique($note)) : ''), 0, 500),
                   dec($pret, 8), $pret === null ? null : $ACUM]);
    $pdo->commit();
    spune('gata: ' . count($lum) . " minute, $nTr tranzacții, $cereri cereri");
} catch (Throwable $e) {
    $pdo->rollBack();
    $pdo->prepare("UPDATE x_motor SET ultima_rulare = ?, rezultat = 'eroare', detaliu = ? WHERE id = 1")
        ->execute([$ACUM, mb_substr($e->getMessage(), 0, 500)]);
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
