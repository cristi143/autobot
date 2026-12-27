/**
 * Botul automat — pagina. Doar citește: botul nu primește comenzi de aici.
 *
 * Totul vine din `api/bot.php`, scris de motor o dată pe oră. Pagina nu
 * socotește nicio decizie — ar putea arăta ceva ce motorul n-a făcut.
 */
(function () {
  "use strict";

  /* Se schimbă LA FIECARE modificare din public/. `api/bot.php` o citește de pe
     disc, iar pagina compară: diferite = browserul rulează cod vechi din cache. */
  var VERSIUNE = "2026-12-27-intrare-automata-simpla";

  var REGULI = {
    A: "50% crypto (1/6 pe monedă), reechilibrare la abatere peste 5%",
    B: "ca A, plus excepția: după panică, moneda la 1/3 timp de 24 h",
    C: "pasivă: o treime în fiecare monedă la pornire, apoi nimic",
    D: "50% ZEC, 50% USDC, reechilibrare la abatere peste 5%",
    E: "30% ZEC, 70% USDC, reechilibrare la abatere peste 5%",
    F: "ca E, plus excepția: după panică pe ZEC, 55% timp de 24 h",
    G: "70% ZEC, 30% USDC, reechilibrare la abatere peste 5%, plus 3% dobândă pe an pe USDC",
    H: "0% ZEC; după panică pe ZEC, 100% timp de 24 h, apoi vinde tot. Fără stop."
  };
  var MONEDE_GRUP = { cos: ["BTCUSDC", "ETHUSDC", "ZECUSDC", "USDC"], zec: ["ZECUSDC", "USDC"], h: ["ZECUSDC", "USDC"] };
  var NUME = { BTCUSDC: "BTC", ETHUSDC: "ETH", ZECUSDC: "ZEC", USDC: "USDC" };

  var date = null;
  function $(id) { return document.getElementById(id); }

  /* ---------------------------------------------------------- formatare */

  function nr(x, z) {
    if (x === null || x === undefined || isNaN(x)) return "—";
    return Number(x).toLocaleString("ro-RO", { minimumFractionDigits: z, maximumFractionDigits: z });
  }
  function proc(x, z) {
    if (x === null || x === undefined || isNaN(x)) return "—";
    return (x > 0 ? "+" : "") + nr(x * 100, z === undefined ? 2 : z) + "%";
  }
  function clasa(x) { return x > 0 ? "plus" : (x < 0 ? "minus" : ""); }
  function pretText(x) { return nr(x, x >= 1000 ? 2 : (x >= 10 ? 2 : 4)); }

  // Orele: UTC în date, afișate în ora României, cu ziua.
  function cand(ms) {
    if (!ms) return "—";
    return new Date(ms).toLocaleString("ro-RO", {
      timeZone: "Europe/Bucharest", day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit"
    });
  }
  // Ora judecată e DESCHIDEREA lumânării; decizia s-a luat la închiderea ei.
  function oraInchiderii(ms) { return ms ? cand(ms + 3600000) : "—"; }
  function deCand(ms) {
    var s = Math.round((Date.now() - ms) / 1000);
    if (s < 90) return s + " secunde";
    var m = Math.round(s / 60);
    if (m < 90) return m + " minute";
    return Math.round(m / 60) + " ore";
  }

  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined) e.textContent = text;
    return e;
  }

  /* ---------------------------------------------------------- API */

  function ceruStarea() {
    fetch("/api/bot.php", { cache: "no-store" })
      .then(function (r) {
        if (r.status === 401) { location.href = "/login.php"; return new Promise(function () {}); }
        return r.json();
      })
      .then(function (d) {
        if (!d || !d.ok) throw new Error(d && d.eroare ? d.eroare : "răspuns neașteptat");
        date = d;
        deseneaza();
      })
      .catch(function (e) { arataBanda("Nu pot citi starea de pe server: " + e.message); });
  }

  function arataBanda(text) { var b = $("banda"); b.textContent = text; b.hidden = !text; }

  function bandaDeStare() {
    var p = [];
    if (date.versiune && date.versiune !== VERSIUNE) {
      p.push("Pagina din browser e mai veche decât cea de pe server (" + VERSIUNE + " față de "
           + date.versiune + "). Reîncarcă forțat: Ctrl+F5.");
    }
    var m = date.motor;
    if (!m) {
      p.push("Motorul n-a rulat niciodată — cronul orar e pornit?");
    } else if (Date.now() - m.ultima > 75 * 60 * 1000) {
      p.push("Motorul n-a mai rulat de " + deCand(m.ultima) + ". Cât timp nu rulează, orele se pierd.");
    } else if (m.rezultat === "eroare") {
      p.push("Ultima rulare a motorului s-a terminat cu eroare: "
           + (m.detaliu || "").split("\n").pop());
    }
    arataBanda(p.join(" · "));
  }

  /* ---------------------------------------------------------- desenarea */

  function deseneaza() {
    bandaDeStare();
    $("ultima-ora").textContent = oraInchiderii(date.ultima_ora);
    $("comision").textContent = nr(date.comision, 3);
    deseneazaBanci();
    deseneazaSemnal();
    deseneazaDecizii();
    deseneazaExceptii();
    deseneazaH();
    var m = date.motor;
    $("motor-linie").textContent = m
      ? "Motorul: ultima rulare acum " + deCand(m.ultima) + " (" + m.rezultat + ")"
        + (date.ore_pierdute ? " · ore pierdute de la pornire: " + date.ore_pierdute : " · nicio oră pierdută")
      : "Motorul: n-a rulat încă.";
  }

  function deseneazaBanci() {
    deseneazaGrup("cos", $("banci"), "Băncile pornesc la prima rulare a motorului.");
    deseneazaGrup("zec", $("banci-zec"), "Băncile pe ZEC pornesc la prima rulare a motorului de după instalare.");
    if ($("banci-h")) deseneazaGrup("h", $("banci-h"), "Banca H pornește la prima rulare a motorului de după deploy.");
  }

  function deseneazaGrup(grup, c, textGol) {
    c.textContent = "";
    var banci = date.banci.filter(function (b) { return (b.grup || "cos") === grup; });
    if (!banci.length) {
      c.appendChild(el("p", "mic", textGol));
      return;
    }
    var activ = {};   // "B|ZECUSDC" -> excepție activă
    date.exceptii.active.forEach(function (x) { activ[(x.banca || "B") + "|" + x.simbol] = true; });
    if (date.h && date.h.activa) activ["H|" + date.h.activa.simbol] = true;

    banci.forEach(function (b) {
      var k = el("div", "banca");
      var cap = el("div", "banca-cap");
      cap.appendChild(el("span", "banca-nume", "Banca " + b.banca));
      var r = b.valoare === null ? null : b.valoare / b.initial - 1;
      cap.appendChild(el("span", "banca-rand " + clasa(r), proc(r)));
      k.appendChild(cap);
      k.appendChild(el("p", "banca-regula", REGULI[b.banca] || ""));
      k.appendChild(el("div", "banca-valoare", nr(b.valoare, 2) + " USDC"));
      k.appendChild(el("div", "banca-dd", "cea mai mare scădere: " + nr(b.scadere_max * 100, 1) + "%"
                                         + " · de la " + cand(b.pornita)));
      if (b.dobanda !== null && b.dobanda !== undefined) {
        k.appendChild(el("div", "banca-dd", "dobândă pe USDC până acum: " + nr(b.dobanda, 2) + " USDC"));
      }
      if (b.ponderi) {
        var p = el("div", "ponderi");
        MONEDE_GRUP[grup].forEach(function (s) {
          var w = b.ponderi[s] || 0;
          var rand = el("div", "pondere");
          rand.appendChild(el("span", "", NUME[s]));
          var bara = el("div", "bara-p" + (s === "USDC" ? " usdc" : "")
                               + (activ[b.banca + "|" + s] ? " exc" : ""));
          var u = el("span"); u.style.width = Math.max(0, Math.min(100, w * 100)) + "%";
          bara.appendChild(u);
          rand.appendChild(bara);
          rand.appendChild(el("span", "nr", nr(w * 100, 1) + "%"));
          p.appendChild(rand);
        });
        k.appendChild(p);
      }
      c.appendChild(k);
    });
  }

  function deseneazaSemnal() {
    var t = $("semnal");
    t.textContent = "";
    var chei = Object.keys(date.semnal);
    if (!chei.length) {
      var tr0 = el("tr"); var td0 = el("td", "gol", "—"); td0.colSpan = 5; tr0.appendChild(td0); t.appendChild(tr0);
      return;
    }
    ["BTCUSDC", "ETHUSDC", "ZECUSDC"].forEach(function (m) {
      var s = date.semnal[m];
      if (!s) return;
      var tr = el("tr");
      tr.appendChild(el("td", "", NUME[m]));
      tr.appendChild(el("td", "nr", pretText(s.pret)));
      var tdR = el("td");
      var rang = el("div", "rang");
      var bara = el("div", "bara-p" + (s.rang >= 0.8 ? " peste" : ""));
      var u = el("span"); u.style.width = (s.rang * 100) + "%";
      bara.appendChild(u);
      rang.appendChild(bara);
      rang.appendChild(el("span", "mic", nr(s.rang * 100, 0) + "%"));
      tdR.appendChild(rang);
      tr.appendChild(tdR);
      tr.appendChild(el("td", "nr " + clasa(s.r24), proc(s.r24, 1)));
      var stare;
      var exc = date.exceptii.active.filter(function (x) { return x.simbol === m; })
        .sort(function (a, b) { return (a.banca || "B") < (b.banca || "B") ? -1 : 1; })
        .map(function (x) { return (x.banca || "B") + " până la " + cand(x.expira + 3600000); });
      if (exc.length) stare = el("span", "stare-semnal", "excepție activă: " + exc.join(" · "));
      else if (s.semnal) stare = el("span", "stare-semnal", "SEMNAL");
      else stare = el("span", "mic", s.rang >= 0.8 ? "agitat, dar în creștere" : "liniștit");
      var tdS = el("td"); tdS.appendChild(stare); tr.appendChild(tdS);
      t.appendChild(tr);
    });
  }

  function deseneazaDecizii() {
    randuriDecizii($("decizii"), date.tranzactii);
    $("cost-executie").textContent = textCost(date.cost_executie);
  }

  function randuriDecizii(t, lista) {
    t.textContent = "";
    if (!lista.length) {
      var tr0 = el("tr"); var td0 = el("td", "gol", "Încă nimic."); td0.colSpan = 5; tr0.appendChild(td0); t.appendChild(tr0);
    }
    lista.forEach(function (x) {
      var tr = el("tr");
      tr.appendChild(el("td", "cand", oraInchiderii(x.ora)));
      tr.appendChild(el("td", "", x.motiv));
      tr.appendChild(el("td", "nr", nr(x.valoare, 2)));
      tr.appendChild(el("td", "nr", pretText(x.pret)));
      // pozitiv = mai prost decât simularea
      var d = x.cantitate > 0 ? x.pret / x.pret_simulare - 1 : 1 - x.pret / x.pret_simulare;
      tr.appendChild(el("td", "nr " + clasa(-d), proc(-d, 3)));
      t.appendChild(tr);
    });
  }

  function textCost(c) {
    return c && c.n
      ? "„Față de simulare” = cât de bine ai executat față de închiderea orei, prețul pe care l-ar fi "
        + "folosit simularea (pozitiv = mai bine). Media pe " + c.n + " tranzacții: " + proc(c.medie === null ? null : -c.medie, 3) + "."
      : "";
  }

  function deseneazaExceptii() {
    var e = date.exceptii;
    var pb = e.pe_banca || {};
    var parti = [];
    ["B", "F"].forEach(function (b) {
      if (pb[b] && pb[b].numar) {
        parti.push("Banca " + b + ": " + pb[b].numar + " excepții încheiate, moneda a făcut în medie "
                   + proc(pb[b].medie_bruta) + " în cele 24 h.");
      }
    });
    $("exceptii-rezumat").textContent = parti.length
      ? parti.join(" ") + " Brut, înainte de comision. Din testele istorice: aproximativ +0,4% pe coș "
        + "și +1,1% pe ZEC, cu o marjă de eroare mai mare decât efectul — câteva zeci de excepții nu spun încă nimic."
      : "";
    var t = $("exceptii");
    if (!e.inchise.length) return;
    t.textContent = "";
    e.inchise.forEach(function (x) {
      var tr = el("tr");
      tr.appendChild(el("td", "", x.banca || "B"));
      tr.appendChild(el("td", "", NUME[x.simbol]));
      tr.appendChild(el("td", "cand", oraInchiderii(x.pornita)));
      tr.appendChild(el("td", "cand", oraInchiderii(x.inchisa)));
      tr.appendChild(el("td", "nr " + clasa(x.rezultat_brut), proc(x.rezultat_brut)));
      t.appendChild(tr);
    });
  }

  /* ---------------------------------------------------------- banca H (tabul „Panică”) */

  function deseneazaH() {
    if (!$("h-stare")) return;   // pagină veche din cache, fără tabul H
    var h = date.h || { activa: null, inchise: [], statistica: { numar: 0 }, tranzactii: [], cost_executie: null };
    var s = date.semnal.ZECUSDC;
    var porn = date.banci.some(function (b) { return b.banca === "H"; });

    $("h-ora").textContent = date.ultima_ora ? "ora judecată: " + oraInchiderii(date.ultima_ora) : "";
    var stare = $("h-stare"), det = $("h-detaliu");
    stare.className = "h-stare";
    if (h.activa) {
      var iese = h.activa.expira + 3600000;
      var ore = Math.round((iese - Date.now()) / 3600000);
      stare.textContent = "În ZEC, cu tot capitalul";
      stare.className = "h-stare stare-semnal";
      det.textContent = "intrat la " + oraInchiderii(h.activa.pornita) + ", ZEC " + pretText(h.activa.pret_pornire)
        + " · vinde tot la " + cand(iese) + (ore > 0 ? " (peste ~" + ore + " h)" : "")
        + (s ? " · la ultima oră ZEC " + pretText(s.pret) + " (" + proc(s.pret / h.activa.pret_pornire - 1, 1) + " față de intrare)" : "");
    } else if (porn) {
      stare.textContent = "Pe USDC, așteaptă semnalul";
      det.textContent = h.inchise.length ? "ultima ieșire: " + oraInchiderii(h.inchise[0].inchisa) : "nicio intrare încă";
    } else {
      stare.textContent = "Încă nepornită";
      det.textContent = "Pornește la prima rulare a motorului de după deploy.";
    }

    var c = $("h-semnal");
    c.textContent = "";
    if (s) {
      var r1 = el("div", "h-semnal-rand");
      r1.appendChild(el("span", "mic", "Agitația pe 24 h"));
      var rang = el("div", "rang");
      var bara = el("div", "bara-p" + (s.rang >= 0.8 ? " peste" : ""));
      var u = el("span"); u.style.width = (s.rang * 100) + "%";
      bara.appendChild(u);
      rang.appendChild(bara);
      rang.appendChild(el("span", "mic", nr(s.rang * 100, 0) + "%"));
      r1.appendChild(rang);
      c.appendChild(r1);
      var r2 = el("div", "h-semnal-rand");
      r2.appendChild(el("span", "mic", "ZEC în 24 h"));
      r2.appendChild(el("span", clasa(s.r24), proc(s.r24, 1)));
      c.appendChild(r2);
      var r3 = el("div", "h-semnal-rand");
      r3.appendChild(el("span", "mic", "Semnal de panică"));
      r3.appendChild(s.semnal ? el("span", "stare-semnal", "DA")
                              : el("span", "", s.rang >= 0.8 ? "nu: agitat, dar în creștere" : "nu: liniștit"));
      c.appendChild(r3);
    }

    var st = h.statistica || { numar: 0 };
    $("h-rezumat").textContent = st.numar
      ? st.numar + (st.numar === 1 ? " intrare încheiată" : " intrări încheiate") + ": ZEC a făcut în medie "
        + proc(st.medie) + " în cele 24 h" + (st.abatere !== null ? " (abatere " + nr(st.abatere * 100, 1) + "%"
        + (st.t !== null ? ", t " + nr(st.t, 1) : "") + ")" : "") + ", " + st.pozitive + " pe plus. Brut, înainte de "
        + "comision și spread. Din simulare: în medie +1,2%, cu abatere de 8% (pe 2026: +0,7%); la câteva zeci de intrări, marja e mai mare decât efectul."
      : "";
    var t = $("h-intrari");
    if (h.inchise.length) {
      t.textContent = "";
      h.inchise.forEach(function (x) {
        var tr = el("tr");
        tr.appendChild(el("td", "cand", oraInchiderii(x.pornita)));
        tr.appendChild(el("td", "cand", oraInchiderii(x.inchisa)));
        tr.appendChild(el("td", "nr", pretText(x.pret_pornire)));
        tr.appendChild(el("td", "nr", pretText(x.pret_inchidere)));
        tr.appendChild(el("td", "nr " + clasa(x.rezultat_brut), proc(x.rezultat_brut)));
        t.appendChild(tr);
      });
    }
    randuriDecizii($("h-decizii"), h.tranzactii || []);
    $("h-cost-executie").textContent = textCost(h.cost_executie);
  }

  ceruStarea();
  setInterval(ceruStarea, 60000);
  document.addEventListener("visibilitychange", function () { if (!document.hidden) ceruStarea(); });
})();
