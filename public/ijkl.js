/**
 * Tabul „ZEC 08–10”: băncile I, J, K, L (iterația din 26.12.2026), M (o singură felie) și N (bani comuni). Doar citește.
 *
 * Totul vine din `api/ijkl.php`, scris de executorul motor/ijkl.php la fiecare minut.
 * Pagina nu socotește nicio decizie. Nu are nimic în comun cu bot.js / lucru.js în afară
 * de comutarea taburilor (lucru.js cheamă window.ijklIncarca la deschiderea tabului).
 */
(function () {
  "use strict";

  var REGULI = {
    I: "ține cel mult 24 h; la 11 h iese dacă nu e cel puțin la intrare + 0,5 ATR",
    J: "ține cel mult 28 h; la 11 h iese dacă nu e cel puțin la intrare + 0,5 ATR",
    K: "ține 24 h, fără verificarea de la 11 h",
    L: "ține 28 h, fără verificarea de la 11 h",
    M: "o singură felie (08:00, fereastra 140′) cu toți banii; ține 30 h, fără verificare, fără SL",
    N: "ca I, dar cu bani comuni: fiecare intrare cumpără cu 1/7 din valoarea băncii, cât e USDC liber"
  };
  var COMISION = 0.00075;

  function $(id) { return document.getElementById(id); }
  function nr(x, z) {
    if (x === null || x === undefined || !isFinite(x)) return "—";
    return Number(x).toLocaleString("ro-RO", { minimumFractionDigits: z, maximumFractionDigits: z });
  }
  function proc(x, z) {
    if (x === null || x === undefined || !isFinite(x)) return "—";
    var f = Math.pow(10, (z === undefined ? 2 : z) + 2);
    x = Math.round(x * f) / f;
    return (x > 0 ? "+" : x < 0 ? "−" : "") + nr(Math.abs(x) * 100, z === undefined ? 2 : z) + "%";
  }
  function clasa(x) { return x > 0 ? "plus" : (x < 0 ? "minus" : ""); }
  function pretText(x) { return nr(x, 2); }
  function cand(ms, sec) {
    if (!ms) return "—";
    var o = { timeZone: "Europe/Bucharest", day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit" };
    if (sec) o.second = "2-digit";
    return new Date(ms).toLocaleString("ro-RO", o);
  }
  function oraNY(ms) {
    return new Date(ms).toLocaleString("ro-RO", { timeZone: "America/New_York", hour: "2-digit", minute: "2-digit" });
  }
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

  var date = null, cerere = false;

  function incarca() {
    if (cerere) return;
    cerere = true;
    fetch("/api/ijkl.php", { cache: "no-store" })
      .then(function (r) {
        if (r.status === 401) { location.href = "/login.php"; return new Promise(function () {}); }
        return r.json();
      })
      .then(function (d) {
        if (!d || !d.ok) throw new Error(d && d.eroare ? d.eroare : "răspuns neașteptat");
        date = d; banda(""); deseneaza();
      })
      .catch(function (e) { banda("Nu pot citi băncile I–N de pe server: " + e.message); })
      .finally(function () { cerere = false; });
  }
  window.ijklIncarca = incarca;

  function banda(t) { var b = $("x-banda"); if (b) { b.textContent = t; b.hidden = !t; } }

  function deseneaza() {
    if (!$("x-banci")) return;
    if (!date.pornit) {
      $("x-banci").textContent = "";
      $("x-banci").appendChild(el("p", "mic", "Băncile pornesc la prima rulare a executorului (cronul la minut), după migrație și deploy."));
      $("x-motor").textContent = "Executorul: n-a rulat încă.";
      return;
    }
    var m = date.motor;
    if (Date.now() - m.ultima_rulare > 4 * 60000) {
      banda("Executorul n-a mai rulat de " + deCand(m.ultima_rulare) + ". Intrările se recuperează după fapt, dar ieșirile întârzie.");
    } else if (m.rezultat === "eroare") {
      banda("Ultima rulare a executorului s-a terminat cu eroare: " + (m.detaliu || ""));
    }
    deseneazaBanci();
    deseneazaGrile();
    deseneazaTranzactii();
    $("x-motor").textContent = "Executorul: ultima rulare acum " + deCand(m.ultima_rulare) + " (" + m.rezultat + ")"
      + (m.detaliu ? " · " + m.detaliu : "") + (date.pret ? " · ZEC " + pretText(date.pret) : "");
  }

  function deseneazaBanci() {
    var c = $("x-banci");
    c.textContent = "";
    var b0 = date.banci[0];
    date.banci.forEach(function (b) {
      var k = el("div", "banca");
      var cap = el("div", "banca-cap");
      cap.appendChild(el("span", "banca-nume", "Banca " + b.banca));
      cap.appendChild(el("span", "banca-rand " + clasa(b.randament), proc(b.randament)));
      k.appendChild(cap);
      k.appendChild(el("p", "banca-regula", REGULI[b.banca] || ""));
      k.appendChild(el("div", "banca-valoare", nr(b.valoare, 2) + " USDC"));
      k.appendChild(el("div", "banca-dd", "cea mai mare scădere: " + nr(b.scadere_max * 100, 1) + "%"));
      k.appendChild(el("div", "banca-dd", b.felii === 1
        ? (b.in_pozitie ? "în ZEC" : b.armate ? "armată, așteaptă pragul" : "în USDC")
        : "în ZEC: " + b.in_pozitie + " din " + b.felii + " de felii" + (b.armate ? " · armate: " + b.armate : "")
          + (b.sarite_acum ? " · sărite (fără bani): " + b.sarite_acum : "")));
      if (b.comun && b.valoare) k.appendChild(el("div", "banca-dd", "în ZEC acum: " + nr(b.in_zec, 2) + " USDC ("
        + nr(100 * b.in_zec / b.valoare, 0) + "% din bancă)"));
      k.appendChild(el("div", "banca-dd", b.vanzari
        ? b.vanzari + " tranzacții încheiate, " + b.pozitive + " pe plus, în medie " + proc(b.medie_pe_tranzactie)
          + (b.nu_merge ? " · " + b.nu_merge_iesiri + " ieșite la 11 h" : "")
        : "nicio tranzacție încheiată încă"));
      if (b.dobanda > 0.005) k.appendChild(el("div", "banca-dd", "dobândă pe USDC încasată: " + nr(b.dobanda, 2) + " USDC"));
      if (b0 && b.pornita_la - b0.pornita_la > 3600000) {         // pornită mai târziu decât celelalte (M)
        k.appendChild(el("div", "banca-dd", "pornită pe " + cand(b.pornita_la) + (b.pret_pornire && date.pret
          ? "; ZEC ținut de atunci: " + proc(date.pret / b.pret_pornire - 1) : "")));
      }
      c.appendChild(k);
    });
    $("x-pornire").textContent = b0
      ? "Pornite pe " + cand(b0.pornita_la) + (date.pret_pornire && date.pret
          ? ". ZEC ținut de atunci: " + proc(date.pret / date.pret_pornire - 1) + " (de la " + pretText(date.pret_pornire)
            + " la " + pretText(date.pret) + ")." : ".")
      : "";
  }

  function deseneazaGrile() {
    var c = $("x-grile");
    c.textContent = "";
    Object.keys(date.felii).sort().forEach(function (banca) {
      var bloc = el("div", "x-grila-bloc");
      bloc.appendChild(el("div", "x-grila-titlu", "Banca " + banca));
      var t = el("table", "x-grila");
      var cap = el("tr");
      cap.appendChild(el("th", "", ""));
      var ferestre = [];
      date.felii[banca].forEach(function (f) { if (ferestre.indexOf(f.fereastra) < 0) ferestre.push(f.fereastra); });
      ferestre.sort(function (a, b) { return a - b; }).forEach(function (w) { cap.appendChild(el("th", "", w + "′")); });
      t.appendChild(cap);
      var randuri = {};
      date.felii[banca].forEach(function (f) { (randuri[f.armare] = randuri[f.armare] || []).push(f); });
      Object.keys(randuri).sort().forEach(function (ora) {
        var tr = el("tr");
        tr.appendChild(el("th", "", ora));
        randuri[ora].forEach(function (f) {
          var td = el("td");
          var p = el("span", "x-patrat " + (f.stare === "pozitie" ? "x-poz" : f.stare === "armat" ? "x-armat"
            : f.stare === "sarita" ? "x-fantoma" : "x-liber"));
          var titlu = banca + " · armare " + f.armare + " NY · fereastra " + f.fereastra + " min · valoare " + nr(f.valoare, 2) + " USDC";
          if (f.stare === "pozitie") {
            titlu += "\nîn ZEC de la " + cand(f.intrat_la) + ", intrat la " + pretText(f.pret_intrare)
              + " (acum " + proc(f.acum_fata_de_intrare) + ")"
              + (f.verificare_la ? "\nverificarea de la 11 h: " + cand(f.verificare_la) + ", rămâne peste " + pretText(f.nivel_verificare) : "")
              + "\niese cel târziu la " + cand(f.iese_la);
            if (f.acum_fata_de_intrare !== null) p.classList.add(f.acum_fata_de_intrare >= 0 ? "x-sus" : "x-jos");
          } else if (f.stare === "sarita") {
            titlu += "\nsemnal la " + cand(f.intrat_la) + ", dar fără USDC liber: tranzacție sărită; felia își urmează semnalul"
              + " fără bani până la " + cand(f.iese_la);
          } else if (f.stare === "armat") {
            titlu += "\narmată: referința " + pretText(f.p0) + "; cumpără peste " + pretText(f.sus) + ", renunță sub "
              + pretText(f.jos) + "\npragurile contează de la " + oraNY(f.de_la) + " până la " + oraNY(f.pana_la) + " (ora NY)";
          } else {
            titlu += "\nliberă: așteaptă armarea de mâine";
          }
          p.title = titlu;
          td.appendChild(p);
          tr.appendChild(td);
        });
        t.appendChild(tr);
      });
      bloc.appendChild(t);
      var az = (date.armari_azi || {})[banca] || {};
      var parti = [];
      if (az.intrare) parti.push(az.intrare + " intrări");
      if (az.renunt) parti.push(az.renunt + " renunțări");
      if (az.nimic) parti.push(az.nimic + " fără prag");
      if (az.sarit) parti.push(az.sarit + " sărite (fără bani)");
      if (az.in_fereastra) parti.push(az.in_fereastra + " în fereastră");
      bloc.appendChild(el("div", "mic", parti.length ? "azi: " + parti.join(", ") : "azi: nicio armare încă"));
      c.appendChild(bloc);
    });
  }

  function deseneazaTranzactii() {
    var t = $("x-tranzactii");
    t.textContent = "";
    if (!date.tranzactii.length) {
      var tr0 = el("tr"); var td0 = el("td", "gol", "Încă nicio tranzacție."); td0.colSpan = 9; tr0.appendChild(td0); t.appendChild(tr0);
    }
    date.tranzactii.forEach(function (x) {
      var f = (date.felii[x.banca] || [])[x.felie] || {};
      var tr = el("tr");
      tr.appendChild(el("td", "cand", cand(x.moment, true)));
      tr.appendChild(el("td", "", x.banca));
      tr.appendChild(el("td", "", (f.armare || "?") + " / " + (f.fereastra || "?") + "′"));
      tr.appendChild(el("td", "", x.parte === "buy" ? "cumpără (prag atins)"
        : "vinde: " + (x.motiv === "nu merge" ? "nu merge la 11 h" : "a expirat timpul")));
      tr.appendChild(el("td", "nr", pretText(x.pret)));
      tr.appendChild(el("td", "nr", x.pret_simulare === null ? "—" : pretText(x.pret_simulare)));
      var d = x.pret_simulare ? (x.parte === "buy" ? 1 - x.pret / x.pret_simulare : x.pret / x.pret_simulare - 1) : null;
      tr.appendChild(el("td", "nr " + clasa(d), proc(d, 3)));
      tr.appendChild(el("td", "nr " + clasa(x.net), x.net === null ? "" : proc(x.net)));
      tr.appendChild(el("td", "mic", x.nota || ""));
      t.appendChild(tr);
    });
    var c = date.cost || {};
    var p = [];
    if (c.buy && c.buy.n) p.push("la cumpărare " + proc(c.buy.medie, 3) + " (" + c.buy.n + ")");
    if (c.sell && c.sell.n) p.push("la vânzare " + proc(c.sell.medie, 3) + " (" + c.sell.n + ")");
    $("x-cost").textContent = p.length
      ? "„Față de simulare” = prețul real față de cel pe care l-ar fi folosit Sim13 (lumânări de 1m, cu 0,05% "
        + "alunecare presupusă); pozitiv = mai bine decât a presupus simularea. În medie: " + p.join(", ")
        + ". „Rezultat” = câștigul tranzacției după comisionul de " + nr(COMISION * 200, 2) + "% dus-întors."
      : "";
  }

  incarca();
  setInterval(function () {
    var tab = $("tab-ijkl");
    if (tab && !tab.hidden && !document.hidden) incarca();
  }, 30000);
})();
