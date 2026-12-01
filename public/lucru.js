/**
 * Tabul „Lucru" — versiunea nouă, la care lucrăm. Plus comutarea între taburi.
 *
 * Banca manuală: 1000 USDC fictivi, ZEC cumpărat și vândut de mână. Ordinele
 * le execută serverul (`api/manual.php`), la prețul luat de el de la Binance în
 * clipa ordinului. Prețul afișat aici e citit de browser direct de la Binance și
 * servește doar la estimări.
 *
 * Băncile A–G rămân în tabul al doilea, neatinse; motorul lor rulează din cron,
 * indiferent ce tab e deschis.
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

  /* ---------------------------------------------------------- banca manuală */

  var URL_CARTE = "https://api.binance.com/api/v3/ticker/bookTicker?symbol=ZECUSDC";
  var MINIM = 1;                       // USDC, ca pe server

  var stare = null;                    // ce a întors api/manual.php
  var carte = null;                    // { bid, ask, cand }
  var parte = "buy";
  var procent = null;                  // 25/50/75/100 când e ales un buton, altfel null
  var trimite = false;

  function nr(x, z) {
    if (x === null || x === undefined || !isFinite(x)) return "—";
    return Number(x).toLocaleString("ro-RO", { minimumFractionDigits: z, maximumFractionDigits: z });
  }
  function semn(x, z) { return (x > 0 ? "+" : x < 0 ? "−" : "") + nr(Math.abs(x), z); }
  function clasa(x) { return x > 0.004 ? "plus" : (x < -0.004 ? "minus" : ""); }
  function zecText(x) { return nr(x, x >= 100 ? 2 : 4); }
  function cand(ms) {
    return new Date(ms).toLocaleString("ro-RO", { timeZone: "Europe/Bucharest",
      day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit", second: "2-digit" });
  }
  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined) e.textContent = text;
    return e;
  }
  /** „1.234,5” sau „1234.5” → 1234.5; gol sau greșit → NaN */
  function citesteSuma(t) {
    t = String(t).replace(/\s/g, "");
    if (!t) return NaN;
    if (t.indexOf(",") >= 0) t = t.replace(/\./g, "").replace(",", ".");
    return /^\d*\.?\d*$/.test(t) ? parseFloat(t) : NaN;
  }

  /* ---- server ---- */

  function ceresStarea() {
    fetch("/api/manual.php", { cache: "no-store" })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) throw new Error(d && d.eroare ? d.eroare : "răspuns neașteptat");
        stare = d; $("m-eroare").hidden = true; deseneaza();
      })
      .catch(function (e) { var x = $("m-eroare"); x.textContent = "Banca manuală: " + e.message; x.hidden = false; });
  }

  function cerePretul() {
    fetch(URL_CARTE, { cache: "no-store" })
      .then(function (r) { if (!r.ok) throw new Error("HTTP " + r.status); return r.json(); })
      .then(function (d) {
        var bid = parseFloat(d.bidPrice), ask = parseFloat(d.askPrice);
        if (!(bid > 0) || !(ask >= bid)) throw new Error("preț invalid");
        carte = { bid: bid, ask: ask, cand: Date.now() };
        $("m-viu").className = "m-viu pornit";
        deseneaza();
      })
      .catch(function () { $("m-viu").className = "m-viu"; });
  }

  /* ---- desen ---- */

  function deseneaza() {
    deseneazaSumar();
    deseneazaOrdin();
    deseneazaIstoric();
  }

  function deseneazaSumar() {
    if (!stare) return;
    var b = stare.banca, p = stare.pozitie;
    var bid = carte ? carte.bid : null;
    var valZec = bid === null ? null : b.zec * bid;
    var total = valZec === null ? (b.zec > 0 ? null : b.usdc) : b.usdc + valZec;

    $("m-total").textContent = nr(total, 2);
    var pnl = $("m-pnl");
    pnl.textContent = "";
    if (total !== null) {
      var d = total - b.initial;
      pnl.className = "m-pnl " + clasa(d);
      pnl.appendChild(document.createTextNode(semn(d, 2) + " USDC · " + semn(d / b.initial * 100, 2) + "%"));
      pnl.appendChild(el("span", "m-sub", "de la " + nr(b.initial, 0) + " USDC"));
    }

    var wz = total ? (valZec || 0) / total : 0;
    $("m-alocare-zec").style.width = (wz * 100).toFixed(1) + "%";
    $("m-pondere-zec").textContent = nr(wz * 100, 0) + "%";
    $("m-pondere-usdc").textContent = nr((1 - wz) * 100, 0) + "%";

    $("m-usdc").textContent = nr(b.usdc, 2);
    $("m-zec").textContent = b.zec > 0 ? zecText(b.zec) : "0";
    $("m-zec-val").textContent = b.zec > 0 && valZec !== null ? "≈ " + nr(valZec, 2) + " USDC" : "";
    $("m-mediu").textContent = p.pret_mediu ? nr(p.pret_mediu, 2) : "—";
    var poz = $("m-poz"), pp = $("m-poz-proc");
    if (b.zec > 0 && valZec !== null && p.cost > 0) {
      var r = valZec - p.cost;
      poz.textContent = semn(r, 2) + " USDC"; poz.className = clasa(r);
      pp.textContent = semn(r / p.cost * 100, 2) + "%";
    } else { poz.textContent = "—"; poz.className = ""; pp.textContent = ""; }

    $("m-nota").textContent = "Pornită pe " + new Date(b.pornita).toLocaleDateString("ro-RO", { timeZone: "Europe/Bucharest" })
      + ". Valoarea ZEC e socotită la bid, fără comisionul de vânzare. Prețul mediu include comisionul de cumpărare.";
    $("m-comision-proc").textContent = nr(stare.comision, 3);
  }

  /** Ce s-ar întâmpla acum: { cheltuit|vandut, primesti, comision, eroare } */
  function estimare() {
    if (!stare) return { eroare: "" };
    var b = stare.banca, f = stare.comision / 100;
    var disponibil = parte === "buy" ? b.usdc : (carte ? b.zec * carte.bid : null);
    var suma = procent !== null && disponibil !== null ? disponibil * procent / 100 : citesteSuma($("m-suma").value);
    var e = { disponibil: disponibil, suma: suma };
    if (!carte) { e.eroare = ""; return e; }
    if (!isFinite(suma) || suma <= 0) { e.eroare = isNaN(suma) && $("m-suma").value.trim() ? "Sumă greșită." : ""; return e; }
    var tot = procent === 100;
    if (suma > disponibil + 0.01) { e.eroare = "Ai doar " + nr(disponibil, 2) + " USDC " + (parte === "buy" ? "disponibili." : "în ZEC."); return e; }
    if (suma > disponibil) { suma = disponibil; tot = true; }
    if (suma < MINIM && !(parte === "sell" && tot)) { e.eroare = "Ordinul minim e " + nr(MINIM, 2) + " USDC."; return e; }
    if (parte === "buy") {
      var q = suma / (carte.ask * (1 + f));
      e.primesti = zecText(q) + " ZEC"; e.comision = suma - q * carte.ask;
    } else {
      e.primesti = nr(suma * (1 - f), 2) + " USDC"; e.comision = suma * f;
    }
    e.ok = true;
    return e;
  }

  function deseneazaOrdin() {
    var buy = parte === "buy";
    $("m-buy").classList.toggle("activ", buy);  $("m-buy").setAttribute("aria-selected", buy);
    $("m-sell").classList.toggle("activ", !buy); $("m-sell").setAttribute("aria-selected", !buy);
    $("m-pret-eticheta").textContent = buy ? "Preț de cumpărare (ask)" : "Preț de vânzare (bid)";
    $("m-pret").textContent = carte ? nr(buy ? carte.ask : carte.bid, 2) : "—";
    $("m-disp-eticheta").textContent = buy ? "Disponibil" : "Poziția ta";
    $("m-primesti-eticheta").textContent = buy ? "Primești ≈" : "Primești ≈ (după comision)";

    var e = estimare();
    // la un procent ales, câmpul arată suma corespunzătoare, la prețul de acum
    if (procent !== null && isFinite(e.suma)) $("m-suma").value = nr(e.suma, 2).replace(/\./g, "");
    $("m-disp").textContent = e.disponibil === null || e.disponibil === undefined ? "—"
      : nr(e.disponibil, 2) + " USDC" + (!buy && stare ? " · " + zecText(stare.banca.zec) + " ZEC" : "");
    $("m-primesti").textContent = e.ok ? e.primesti : "—";
    $("m-comision").textContent = e.ok ? nr(e.comision, 2) + " USDC" : "—";

    var gol = !stare || (buy ? stare.banca.usdc < MINIM : !(stare.banca.zec > 0));
    Array.prototype.forEach.call($("m-procente").children, function (x) {
      x.classList.toggle("activ", procent !== null && +x.getAttribute("data-p") === procent);
      x.disabled = gol;
    });
    $("m-suma").parentNode.classList.toggle("gresit", !!e.eroare);
    if (e.eroare && !trimite) arataMesaj(e.eroare, "rau", true);
    else if (!trimite && $("m-mesaj").getAttribute("data-temporar") === "1") ascundeMesaj();

    var btn = $("m-executa");
    btn.className = "m-executa " + parte + (trimite ? " lucreaza" : "");
    btn.textContent = trimite ? "Se execută…" : (buy ? "Cumpără ZEC" : "Vinde ZEC");
    btn.disabled = trimite || !e.ok;
  }

  function deseneazaIstoric() {
    if (!stare) return;
    var t = $("m-tranzactii");
    t.textContent = "";
    if (!stare.tranzactii.length) {
      var tr0 = el("tr"), td0 = el("td", "m-gol", "Nicio tranzacție încă."); td0.colSpan = 7;
      tr0.appendChild(td0); t.appendChild(tr0);
    }
    stare.tranzactii.forEach(function (x) {
      var tr = el("tr");
      tr.appendChild(el("td", "cand", cand(x.moment)));
      var td = el("td"); td.appendChild(el("span", "m-tip " + x.parte, x.parte === "buy" ? "Cumpărare" : "Vânzare"));
      td.title = "Cerut: " + x.cerere; tr.appendChild(td);
      tr.appendChild(el("td", "nr", zecText(x.cantitate) + " ZEC"));
      tr.appendChild(el("td", "nr", nr(x.pret, 2)));
      tr.appendChild(el("td", "nr", nr(x.valoare, 2)));
      tr.appendChild(el("td", "nr", nr(x.comision, 2)));
      tr.appendChild(x.rezultat === null ? el("td", "nr m-sub", "—")
                                         : el("td", "nr " + clasa(x.rezultat), semn(x.rezultat, 2)));
      t.appendChild(tr);
    });
    var vanzari = stare.tranzactii.some(function (x) { return x.parte === "sell"; });
    var r = stare.pozitie.realizat;
    var re = $("m-realizat");
    re.textContent = vanzari ? "Profit realizat: " + semn(r, 2) + " USDC" : "";
    re.className = "m-sub " + (vanzari ? clasa(r) : "");
  }

  function arataMesaj(text, fel, temporar) {
    var m = $("m-mesaj");
    m.textContent = text; m.className = "m-mesaj " + fel; m.hidden = false;
    m.setAttribute("data-temporar", temporar ? "1" : "0");
  }
  function ascundeMesaj() { $("m-mesaj").hidden = true; }

  /* ---- ordinul ---- */

  function executa() {
    var e = estimare();
    if (!e.ok || trimite) return;
    var corp = procent !== null ? { parte: parte, mod: "procent", valoare: procent }
                                : { parte: parte, mod: "suma", valoare: citesteSuma($("m-suma").value) };
    trimite = true; ascundeMesaj(); deseneazaOrdin();
    fetch("/api/manual.php", {
      method: "POST", cache: "no-store",
      headers: { "Content-Type": "application/json", "X-Autobot-Ordin": "1" },
      body: JSON.stringify(corp)
    })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        trimite = false;
        if (!d || !d.ok) throw new Error(d && d.eroare ? d.eroare : "răspuns neașteptat");
        stare = d;
        var x = d.executat;
        procent = null; $("m-suma").value = "";
        deseneaza();
        arataMesaj((x.parte === "buy" ? "Cumpărat " : "Vândut ") + zecText(x.cantitate) + " ZEC la "
                   + nr(x.pret, 2) + " · comision " + nr(x.comision, 2) + " USDC", "bine", false);
      })
      .catch(function (err) {
        trimite = false; deseneazaOrdin();
        arataMesaj("Ordinul nu s-a executat: " + err.message, "rau", false);
      });
  }

  function alegeParte(p) {
    if (parte === p) return;
    parte = p; procent = null; $("m-suma").value = ""; ascundeMesaj(); deseneazaOrdin();
  }

  $("m-buy").addEventListener("click", function () { alegeParte("buy"); });
  $("m-sell").addEventListener("click", function () { alegeParte("sell"); });
  Array.prototype.forEach.call($("m-procente").children, function (x) {
    x.addEventListener("click", function () { procent = +x.getAttribute("data-p"); ascundeMesaj(); deseneazaOrdin(); });
  });
  $("m-suma").addEventListener("input", function () { procent = null; deseneazaOrdin(); });
  $("m-suma").addEventListener("keydown", function (ev) { if (ev.key === "Enter") executa(); });
  $("m-executa").addEventListener("click", executa);

  ceresStarea();
  cerePretul();
  setInterval(function () { if (!document.hidden) cerePretul(); }, 3000);
  setInterval(function () { if (!document.hidden) ceresStarea(); }, 30000);
  document.addEventListener("visibilitychange", function () {
    if (!document.hidden) { cerePretul(); ceresStarea(); }
  });
})();
