<?php
/**
 * Intrarea în cont. GET = formularul; POST = verificarea.
 * „Ține-mă minte” = cookie de 30 de zile (vezi api/_cont.php).
 */
declare(strict_types=1);
require __DIR__ . '/api/_cont.php';

if (cont_utilizator() !== null) { header('Location: /', true, 302); exit; }

$nume = ''; $greseala = null; $tine = true;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nume = trim((string)($_POST['nume'] ?? ''));
    $tine = !empty($_POST['tine']);
    if (!cont_acelasiSite()) {
        $greseala = 'Cerere respinsă.';
    } else {
        $r = cont_verifica($nume, (string)($_POST['parola'] ?? ''));
        if (is_array($r)) {
            cont_intra($r, $tine);
            header('Location: /', true, 303);
            exit;
        }
        $greseala = $r === 'blocat'
            ? 'Prea multe încercări greșite. Mai încearcă peste 15 minute.'
            : 'Numele sau parola nu se potrivesc.';
    }
}

cont_afiseaza('Intră', '
  <h1 class="cont-titlu">Intră în cont</h1>
  <form method="post" action="/login.php" class="cont-forma" novalidate>
    <label class="m-eticheta" for="nume">Utilizator</label>
    <span class="m-camp"><input id="nume" name="nume" type="text" autocomplete="username" autocapitalize="none"
      spellcheck="false" required value="' . h($nume) . '"' . ($nume === '' ? ' autofocus' : '') . '></span>
    <label class="m-eticheta" for="parola">Parolă</label>
    <span class="m-camp"><input id="parola" name="parola" type="password" autocomplete="current-password" required'
      . ($nume !== '' ? ' autofocus' : '') . '></span>
    <label class="cont-bifa"><input type="checkbox" name="tine" value="1"' . ($tine ? ' checked' : '') . '>
      <span>Ține-mă minte 30 de zile</span></label>
    ' . ($greseala ? '<p class="m-mesaj rau">' . h($greseala) . '</p>' : '') . '
    <button type="submit" class="m-buton principal lat">Intră</button>
  </form>
  <p class="cont-nota">Pe un calculator care nu e al tău, lasă „Ține-mă minte” nebifat.</p>');
