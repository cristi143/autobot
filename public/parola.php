<?php
/** Schimbarea parolei contului în care ești. Scoate și „ține-mă minte” de pe celelalte dispozitive. */
declare(strict_types=1);
require __DIR__ . '/api/_cont.php';

$u = cont_cerePagina();
$greseala = null; $gata = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $veche = (string)($_POST['veche'] ?? ''); $noua = (string)($_POST['noua'] ?? ''); $din_nou = (string)($_POST['din_nou'] ?? '');
    if (!cont_acelasiSite())                       $greseala = 'Cerere respinsă.';
    elseif (mb_strlen($noua) < 10)                 $greseala = 'Parola nouă trebuie să aibă cel puțin 10 caractere.';
    elseif ($noua !== $din_nou)                    $greseala = 'Cele două parole noi nu sunt la fel.';
    elseif (!is_array($r = cont_verifica($u['nume'], $veche)))
        $greseala = $r === 'blocat' ? 'Prea multe încercări greșite. Mai încearcă peste 15 minute.' : 'Parola de acum nu e corectă.';
    else {
        $pdo = baza();
        $pdo->prepare("UPDATE c_utilizatori SET parola_hash = ? WHERE id = ?")->execute([password_hash($noua, PASSWORD_DEFAULT), $u['id']]);
        // celelalte dispozitive ținute minte trebuie să intre din nou; acesta rămâne
        $pdo->prepare("DELETE FROM c_tine_minte WHERE utilizator_id = ? AND selector <> ?")->execute([$u['id'], cont_selectorCurent() ?? '']);
        $gata = true;
    }
}

cont_afiseaza('Schimbă parola', '
  <h1 class="cont-titlu">Schimbă parola</h1>
  <p class="cont-nota sus">Contul <b>' . h($u['nume']) . '</b></p>
  ' . ($gata ? '<p class="m-mesaj bine">Parola a fost schimbată. Celelalte dispozitive vor cere parola nouă.</p>
  <a class="m-buton principal lat cont-link" href="/">Înapoi la Autobot</a>' : '
  <form method="post" action="/parola.php" class="cont-forma" novalidate>
    <label class="m-eticheta" for="veche">Parola de acum</label>
    <span class="m-camp"><input id="veche" name="veche" type="password" autocomplete="current-password" required autofocus></span>
    <label class="m-eticheta" for="noua">Parola nouă <span class="cont-indiciu">(minim 10 caractere)</span></label>
    <span class="m-camp"><input id="noua" name="noua" type="password" autocomplete="new-password" minlength="10" required></span>
    <label class="m-eticheta" for="din_nou">Parola nouă, încă o dată</label>
    <span class="m-camp"><input id="din_nou" name="din_nou" type="password" autocomplete="new-password" minlength="10" required></span>
    ' . ($greseala ? '<p class="m-mesaj rau">' . h($greseala) . '</p>' : '') . '
    <button type="submit" class="m-buton principal lat">Schimbă parola</button>
  </form>
  <p class="cont-nota"><a href="/">Înapoi la Autobot</a></p>'));
