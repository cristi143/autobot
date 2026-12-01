<?php
/**
 * Banca manuală — calculele, ca funcții pure (fără bază, fără rețea).
 *
 * Separate de API ca să se poată verifica de mână: motor/probe/manual-matematica.php.
 *
 * Execuția, ca la băncile automate: cumpărarea la ask, vânzarea la bid,
 * comisionul pe fiecare parte, în USDC. Fără levier: nu se cumpără cu mai mult
 * USDC decât există și nu se vinde mai mult ZEC decât există.
 */

declare(strict_types=1);

const M_ORDIN_MINIM = 1.0;    // USDC; sub atât, ordinul e praf
const M_TOLERANTA   = 0.01;   // USDC; diferențe de rotunjire între pagină și server

/**
 * Socotește un ordin. Nu scrie nimic.
 *
 * @param string $parte   'buy' | 'sell'
 * @param string $mod     'procent' (din USDC la buy, din ZEC la sell) | 'suma' (USDC)
 * @param float  $valoare procentul (0..100] sau suma în USDC
 * @param float  $f       comisionul pe parte, ca fracție (0.00075)
 * @return array ['ok'=>true, cantitate, pret, valoare, comision, usdc, zec, cerere]
 *             | ['ok'=>false, 'eroare'=>string]
 */
function m_ordin(string $parte, string $mod, float $valoare, float $usdc, float $zec,
                 float $bid, float $ask, float $f): array {
    $nu = fn(string $m) => ['ok' => false, 'eroare' => $m];

    if (!in_array($parte, ['buy', 'sell'], true)) return $nu('Ordinul trebuie să fie buy sau sell.');
    if (!in_array($mod, ['procent', 'suma'], true)) return $nu('Suma lipsește.');
    if (!is_finite($valoare) || $valoare <= 0)     return $nu('Introdu o sumă mai mare ca zero.');
    if ($mod === 'procent' && $valoare > 100)      return $nu('Procentul poate fi cel mult 100%.');
    if (!($bid > 0) || !($ask >= $bid))            return $nu('Prețul primit de la Binance nu e valid.');

    $tot = $mod === 'procent' && abs($valoare - 100) < 1e-9;

    if ($parte === 'buy') {
        if ($mod === 'procent') {
            $cheltuit = $tot ? $usdc : $usdc * $valoare / 100;
            $cerere = m_procentText($valoare);
        } else {
            $cheltuit = $valoare;
            $cerere = m_nr($valoare) . ' USDC';
            if ($cheltuit > $usdc) {
                if ($cheltuit - $usdc > M_TOLERANTA) {
                    return $nu('Ai doar ' . m_nr($usdc) . ' USDC disponibili.');
                }
                $cheltuit = $usdc; $tot = true;
            }
        }
        if ($cheltuit < M_ORDIN_MINIM) {
            return $nu($usdc < M_ORDIN_MINIM ? 'Nu mai ai USDC de cheltuit.'
                                             : 'Ordinul minim e ' . m_nr(M_ORDIN_MINIM) . ' USDC.');
        }
        // Din suma cheltuită se plătește și comisionul: cantitate × ask × (1 + f) = cheltuit
        $cant  = $cheltuit / ($ask * (1 + $f));
        $brut  = $cant * $ask;
        return ['ok' => true, 'parte' => 'buy', 'cantitate' => $cant, 'pret' => $ask,
                'valoare' => $brut, 'comision' => $cheltuit - $brut,
                'usdc' => $tot ? 0.0 : max(0.0, $usdc - $cheltuit), 'zec' => $zec + $cant,
                'cerere' => $cerere];
    }

    // sell
    if (!($zec > 0)) return $nu('Nu ai ZEC de vândut.');
    if ($mod === 'procent') {
        $cant = $tot ? $zec : $zec * $valoare / 100;
        $cerere = m_procentText($valoare);
    } else {
        $cant = $valoare / $bid;            // suma = valoarea vândută, înainte de comision
        $cerere = m_nr($valoare) . ' USDC';
        if ($cant >= $zec) {
            if (($cant - $zec) * $bid > M_TOLERANTA) {
                return $nu('Ai doar ' . m_nr($zec * $bid) . ' USDC în ZEC.');
            }
            $cant = $zec; $tot = true;
        }
    }
    $brut = $cant * $bid;
    // Ieșirea din toată poziția e permisă oricât de mică ar fi, ca să nu rămână praf.
    if (!$tot && $brut < M_ORDIN_MINIM) return $nu('Ordinul minim e ' . m_nr(M_ORDIN_MINIM) . ' USDC.');
    $com = $brut * $f;
    return ['ok' => true, 'parte' => 'sell', 'cantitate' => $cant, 'pret' => $bid,
            'valoare' => $brut, 'comision' => $com,
            'usdc' => $usdc + $brut - $com, 'zec' => $tot ? 0.0 : max(0.0, $zec - $cant),
            'cerere' => $cerere];
}

/**
 * Poziția din istoric, după costul mediu: cât a costat ZEC-ul ținut acum
 * (cu tot cu comisionul de cumpărare) și cât a adus fiecare vânzare.
 *
 * @param array $tr tranzacțiile în ordine cronologică (parte, cantitate, valoare, comision)
 * @return array ['cost', 'cantitate', 'pret_mediu', 'realizat', 'rezultate' => [index => profit net]]
 */
function m_pozitie(array $tr): array {
    $cost = 0.0; $q = 0.0; $realizat = 0.0; $rez = [];
    foreach ($tr as $i => $t) {
        $c = (float)$t['cantitate']; $v = (float)$t['valoare']; $com = (float)$t['comision'];
        if ($t['parte'] === 'buy') {
            $cost += $v + $com; $q += $c;
        } else {
            $parteCost = $q > 0 ? $cost * min(1.0, $c / $q) : 0.0;
            $r = ($v - $com) - $parteCost;
            $rez[$i] = $r; $realizat += $r;
            $cost -= $parteCost; $q = max(0.0, $q - $c);
            if ($q < 1e-12) { $q = 0.0; $cost = 0.0; }
        }
    }
    return ['cost' => $cost, 'cantitate' => $q, 'pret_mediu' => $q > 0 ? $cost / $q : null,
            'realizat' => $realizat, 'rezultate' => $rez];
}

function m_nr(float $x): string { return number_format($x, 2, ',', '.'); }
function m_procentText(float $p): string { return rtrim(rtrim(number_format($p, 2, ',', ''), '0'), ',') . '%'; }
