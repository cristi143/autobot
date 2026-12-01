/**
 * Tabul „Lucru" — versiunea nouă, la care lucrăm. Plus comutarea între taburi.
 *
 * Deocamdată arată doar prețul ZEC, citit direct de browser de la Binance
 * (API public, fără chei). Băncile A–G rămân în tabul al doilea, neatinse;
 * motorul lor rulează din cron, indiferent ce tab e deschis.
 */
(function () {
  "use strict";

  function $(id) { return document.getElementById(id); }

  /* ---------------------------------------------------------- taburi */

  // Adresa folosește #bancile, nu #banci: există un element cu id="banci", iar
  // browserul ar sări direct la el, cu bara de sus ieșită din ecran.
  var TABURI = { lucru: "tab-lucru", bancile: "tab-banci" };
  var BUTOANE = { lucru: "buton-lucru", bancile: "buton-banci" };

  function alegeTab(nume, scrieAdresa) {
    if (!TABURI[nume]) nume = "lucru";
    Object.keys(TABURI).forEach(function (t) {
      $(TABURI[t]).hidden = t !== nume;
      $(BUTOANE[t]).setAttribute("aria-selected", t === nume ? "true" : "false");
    });
    document.body.classList.toggle("pe-lucru", nume === "lucru");
    // #bancile în adresă: reîncărcarea paginii rămâne pe același tab
    if (scrieAdresa) history.replaceState(null, "", nume === "lucru" ? location.pathname : "#bancile");
  }

  $("buton-lucru").addEventListener("click", function () { alegeTab("lucru", true); });
  $("buton-banci").addEventListener("click", function () { alegeTab("bancile", true); });
  window.addEventListener("hashchange", function () { alegeTab(location.hash.slice(1), false); });
  alegeTab(location.hash.slice(1), false);

  /* ---------------------------------------------------------- prețul ZEC */

  var URL_PRET = "https://api.binance.com/api/v3/ticker/24hr?symbol=ZECUSDC";

  function nr(x, z) {
    return Number(x).toLocaleString("ro-RO", { minimumFractionDigits: z, maximumFractionDigits: z });
  }

  function cerePretul() {
    fetch(URL_PRET, { cache: "no-store" })
      .then(function (r) { if (!r.ok) throw new Error("Binance a răspuns " + r.status); return r.json(); })
      .then(function (d) {
        var pret = parseFloat(d.lastPrice), sch = parseFloat(d.priceChangePercent);
        if (!isFinite(pret)) throw new Error("răspuns neașteptat");
        $("pret-zec").textContent = nr(pret, 2) + " USDC";
        var e = $("pret-24h");
        e.textContent = (sch > 0 ? "+" : "") + nr(sch, 2) + "% în 24 h";
        e.className = sch > 0 ? "plus" : (sch < 0 ? "minus" : "");
        $("pret-interval").textContent = "min " + nr(parseFloat(d.lowPrice), 2)
                                       + " · max " + nr(parseFloat(d.highPrice), 2);
        $("pret-cand").textContent = new Date().toLocaleTimeString("ro-RO", { timeZone: "Europe/Bucharest" });
        $("pret-eroare").hidden = true;
      })
      .catch(function (err) {
        var e = $("pret-eroare");
        e.textContent = "Nu pot citi prețul de la Binance: " + err.message + ". Reîncerc în 10 secunde.";
        e.hidden = false;
      });
  }

  cerePretul();
  setInterval(function () { if (!document.hidden) cerePretul(); }, 10000);
  document.addEventListener("visibilitychange", function () { if (!document.hidden) cerePretul(); });
})();
