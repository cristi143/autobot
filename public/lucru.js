/**
 * Băncile manuale — CR (Cristi, banca 4) și AD (banca 6), câte 10.000 USDC — plus
 * comutarea taburilor. Banca CL (Claude, 5) a fost scoasă din pagină pe 07.12.2026.
 * Fiecare stăpân își poate reseta banca: 10.000 USDC, tranzacțiile șterse (POST `reset`).
 *
 * Toate se desenează din același șablon (#m-sablon); diferă banca și dacă se poate
 * scrie: doar contul stăpânului (BANCI) vede butoanele, celelalte sunt de citit.
 * Serverul refuză oricum scrierile din contul altcuiva.
 *
 * Ordinele „la piață" le execută `api/manual.php` pe loc, la prețul luat de server
 * de la Binance. TP, SL și cumpărarea la preț doar se înregistrează; le execută
 * `motor/manual.php`, din cron, la fiecare minut — și cu pagina închisă.
 * Prețul din pagină e citit de browser direct de la Binance și servește la estimări.
 *
 * Băncile A–G (tabul al treilea) nu au nicio legătură cu codul de aici.
 */
(function () {
  "use strict";

  function $(id) { return document.getElementById(id); }

  /* ---------------------------------------------------------- formatare */

  function nr(x, z) {
    if (x === null || x === undefined || !isFinite(x)) return "—";
    return Number(x).toLocaleString("ro-RO", { minimumFractionDigits: z, maximumFractionDigits: z });
  }
  function semn(x, z) { return (x > 0 ? "+" : x < 0 ? "−" : "") + nr(Math.abs(x), z); }
  function clasa(x) { return x > 0.004 ? "plus" : (x < -0.004 ? "minus" : ""); }
  function zecText(x) { return nr(x, x >= 100 ? 2 : 4); }
  function pretCamp(x) { return x === null || x === undefined ? "" : nr(x, 2).replace(/\./g, ""); }
  function cand(ms, cuSecunde) {
    var o = { timeZone: "Europe/Bucharest", day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit" };
    if (cuSecunde) o.second = "2-digit";
    return new Date(ms).toLocaleString("ro-RO", o);
  }
  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined) e.textContent = text;
    return e;
  }
  // Explicațiile: un „i” mic; textul apare la hover, la focus sau la click (click din nou / în afară = închis).
  function semnInfo(text) {
    var s = el("span", "m-info"); s.tabIndex = 0; s.setAttribute("role", "button"); s.setAttribute("aria-label", "Explicație");
    s.appendChild(el("span", "m-info-semn", "i"));
    var t = el("span", "m-info-text", text); t.setAttribute("role", "tooltip");
    s.appendChild(t);
    // pe ecran îngust, textul se mută la stânga cât să nu iasă din pagină
    function aseaza() {
      t.style.left = "";
      var w = document.documentElement.clientWidth, b = t.getBoundingClientRect();
      if (!b.width) return;
      var muta = Math.max(0, b.right - (w - 8));
      if (b.left - muta < 8) muta = b.left - 8;
      if (muta) t.style.left = (parseFloat(getComputedStyle(t).left) - muta) + "px";
    }
    s.addEventListener("mouseenter", aseaza);
    s.addEventListener("focus", aseaza);
    s.addEventListener("click", function (ev) {
      ev.preventDefault(); ev.stopPropagation();        // într-un <label>, click-ul nu mai mută cursorul în câmp
      var era = s.classList.contains("deschis");
      Array.prototype.forEach.call(document.querySelectorAll(".m-info.deschis"), function (x) { x.classList.remove("deschis"); });
      if (!era) { s.classList.add("deschis"); aseaza(); }
    });
    return s;
  }
  document.addEventListener("click", function () {
    Array.prototype.forEach.call(document.querySelectorAll(".m-info.deschis"), function (x) { x.classList.remove("deschis"); });
  });

  /** „1.234,5" sau „1234.5" → 1234.5; gol → null; greșit → NaN */
  function citeste(t) {
    t = String(t || "").replace(/\s/g, "");
    if (!t) return null;
    if (t.indexOf(",") >= 0) t = t.replace(/\./g, "").replace(",", ".");
    return /^\d*\.?\d*$/.test(t) && t !== "." ? parseFloat(t) : NaN;
  }

  var MINIM = 1;          // USDC, ca pe server
  var carte = null;       // { bid, ask } de la Binance, pentru toată pagina
  var miscare = null;     // { pct }: cât se mișcă ZEC pe oră, pentru trailing-ul sugerat
  var vederi = {};

  // Stăpânii, ca în api/manual.php (M_STAPAN); contul intrat îl pune index.php în bara de sus.
  var BANCI = { 4: { nume: "CR", stapan: "cristi", om: "Cristi" },
                6: { nume: "AD", stapan: "ad", om: "AD" } };
  var UTILIZATOR = ((document.querySelector(".cont-nume") || {}).textContent || "").trim().toLowerCase();

  /* ---------------------------------------------------------- server */

  function cere(banca, corp) {
    var opt = corp
      ? { method: "POST", cache: "no-store", body: JSON.stringify(corp),
          headers: { "Content-Type": "application/json", "X-Autobot-Ordin": "1" } }
      : { cache: "no-store" };
    return fetch("/api/manual.php" + (corp ? "" : "?banca=" + banca), opt)
      .then(function (r) { return r.status === 401 ? laIntrare() : r.json(); })
      .then(function (d) {
        if (!d || !d.ok) throw new Error(d && d.eroare ? d.eroare : "răspuns neașteptat");
        return d;
      });
  }

  /* ---------------------------------------------------------- o vedere de bancă */

  function Vedere(radacina, banca) {
    var info = BANCI[banca], editabila = info.stapan === UTILIZATOR;
    radacina.appendChild($("m-sablon").content.cloneNode(true));
    function r(n) { return radacina.querySelector('[data-r="' + n + '"]'); }

    var v = { banca: banca, stare: null };
    var parte = "buy", procent = null, trimite = false;
    var tpslMurdar = false;                      // utilizatorul a schimbat câmpurile TP/SL nesalvate
    var cump = { procent: 100, valori: {} };     // formularul de cumpărare la preț (păstrat între redesenări)
    var desenat = null;                          // starea după care s-au construit panourile automate
    var iaMurdar = false;                        // formularul intrării automate are schimbări nesalvate
    var iaSalvatLa = 0;                          // când s-a salvat procentul, pentru „✓ salvat”

    r("card-ordin").hidden = !editabila;
    r("reset-zona").hidden = !editabila;
    if (!editabila) radacina.querySelector(".m-grila").classList.add("o-coloana");
    r("automate-sub").textContent = editabila ? "" : "puse de " + info.om;
    if (editabila) radacina.querySelector(".m-automate .m-titlu").appendChild(semnInfo(
      "Se execută pe server, la fiecare minut, și cu pagina închisă."));

    /* ---- mesaje ---- */
    function mesaj(nume, text, fel, temporar) {
      var m = r(nume);
      if (!text) { m.hidden = true; return; }
      m.textContent = text; m.className = "m-mesaj " + fel; m.hidden = false;
      m.setAttribute("data-temporar", temporar ? "1" : "0");
    }

    /* ---- încărcarea ---- */
    v.incarca = function () {
      return cere(banca).then(function (d) { v.stare = d; r("eroare").hidden = true; v.deseneaza(); })
        .catch(function (e) { var x = r("eroare"); x.textContent = e.message; x.hidden = false; });
    };

    function trimiteLa(corp, unde) {
      corp.banca = banca;
      trimite = true; v.deseneaza();
      return cere(banca, corp).then(function (d) {
        trimite = false; v.stare = d; v.deseneaza();
        mesaj(unde, d.mesaj, "bine", false);
        return d;
      }).catch(function (e) {
        trimite = false; v.deseneaza();
        mesaj(unde, e.message, "rau", false);
        throw e;
      });
    }

    /* ---- resetarea ---- */
    function reseteaza() {
      if (trimite) return;
      var b = v.stare && v.stare.banca;
      var cate = v.stare ? v.stare.numar : 0;
      var ok = window.confirm("Resetezi banca " + info.nume + "?\n\n"
        + "Banca pornește de la zero: 10.000 USDC, 0 ZEC. Se ȘTERG definitiv toate cele "
        + cate + " tranzacții, TP/SL/trailing-ul și ordinele. Nu se poate anula."
        + (b && b.zec > 0 ? "\n\nAi acum " + zecText(b.zec) + " ZEC: dispar și ei, nu se vând." : ""));
      if (!ok) return;
      mesaj("mesaj-reset", "");
      tpslMurdar = false; iaMurdar = false; cump = { procent: 100, valori: {} }; procent = null; r("suma").value = "";
      desenat = null;
      trimiteLa({ actiune: "reset" }, "mesaj-reset").catch(function () {});
    }
    r("reset").addEventListener("click", reseteaza);

    /* ---- desen ---- */
    v.deseneaza = function () {
      if (!v.stare) return;
      pretZec(); sumar(); executor();
      r("reset").disabled = trimite;
      if (editabila) ordinPiata();
      // panourile automate se reconstruiesc doar când vine o stare nouă de la server;
      // la fiecare preț nou se actualizează doar indiciile
      if (desenat !== v.stare) { desenat = v.stare; panouTpSl(); panouCumpara(); panouIa(); istoric(); }
      else { actualizeazaIndicii(); actualizeazaCumpara(); actualizeazaCitire(); }
    };

    function valoare(b) {
      if (!carte) return b.zec > 0 ? null : b.usdc;
      return b.usdc + b.zec * carte.bid;
    }

    // prețul curent ZECUSDC, în capul paginii (ultimul preț, variația pe 24 h, bid/ask)
    function pretZec() {
      r("zec-viu").className = "m-viu" + (carte ? " pornit" : "");
      r("zec-pret").textContent = carte ? nr(carte.ultim, 2) : "—";
      var vr = r("zec-var");
      vr.textContent = carte && isFinite(carte.var24) ? semn(carte.var24, 2) + "% în 24 h" : "";
      vr.className = "m-zec-var " + (carte ? clasa(carte.var24 / 100) : "");
      // doar minimul și maximul pe 24 h (bid și ask se văd la ordin, unde contează)
      var det = r("zec-detalii");
      det.textContent = "";
      if (carte) {
        det.appendChild(document.createTextNode("min 24 h "));
        det.appendChild(el("span", "m-min24", nr(carte.min24, 2)));
        det.appendChild(document.createTextNode(" · max 24 h "));
        det.appendChild(el("span", "m-max24", nr(carte.max24, 2)));
      }
    }

    function sumar() {
      var s = v.stare, b = s.banca, p = s.pozitie;
      r("titlu").textContent = "Banca " + info.nume;
      var valZec = carte ? b.zec * carte.bid : null;
      var total = valoare(b);
      r("total").textContent = nr(total, 2);
      var pnl = r("pnl"); pnl.textContent = "";
      if (total !== null) {
        var d = total - b.initial;
        pnl.className = "m-pnl " + clasa(d);
        pnl.appendChild(document.createTextNode(semn(d, 2) + " USDC · " + semn(d / b.initial * 100, 2) + "%"));
        pnl.appendChild(el("span", "m-sub", "de la " + nr(b.initial, 0) + " USDC"));
      }
      var wz = total ? (valZec || 0) / total : 0;
      r("alocare").style.width = (wz * 100).toFixed(1) + "%";
      r("pondere-zec").textContent = nr(wz * 100, 0) + "%";
      r("pondere-usdc").textContent = nr((1 - wz) * 100, 0) + "%";
      r("usdc").textContent = nr(b.usdc, 2);
      r("zec").textContent = b.zec > 0 ? zecText(b.zec) : "0";
      r("zec-val").textContent = b.zec > 0 && valZec !== null ? "≈ " + nr(valZec, 2) + " USDC" : "";
      r("mediu").textContent = p.pret_mediu ? nr(p.pret_mediu, 2) : "—";
      var poz = r("poz"), pp = r("poz-proc");
      if (b.zec > 0 && valZec !== null && p.cost > 0) {
        var x = valZec - p.cost;
        poz.textContent = semn(x, 2) + " USDC"; poz.className = clasa(x);
        pp.textContent = semn(x / p.cost * 100, 2) + "%";
      } else { poz.textContent = "—"; poz.className = ""; pp.textContent = ""; }
      r("comision-proc").textContent = nr(s.comision, 3);
    }

    // Avertisment dacă executorul din cron nu mai rulează, cât timp are ceva de păzit.
    function executor() {
      var s = v.stare, b = s.banca;
      var arePaza = (b.zec > 0 && (b.tp !== null || b.sl !== null || !!b.trail)) || !!s.ordin;
      var vechi = b.verificat_pana === null ? Infinity : (s.acum - b.verificat_pana) / 60000;
      var x = r("executor");
      x.hidden = !(arePaza && vechi > 4);
      if (!x.hidden) {
        x.textContent = b.verificat_pana === null
          ? "Executorul automat n-a rulat încă: TP, SL și cumpărarea la preț nu se execută până nu pornește cronul lui."
          : "Executorul automat n-a mai verificat piața de " + Math.round(vechi) + " minute. Ordinele automate așteaptă; se judecă după fapt când repornește.";
      }
    }

    /* ---- ordinul la piață ---- */
    function estimare() {
      var b = v.stare.banca, f = v.stare.comision / 100;
      var disponibil = parte === "buy" ? b.usdc : (carte ? b.zec * carte.bid : null);
      var t = r("suma").value;
      var suma = procent !== null && disponibil !== null ? disponibil * procent / 100 : citeste(t);
      var e = { disponibil: disponibil, suma: suma };
      if (!carte) return e;
      if (suma === null || !(suma > 0)) { e.eroare = isNaN(suma) ? "Sumă greșită." : ""; return e; }
      var tot = procent === 100;
      if (suma > disponibil + 0.01) { e.eroare = "Ai doar " + nr(disponibil, 2) + " USDC " + (parte === "buy" ? "disponibili." : "în ZEC."); return e; }
      if (suma > disponibil) { suma = disponibil; tot = true; }
      if (suma < MINIM && !(parte === "sell" && tot)) { e.eroare = "Ordinul minim e " + nr(MINIM, 2) + " USDC."; return e; }
      if (parte === "buy") { var q = suma / (carte.ask * (1 + f)); e.primesti = zecText(q) + " ZEC"; e.comision = suma - q * carte.ask; }
      else { e.primesti = nr(suma * (1 - f), 2) + " USDC"; e.comision = suma * f; }
      e.ok = true;
      return e;
    }

    function ordinPiata() {
      var buy = parte === "buy", b = v.stare.banca;
      r("buy").classList.toggle("activ", buy); r("sell").classList.toggle("activ", !buy);
      r("pret-eticheta").textContent = buy ? "Preț de cumpărare (ask)" : "Preț de vânzare (bid)";
      r("pret").textContent = carte ? nr(buy ? carte.ask : carte.bid, 2) : "—";
      r("viu").className = "m-viu" + (carte ? " pornit" : "");
      r("disp-eticheta").textContent = buy ? "Disponibil" : "Poziția ta";
      r("primesti-eticheta").textContent = buy ? "Primești ≈" : "Primești ≈ (după comision)";
      var e = estimare();
      if (procent !== null && isFinite(e.suma)) r("suma").value = pretCamp(e.suma);
      r("disp").textContent = e.disponibil === null || e.disponibil === undefined ? "—"
        : nr(e.disponibil, 2) + " USDC" + (!buy ? " · " + zecText(b.zec) + " ZEC" : "");
      r("primesti").textContent = e.ok ? e.primesti : "—";
      r("comision").textContent = e.ok ? nr(e.comision, 2) + " USDC" : "—";
      var gol = buy ? b.usdc < MINIM : !(b.zec > 0);
      Array.prototype.forEach.call(r("procente").children, function (x) {
        x.classList.toggle("activ", procent !== null && +x.getAttribute("data-p") === procent);
        x.disabled = gol;
      });
      r("suma").parentNode.classList.toggle("gresit", !!e.eroare);
      if (e.eroare && !trimite) mesaj("mesaj", e.eroare, "rau", true);
      else if (!trimite && r("mesaj").getAttribute("data-temporar") === "1") mesaj("mesaj", "");
      var btn = r("executa");
      btn.className = "m-executa " + parte + (trimite ? " lucreaza" : "");
      btn.textContent = trimite ? "Se execută…" : (buy ? "Cumpără ZEC" : "Vinde ZEC");
      btn.disabled = trimite || !e.ok;
    }

    function executaPiata() {
      var e = estimare();
      if (!e.ok || trimite) return;
      var corp = procent !== null ? { actiune: "piata", parte: parte, mod: "procent", valoare: procent }
                                  : { actiune: "piata", parte: parte, mod: "suma", valoare: citeste(r("suma").value) };
      mesaj("mesaj", "");
      trimiteLa(corp, "mesaj").then(function () { procent = null; r("suma").value = ""; v.deseneaza(); }, function () {});
    }

    /* ---- TP / SL ---- */
    function campPret(eticheta, cheie, valoareInit, cls, unitate, explicatie) {
      var l = el("label", "m-auto-camp " + cls);
      var et = el("span", "m-auto-eticheta", eticheta);
      if (explicatie) et.appendChild(semnInfo(explicatie));
      l.appendChild(et);
      var c = el("span", "m-camp mic");
      var i = el("input"); i.type = "text"; i.inputMode = "decimal"; i.autocomplete = "off";
      i.placeholder = "nesetat"; i.setAttribute("data-c", cheie); i.value = pretCamp(valoareInit);
      c.appendChild(i); c.appendChild(el("span", "m-camp-unitate", unitate || "USDC"));
      l.appendChild(c);
      l.appendChild(el("span", "m-auto-indiciu"));
      return l;
    }

    // Trailing-ul: textul pentru citire și pragul la care ar porni cu valorile din formular.
    function textTrail(pct, activare, laOrdin) {
      return nr(pct, pct % 1 ? 2 : 0) + "% sub vârf" + (activare !== null ? ", pornește la " + nr(activare, 2)
                                                                          : laOrdin ? ", de la cumpărare" : ", pornit imediat");
    }
    function pragTrail(pct, activare) {
      var t = v.stare.banca.trail;
      if (t && t.varf !== null && (t.activare === activare || (t.activare !== null && activare !== null && Math.abs(t.activare - activare) < 1e-9))) {
        return { prag: t.varf * (1 - pct / 100), varf: t.varf, pornit: true };
      }
      if (!carte) return null;
      if (activare === null || carte.bid >= activare) return { prag: carte.bid * (1 - pct / 100), varf: carte.bid, pornit: true, nou: true };
      return { prag: activare * (1 - pct / 100), varf: activare, pornit: false };
    }

    // Ce înseamnă un prag pentru poziția de acum, pe trei rânduri: unde se vinde și % față de
    // intrare; câștigul net la vânzare; cât mai are prețul până acolo.
    // `pornire` = prețul de pornire al trailing-ului, nu o vânzare.
    function indiciuPrag(pret, pornire) {
      var s = v.stare, b = s.banca, p = s.pozitie, f = s.comision / 100;
      if (!(pret > 0) || !p.cost) return "";
      var net = b.zec * pret * (1 - f) - p.cost;
      var t = (pornire ? "pornește la " : "se vinde la ") + nr(pret, 2)
        + " (" + semn((pret / p.pret_mediu - 1) * 100, 2) + "% față de intrare)";
      if (!pornire) t += "\ncâștig: " + semn(net, 2);
      if (carte) t += "\n" + (pornire ? "distanța până la pornire: " : "distanța de vânzarea automată: ")
        + semn((pret / carte.bid - 1) * 100, 1) + "%";
      return t;
    }

    function panouTpSl() {
      var s = v.stare, b = s.banca, c = r("panou-tpsl");
      if (tpslMurdar && b.zec > 0) { actualizeazaIndicii(); return; }   // nu rescriem ce a scris utilizatorul
      c.textContent = "";
      var cap = el("div", "m-auto-titlu");
      var tit = el("span", "", "Take profit / Stop loss / Trailing");
      if (editabila) tit.appendChild(semnInfo("TP, SL și trailing-ul stau active deodată: primul prag atins vinde tot și le șterge "
        + "pe toate. Gol = nu face nimic. Se pun pe o poziție deschisă — sau le atașezi unui ordin de cumpărare la preț."));
      cap.appendChild(tit);
      var areTpSl = b.tp !== null || b.sl !== null || !!b.trail;
      cap.appendChild(el("span", "m-stare " + (b.zec > 0 && areTpSl ? "activ" : ""), b.zec > 0 ? (areTpSl ? "activ" : "nesetat") : "fără poziție"));
      c.appendChild(cap);

      if (!(b.zec > 0)) {
        c.appendChild(el("p", "m-auto-gol", editabila ? "Nu ai ZEC acum." : info.om + " nu are ZEC acum."));
        return;
      }
      if (!editabila) {
        c.appendChild(randCitire("Take profit", b.tp, "plus"));
        c.appendChild(randCitire("Stop loss", b.sl, "minus"));
        c.appendChild(randTrail(b.trail));
        return;
      }
      c.appendChild(recomandareRand(function () { return v.stare.pozitie.pret_mediu; }, s.comision / 100));
      c.appendChild(campPret("Take profit", "tp", b.tp, "tp", null,
        "Plafon: când ZEC urcă până aici, se vinde tot, chiar dacă trailing-ul ar fi lăsat câștigul să crească."));
      c.appendChild(campPret("Stop loss", "sl", b.sl, "sl", null,
        "Podea: pe scădere se vinde la cel mai sus dintre SL și pragul trailing-ului; "
        + "după ce pragul trailing-ului trece peste SL, SL-ul nu mai contează."));
      var dub = el("div", "m-auto-dublu");
      dub.appendChild(campPret("Trailing", "trail_pct", b.trail ? b.trail.pct : null, "tr", "%",
        "Stop care urcă după preț: se vinde tot când ZEC coboară cu X% sub cel mai mare preț atins; "
        + "pragul urcă odată cu vârful și nu coboară niciodată."));
      dub.appendChild(campPret("Pornește la (opțional)", "trail_activare", b.trail ? b.trail.activare : null, "ta", null,
        "Prețul de la care pornește trailing-ul. Gol = pornește de la prețul de acum."));
      c.appendChild(dub);
      var sug = sugestieTrail(true);
      c.appendChild(sug);
      var bifa = sug.querySelector('[data-c="trail_auto"]'), campTr = c.querySelector('[data-c="trail_pct"]');
      bifa.checked = !!(b.trail && b.trail.auto);
      campTr.readOnly = bifa.checked;
      // Bifat: câmpul ia valoarea sugerată și o ține la zi cât formularul e nesalvat;
      // după salvare, executorul de pe server o schimbă singur.
      function puneSugerat() {
        if (!bifa.checked || !miscare) return;
        var x = procentText(trailSugerat());
        if (campTr.value !== x) { campTr.value = x; tpslMurdar = true; actualizeazaIndicii(); }
      }
      sug.laSugestie = function () { if (tpslMurdar) puneSugerat(); };
      bifa.addEventListener("change", function () {
        tpslMurdar = true;
        campTr.readOnly = bifa.checked;
        puneSugerat();
        actualizeazaIndicii();
      });
      var btn = el("div", "m-auto-butoane");
      var salv = el("button", "m-buton principal", "Salvează"); salv.type = "button"; salv.setAttribute("data-c", "salveaza");
      btn.appendChild(salv);
      if (areTpSl) { var st = el("button", "m-buton", "Șterge tot"); st.type = "button"; st.setAttribute("data-c", "sterge"); btn.appendChild(st); }
      c.appendChild(btn);
      actualizeazaIndicii();

      Array.prototype.forEach.call(c.querySelectorAll("input"), function (i) {
        if (i.type === "checkbox") return;
        i.addEventListener("input", function () { tpslMurdar = true; actualizeazaIndicii(); });
        i.addEventListener("keydown", function (ev) { if (ev.key === "Enter") salveazaTpSl(); });
      });
      salv.addEventListener("click", salveazaTpSl);
      if (areTpSl) c.querySelector('[data-c="sterge"]').addEventListener("click", function () {
        tpslMurdar = false;
        trimiteLa({ actiune: "tpsl", tp: null, sl: null, trail_pct: null, trail_activare: null }, "mesaj-auto").catch(function () {});
      });
    }

    function randCitire(eticheta, pret, cls) {
      var d = el("div", "m-auto-citire");
      d.appendChild(el("span", "m-auto-eticheta", eticheta));
      d.appendChild(el("b", pret !== null ? cls : "", pret !== null ? nr(pret, 2) + " USDC" : "nesetat"));
      if (pret !== null) { d.setAttribute("data-pret", pret); d.appendChild(el("span", "m-auto-indiciu", indiciuPrag(pret))); }
      return d;
    }

    function randTrail(t) {
      var d = el("div", "m-auto-citire");
      d.appendChild(el("span", "m-auto-eticheta", "Trailing"));
      if (!t) { d.appendChild(el("b", "", "nesetat")); return d; }
      d.appendChild(el("b", "minus", textTrail(t.pct, t.activare) + (t.auto ? " · auto-update" : "")));
      if (t.prag !== null) {
        d.setAttribute("data-pret", t.prag);
        d.appendChild(el("span", "m-auto-indiciu", indiciuPrag(t.prag)));
      } else {
        d.appendChild(el("span", "m-auto-indiciu", "așteaptă să urce prețul la " + nr(t.activare, 2)));
      }
      return d;
    }

    function actualizeazaCitire() {
      Array.prototype.forEach.call(r("panou-tpsl").querySelectorAll(".m-auto-citire[data-pret]"), function (d) {
        d.querySelector(".m-auto-indiciu").textContent = indiciuPrag(+d.getAttribute("data-pret"));
      });
    }

    function actualizeazaIndicii() {
      var c = r("panou-tpsl");
      var act = citeste((c.querySelector('[data-c="trail_activare"]') || {}).value);
      Array.prototype.forEach.call(c.querySelectorAll(".m-auto-camp"), function (l) {
        var i = l.querySelector("input"), x = citeste(i.value), k = i.getAttribute("data-c"), t = "";
        if (k === "trail_pct") {
          var bun = x !== null && !isNaN(x) && x >= 0.1 && x <= 50;
          if (x === null) t = "";
          else if (!bun) t = "între 0,1% și 50%";
          else if (act !== null && isNaN(act)) t = "";
          else {
            var p = pragTrail(x, act);
            t = !p ? "" : p.pornit ? indiciuPrag(p.prag)
                                   : "pornește la " + nr(act, 2) + "; atunci pragul e " + nr(p.prag, 2) + ", apoi urcă după preț";
          }
          l.querySelector(".m-camp").classList.toggle("gresit", x !== null && !bun);
        } else if (k === "trail_activare") {
          t = x === null ? "" : (isNaN(x) ? "preț greșit" : indiciuPrag(x, true));
          l.querySelector(".m-camp").classList.toggle("gresit", isNaN(x));
        } else {
          t = x === null ? "" : (isNaN(x) ? "preț greșit" : indiciuPrag(x));
          l.querySelector(".m-camp").classList.toggle("gresit", isNaN(x));
        }
        l.querySelector(".m-auto-indiciu").textContent = t;
      });
      var salv = c.querySelector('[data-c="salveaza"]');
      if (salv) { salv.disabled = trimite || !tpslMurdar; salv.textContent = trimite ? "Se salvează…" : "Salvează"; }
    }

    function salveazaTpSl() {
      var c = r("panou-tpsl");
      var q = function (k) { return citeste(c.querySelector('[data-c="' + k + '"]').value); };
      var tp = q("tp"), sl = q("sl"), tpc = q("trail_pct"), tac = q("trail_activare");
      var auto = c.querySelector('[data-c="trail_auto"]').checked;
      if ([tp, sl, tpc, tac].some(function (x) { return x !== null && isNaN(x); })) { mesaj("mesaj-auto", "Număr greșit.", "rau", false); return; }
      if (tac !== null && tpc === null) { mesaj("mesaj-auto", "Activarea are nevoie și de distanța trailing-ului (%).", "rau", false); return; }
      if (auto && tpc === null) { mesaj("mesaj-auto", "Auto-update are nevoie de un trailing (%).", "rau", false); return; }
      trimiteLa({ actiune: "tpsl", tp: tp, sl: sl, trail_pct: tpc, trail_activare: tac, trail_auto: auto }, "mesaj-auto")
        .then(function () { tpslMurdar = false; desenat = null; if (document.activeElement) document.activeElement.blur(); v.deseneaza(); }, function () {});
    }

    /* ---- cumpărarea la preț ---- */
    function textOrdin(o) {
      return (o.tip === "limita" ? "Cumpără dacă prețul scade la " : "Cumpără dacă prețul urcă la ") + nr(o.pret, 2)
        + " · " + (o.mod === "procent" ? nr(o.valoare, 0) + "% din USDC" : nr(o.valoare, 2) + " USDC")
        + (o.tp !== null ? " · TP " + nr(o.tp, 2) : "") + (o.sl !== null ? " · SL " + nr(o.sl, 2) : "")
        + (o.trail_pct !== null && o.trail_pct !== undefined ? " · trailing " + textTrail(o.trail_pct, o.trail_activare, true) : "");
    }

    function panouCumpara() {
      var s = v.stare, c = r("panou-cumpara");
      c.textContent = "";
      var cap = el("div", "m-auto-titlu");
      var titC = el("span", "", "Cumpără la preț");
      if (editabila) titC.appendChild(semnInfo("Un ordin de cumpărare care așteaptă prețul: sub prețul de acum = limită "
        + "(cumpără la scădere), peste = stop (cumpără la spargere). Poți atașa TP, SL și trailing, care pornesc la cumpărare."));
      cap.appendChild(titC);
      cap.appendChild(el("span", "m-stare " + (s.ordin ? "activ" : ""), s.ordin ? "în așteptare" : "niciun ordin"));
      c.appendChild(cap);

      if (s.ordin) {
        var o = s.ordin;
        var box = el("div", "m-ordin-activ");
        box.appendChild(el("span", "m-tip-ordin " + o.tip, o.tip === "limita" ? "Limită" : "Stop"));
        box.appendChild(el("p", "", textOrdin(o)));
        var dist = carte ? (o.pret / carte.ask - 1) * 100 : null;
        box.appendChild(el("p", "m-sub", "Pus pe " + cand(o.creat) + (dist !== null ? " · la " + semn(dist, 2) + "% de prețul de acum" : "")));
        if (o.nota) box.appendChild(el("p", "m-nota-claude", o.nota));
        c.appendChild(box);
        if (editabila) {
          var an = el("button", "m-buton", "Anulează ordinul"); an.type = "button";
          an.addEventListener("click", function () { trimiteLa({ actiune: "anuleaza" }, "mesaj-auto").catch(function () {}); });
          c.appendChild(an);
        }
        return;
      }
      if (!editabila) {
        c.appendChild(el("p", "m-auto-gol", info.om + " nu are niciun ordin de cumpărare în așteptare."));
        var ult = (s.ordine_inchise || [])[0];
        if (ult) c.appendChild(el("p", "m-sub", "Ultimul: " + textOrdin(ult) + " — " + (ult.stare === "executat" ? "executat" : ult.motiv || "anulat")));
        return;
      }

      var p = campPret("Preț", "pret", null, "pret", null,
        "Sub prețul de acum = limită (cumpără la scădere); peste = stop (cumpără la spargere).");
      p.querySelector("input").placeholder = carte ? pretCamp(carte.ask) : "0,00";
      c.appendChild(p);
      var sumaL = el("label", "m-auto-camp");
      sumaL.appendChild(el("span", "m-auto-eticheta", "Cât cumpără"));
      var sc = el("span", "m-camp mic");
      var si = el("input"); si.type = "text"; si.inputMode = "decimal"; si.autocomplete = "off"; si.setAttribute("data-c", "suma");
      sc.appendChild(si); sc.appendChild(el("span", "m-camp-unitate", "USDC"));
      sumaL.appendChild(sc);
      c.appendChild(sumaL);
      var pr = el("div", "m-procente mic");
      [10, 25, 50, 75, 100].forEach(function (x) {
        var bt = el("button", "", x + "%"); bt.type = "button"; bt.setAttribute("data-p", x);
        bt.addEventListener("click", function () { cump.procent = x; si.value = ""; delete cump.valori.suma; actualizeazaCumpara(); });
        pr.appendChild(bt);
      });
      c.appendChild(pr);
      c.appendChild(recomandareRand(function () {
        var p = formularCumpara().pret;
        return p > 0 ? p * (1 + s.comision / 100) : null;        // cumpărarea plătește și ea comision
      }, s.comision / 100));
      var dub = el("div", "m-auto-dublu");
      dub.appendChild(campPret("TP (opțional)", "tp", null, "tp"));
      dub.appendChild(campPret("SL (opțional)", "sl", null, "sl"));
      c.appendChild(dub);
      var dt = el("div", "m-auto-dublu");
      dt.appendChild(campPret("Trailing (opțional)", "trail_pct", null, "tr", "%"));
      dt.appendChild(campPret("Pornește la (opțional)", "trail_activare", null, "ta", null,
        "Prețul de la care pornește trailing-ul. Gol = de la cumpărare."));
      c.appendChild(dt);
      c.appendChild(sugestieTrail());
      var pl = el("button", "m-buton principal lat", "Plasează ordinul"); pl.type = "button"; pl.setAttribute("data-c", "plaseaza");
      c.appendChild(pl);

      Array.prototype.forEach.call(c.querySelectorAll("input"), function (i) {
        i.addEventListener("input", function () {
          if (i === si) cump.procent = null;
          cump.valori[i.getAttribute("data-c")] = i.value;
          actualizeazaCumpara();
        });
        i.addEventListener("keydown", function (ev) { if (ev.key === "Enter") plaseaza(); });
      });
      pl.addEventListener("click", plaseaza);
      Object.keys(cump.valori).forEach(function (k) { var i = c.querySelector('[data-c="' + k + '"]'); if (i) i.value = cump.valori[k]; });
      actualizeazaCumpara();
    }

    function formularCumpara() {
      var c = r("panou-cumpara"), q = function (k) { var i = c.querySelector('[data-c="' + k + '"]'); return i ? citeste(i.value) : null; };
      return { pret: q("pret"), suma: q("suma"), tp: q("tp"), sl: q("sl"), tpc: q("trail_pct"), tac: q("trail_activare") };
    }

    function verificaCumpara() {
      var f = formularCumpara(), b = v.stare.banca;
      if (f.pret === null) return { eroare: "" };
      if (isNaN(f.pret) || !(f.pret > 0)) return { eroare: "Preț greșit." };
      if (cump.procent === null) {
        if (f.suma === null) return { eroare: "Alege cât cumpără: o sumă sau un procent." };
        if (isNaN(f.suma) || f.suma < MINIM) return { eroare: "Suma minimă e " + nr(MINIM, 2) + " USDC." };
        if (f.suma > b.usdc + 0.01) return { eroare: "Ai doar " + nr(b.usdc, 2) + " USDC disponibili." };
      } else if (b.usdc < MINIM) return { eroare: "Nu ai USDC de cheltuit." };
      if (f.tp !== null && (isNaN(f.tp) || f.tp <= f.pret)) return { eroare: "TP trebuie să fie peste prețul de cumpărare." };
      if (f.sl !== null && (isNaN(f.sl) || f.sl >= f.pret)) return { eroare: "SL trebuie să fie sub prețul de cumpărare." };
      if (f.tpc !== null && (isNaN(f.tpc) || f.tpc < 0.1 || f.tpc > 50)) return { eroare: "Trailing-ul trebuie să fie între 0,1% și 50%." };
      if (f.tac !== null && (isNaN(f.tac) || !(f.tac > 0))) return { eroare: "Preț de pornire greșit." };
      if (f.tac !== null && f.tpc === null) return { eroare: "Pornirea are nevoie și de distanța trailing-ului (%)." };
      return { ok: true, f: f };
    }

    function actualizeazaCumpara() {
      var c = r("panou-cumpara"); if (!c.querySelector('[data-c="pret"]')) return;
      var rec = c.querySelector(".m-recomandare"); if (rec && rec.umple) rec.umple();
      var f = formularCumpara();
      var ind = c.querySelector(".m-auto-camp.pret .m-auto-indiciu");
      if (f.pret === null || isNaN(f.pret) || !carte) ind.textContent = "";
      else {
        var lim = f.pret < carte.ask;
        ind.textContent = (lim ? "Limită: cumpără dacă scade la " : "Stop: cumpără dacă urcă la ") + nr(f.pret, 2)
          + " (" + semn((f.pret / carte.ask - 1) * 100, 2) + "% de acum)";
      }
      ["tp", "sl"].forEach(function (k) {
        var l = c.querySelector(".m-auto-dublu .m-auto-camp." + k + " .m-auto-indiciu");
        var x = f[k];
        l.textContent = x === null ? "" : (isNaN(x) || !(f.pret > 0) ? "" : semn((x / f.pret - 1) * 100, 2) + "% față de cumpărare");
      });
      var lt = c.querySelector(".m-auto-camp.tr .m-auto-indiciu"), la = c.querySelector(".m-auto-camp.ta .m-auto-indiciu");
      var okP = f.pret > 0 && !isNaN(f.pret), okT = f.tpc !== null && !isNaN(f.tpc) && f.tpc >= 0.1 && f.tpc <= 50;
      var okA = f.tac === null || (!isNaN(f.tac) && f.tac > 0);
      lt.textContent = !okP || !okT || !okA ? "" : (f.tac === null || f.tac <= f.pret
        ? "prag inițial " + nr(f.pret * (1 - f.tpc / 100), 2) + ", apoi urcă după preț"
        : "de la " + nr(f.tac, 2) + " pragul e " + nr(f.tac * (1 - f.tpc / 100), 2) + ", apoi urcă");
      la.textContent = f.tac === null ? "" : (!okP || isNaN(f.tac) ? "" : semn((f.tac / f.pret - 1) * 100, 2) + "% față de cumpărare");
      Array.prototype.forEach.call(c.querySelectorAll(".m-procente button"), function (bt) {
        bt.classList.toggle("activ", cump.procent !== null && +bt.getAttribute("data-p") === cump.procent);
      });
      var ve = verificaCumpara();
      var pl = c.querySelector('[data-c="plaseaza"]');
      pl.disabled = trimite || !ve.ok;
      pl.textContent = trimite ? "Se plasează…" : "Plasează ordinul";
      if (ve.eroare) mesaj("mesaj-auto", ve.eroare, "rau", true);
      else if (r("mesaj-auto").getAttribute("data-temporar") === "1") mesaj("mesaj-auto", "");
    }

    function plaseaza() {
      var ve = verificaCumpara(); if (!ve.ok || trimite) return;
      var f = ve.f;
      var corp = { actiune: "cumpara_la", pret: f.pret, tp: f.tp, sl: f.sl, trail_pct: f.tpc, trail_activare: f.tac,
                   mod: cump.procent !== null ? "procent" : "suma", valoare: cump.procent !== null ? cump.procent : f.suma };
      if (document.activeElement) document.activeElement.blur();
      trimiteLa(corp, "mesaj-auto").then(function () { cump.procent = 100; cump.valori = {}; }, function () {});
    }

    /* ---- intrarea automată ---- */
    function oraNY(ms) {
      return new Date(ms).toLocaleTimeString("ro-RO", { timeZone: "America/New_York", hour: "2-digit", minute: "2-digit" });
    }
    var IA_REZ = { intrare: "a cumpărat", renunt: "a renunțat (prețul a scăzut întâi)", nimic: "fereastra s-a încheiat fără prag",
                   sarit: "sărită: banca avea deja ZEC", fara_atr: "sărită: n-a primit ATR-ul de la Binance",
                   fara_recomandare: "sărită: n-a putut calcula recomandarea (Binance)",
                   anulat: "n-a putut cumpăra", armat: "armată" };

    function panouIa() {
      var s = v.stare, a = s.auto, card = r("card-ia"), c = r("panou-ia");
      card.hidden = !a;
      if (!a) return;
      var st = r("ia-stare");
      st.textContent = a.activ ? (a.armat ? "armată acum" : "pornită") : "oprită";
      st.className = "m-stare " + (a.activ ? "activ" : "");
      if (iaMurdar && editabila) return;             // nu rescriem ce scrie utilizatorul
      c.textContent = "";
      var R = a.regula;
      var titIa = card.querySelector(".m-titlu");
      var vechiInfo = titIa.querySelector(".m-info"); if (vechiInfo) vechiInfo.remove();
      titIa.appendChild(semnInfo(
        (a.activ && !a.armat && a.urmatoarea ? "Următoarea armare: " + cand(a.urmatoarea) + " (" + R.armare + " NY).\n\n" : "")
        + "Intrarea, după simulator: la " + R.armare + " New York ia prețul de referință; după " + R.astept + "% din fereastra de "
        + R.fereastra + " de minute, dacă ZEC urcă cu " + nr(R.y, 1) + " ATR (pe " + R.atr_n + " zile) peste el, cumpără; dacă scade întâi cu "
        + nr(R.x, 1) + " ATR, renunță pentru ziua aceea. Dacă banca are deja ZEC, sare ziua. Ieșirea: la cumpărare se pune singură "
        + "recomandarea (SL, trailing și pornirea lui), cu auto-update — ca butonul „Pune recomandarea”. O vezi și o poți muta în „Ordine automate”."));
      var ul = el("ul", "m-ia-randuri");
      function rand(eticheta, text) { var li = el("li"); li.appendChild(el("span", "m-sub", eticheta + " ")); li.appendChild(el("b", "", text)); ul.appendChild(li); }
      if (a.armat) {
        rand("Armată azi:", "preț de referință " + nr(a.armat.p0, 2) + " · cumpără la ≥ " + nr(a.armat.sus, 2) + " · renunță la ≤ "
          + nr(a.armat.jos, 2) + " · între " + oraNY(a.armat.tk) + " și " + oraNY(a.armat.tw) + " NY");
      }
      if (a.ultima) {
        rand("Ultima armare:", cand(a.ultima.t0) + " — " + (IA_REZ[a.ultima.rezultat] || a.ultima.rezultat)
          + (a.ultima.pret && a.ultima.rezultat === "intrare" ? " la " + nr(a.ultima.pret, 2) : "")
          + (a.ultima.motiv && a.ultima.rezultat === "anulat" ? " (" + a.ultima.motiv + ")" : ""));
      }
      if (ul.children.length) c.appendChild(ul);

      if (!editabila) {
        c.appendChild(el("p", "m-auto-gol", a.activ ? info.om + " cumpără automat " + nr(a.procent, a.procent % 1 ? 1 : 0) + "% din bancă."
                                                    : info.om + " nu are tranzacționarea automată pornită."));
        return;
      }
      var g = el("div", "m-ia-grila");
      // întrerupătorul: pornește/oprește pe loc (se salvează odată cu procentul din câmp)
      var sw = el("button", "m-intrerupator" + (a.activ ? " pornit" : "")); sw.type = "button";
      sw.setAttribute("role", "switch"); sw.setAttribute("aria-checked", a.activ ? "true" : "false");
      sw.setAttribute("data-c", "activ");
      var pista = el("span", "m-intr-pista");
      pista.appendChild(el("span", "m-intr-buton"));
      sw.appendChild(pista);
      sw.appendChild(el("span", "m-intr-text", a.activ ? "Pornită" : "Oprită"));
      sw.disabled = trimite;
      sw.addEventListener("click", function () { comutaIa(sw); });
      g.appendChild(sw);
      // cât din bancă: butoane ca la „La piață, acum”; un apăsat = salvat
      var pc = el("div", "m-ia-procente");
      var etP = el("span", "m-auto-eticheta", "Cât din bancă");
      if (Date.now() - iaSalvatLa < 2500) etP.appendChild(el("span", "m-ia-salvat", "✓ salvat"));
      pc.appendChild(etP);
      var pr = el("div", "m-procente mic");
      [10, 25, 50, 75, 100].forEach(function (x) {
        var b = el("button", a.procent === x ? "activ" : "", x + "%"); b.type = "button"; b.disabled = trimite;
        b.addEventListener("click", function () {
          if (a.procent === x) return;
          Array.prototype.forEach.call(pr.children, function (y) { y.classList.toggle("activ", y === b); });
          salveazaIa(x);
        });
        pr.appendChild(b);
      });
      pc.appendChild(pr);
      if (a.procent !== null && [10, 25, 50, 75, 100].indexOf(a.procent) < 0) {
        pc.appendChild(el("span", "m-auto-indiciu", "acum: " + nr(a.procent, a.procent % 1 ? 1 : 0) + "%"));
      }
      g.appendChild(pc);
      c.appendChild(g);
    }

    function puneIntrerupator(sw, pornit) {
      sw.classList.toggle("pornit", pornit);
      sw.setAttribute("aria-checked", pornit ? "true" : "false");
      sw.querySelector(".m-intr-text").textContent = pornit ? "Pornită" : "Oprită";
    }
    function comutaIa(sw) {
      if (trimite) return;
      var nou = !sw.classList.contains("pornit"), p = v.stare.auto.procent;
      if (p === null) {
        mesaj("mesaj-ia", "Alege întâi cât din bancă (%).", "rau", false);
        sw.classList.remove("refuz"); void sw.offsetWidth; sw.classList.add("refuz");   // clatină întrerupătorul
        return;
      }
      puneIntrerupator(sw, nou);                     // pe loc, fără să aștepte serverul
      if (nou) { sw.classList.remove("salt"); void sw.offsetWidth; sw.classList.add("salt"); }
      if (navigator.vibrate) navigator.vibrate(nou ? [12, 40, 18] : 10);
      if (document.activeElement) document.activeElement.blur();
      iaMurdar = false;
      trimiteLa({ actiune: "auto", activ: nou, procent: p }, "mesaj-ia").catch(function () {
        puneIntrerupator(sw, !nou); iaMurdar = true;
      });
    }

    function salveazaIa(procent) {
      if (trimite) return;
      var c = r("panou-ia");
      var corp = { actiune: "auto", activ: c.querySelector('[data-c="activ"]').classList.contains("pornit"), procent: procent };
      if (document.activeElement) document.activeElement.blur();
      iaMurdar = false;
      iaSalvatLa = Date.now();                         // panoul redesenat după răspuns arată „✓ salvat”
      trimiteLa(corp, "mesaj-ia").catch(function () { iaMurdar = true; iaSalvatLa = 0; });
    }

    /* ---- istoricul ---- */
    var SURSA = { tp: "TP", sl: "SL", ordin: "ordin", trailing: "trailing", auto: "auto" };
    function istoric() {
      var s = v.stare, t = r("tranzactii");
      t.textContent = "";
      if (!s.tranzactii.length) {
        var tr0 = el("tr"), td0 = el("td", "m-gol", "Nicio tranzacție încă."); td0.colSpan = 7; tr0.appendChild(td0); t.appendChild(tr0);
      }
      s.tranzactii.forEach(function (x) {
        var tr = el("tr" , x.nota ? "cu-nota" : "");
        tr.appendChild(el("td", "cand", cand(x.moment, true)));
        var td = el("td");
        td.appendChild(el("span", "m-tip " + x.parte, x.parte === "buy" ? "Cumpărare" : "Vânzare"));
        if (SURSA[x.sursa]) td.appendChild(el("span", "m-sursa " + x.sursa, SURSA[x.sursa]));
        td.title = x.cerere;
        tr.appendChild(td);
        tr.appendChild(el("td", "nr", zecText(x.cantitate) + " ZEC"));
        tr.appendChild(el("td", "nr", nr(x.pret, 2)));
        tr.appendChild(el("td", "nr", nr(x.valoare, 2)));
        tr.appendChild(el("td", "nr", nr(x.comision, 2)));
        tr.appendChild(x.rezultat === null ? el("td", "nr m-sub", "—") : el("td", "nr " + clasa(x.rezultat), semn(x.rezultat, 2)));
        t.appendChild(tr);
        if (x.nota) {
          var trn = el("tr", "m-rand-nota"), tdn = el("td"); tdn.colSpan = 7;
          tdn.appendChild(el("span", "m-nota-claude", x.nota));
          trn.appendChild(tdn); t.appendChild(trn);
        }
      });
      var vanzari = s.tranzactii.some(function (x) { return x.parte === "sell"; });
      var re = r("realizat");
      re.textContent = vanzari ? "Profit realizat: " + semn(s.pozitie.realizat, 2) + " USDC" : "";
      re.className = "m-sub " + (vanzari ? clasa(s.pozitie.realizat) : "");
    }

    /* ---- evenimente ---- */
    if (editabila) {
      r("buy").addEventListener("click", function () { if (parte !== "buy") { parte = "buy"; procent = null; r("suma").value = ""; mesaj("mesaj", ""); v.deseneaza(); } });
      r("sell").addEventListener("click", function () { if (parte !== "sell") { parte = "sell"; procent = null; r("suma").value = ""; mesaj("mesaj", ""); v.deseneaza(); } });
      Array.prototype.forEach.call(r("procente").children, function (x) {
        x.addEventListener("click", function () { procent = +x.getAttribute("data-p"); mesaj("mesaj", ""); ordinPiata(); });
      });
      r("suma").addEventListener("input", function () { procent = null; ordinPiata(); });
      r("suma").addEventListener("keydown", function (ev) { if (ev.key === "Enter") executaPiata(); });
      r("executa").addEventListener("click", executaPiata);
    }
    return v;
  }

  /* ---------------------------------------------------------- contul */

  // Sesiunea a expirat (sau s-a ieșit din alt tab): la pagina de intrare. Promisiunea
  // nu se mai rezolvă, ca nimic să nu deseneze o eroare în urmă.
  function laIntrare() { location.href = "/login.php"; return new Promise(function () {}); }

  var butonIesire = $("iesire");
  if (butonIesire) butonIesire.addEventListener("click", function () {
    butonIesire.disabled = true;
    fetch("/api/cont.php", { method: "POST", headers: { "X-Autobot-Ordin": "1" } })
      .finally(function () { location.href = "/login.php"; });
  });

  /* ---------------------------------------------------------- prețul */

  function cerePretul() {
    // ticker/24hr dă și bid/ask, deci o singură cerere pentru carte și pentru capul paginii
    fetch("https://api.binance.com/api/v3/ticker/24hr?symbol=ZECUSDC", { cache: "no-store" })
      .then(function (r) { if (!r.ok) throw new Error("HTTP " + r.status); return r.json(); })
      .then(function (d) {
        var bid = parseFloat(d.bidPrice), ask = parseFloat(d.askPrice);
        if (!(bid > 0) || !(ask >= bid)) throw new Error("preț invalid");
        carte = { bid: bid, ask: ask, ultim: parseFloat(d.lastPrice), var24: parseFloat(d.priceChangePercent),
                  max24: parseFloat(d.highPrice), min24: parseFloat(d.lowPrice) };
        var v = vederi[tabActiv]; if (v) v.deseneaza();
      })
      .catch(function () {});
  }

  /* ---------------------------------------------------------- trailing sugerat */

  // Cât se mișcă ZEC pe oră: media ultimelor 24 de lumânări de 1h închise (true range,
  // adică ATR pe 24), în % din preț. Sugestia = 2,5 × atât, rotunjită la 0,5%: mai strâns,
  // trailing-ul e atins de zgomotul obișnuit al zilei (vezi vânzarea din 03.12, 16:13).
  function cereMiscarea() {
    fetch("https://api.binance.com/api/v3/klines?symbol=ZECUSDC&interval=1h&limit=26", { cache: "no-store" })
      .then(function (r) { if (!r.ok) throw new Error("HTTP " + r.status); return r.json(); })
      .then(function (k) {
        var c = k.slice(0, -1).map(function (x) { return { h: +x[2], l: +x[3], c: +x[4] }; });  // ultima e încă deschisă
        if (c.length < 25) throw new Error("prea puține lumânări");
        var s = 0;
        for (var i = c.length - 24; i < c.length; i++) {
          s += Math.max(c[i].h - c[i].l, Math.abs(c[i].h - c[i - 1].c), Math.abs(c[i].l - c[i - 1].c));
        }
        var pct = s / 24 / c[c.length - 1].c * 100;
        if (!(pct > 0)) throw new Error("mișcare invalidă");
        // minimul ultimelor ~24 de ore: 24 de lumânări închise + cea deschisă
        var min24 = Math.min.apply(null, k.slice(-25).map(function (x) { return +x[3]; }));
        miscare = { pct: pct, min24: min24 };
        Array.prototype.forEach.call(document.querySelectorAll(".m-sugestie:not(.m-recomandare)"), umpleSugestie);
        Array.prototype.forEach.call(document.querySelectorAll(".m-recomandare"), function (d) { if (d.umple) d.umple(); });
      })
      .catch(function () {});
  }
  function trailSugerat() { return Math.min(50, Math.max(0.5, Math.round(miscare.pct * 2.5 * 2) / 2)); }
  function procentText(x) { return nr(x, x % 1 ? 1 : 0); }

  // cuAuto: lângă buton, bifa „auto-update” (doar la poziția deschisă, nu la cumpărarea la preț).
  function sugestieTrail(cuAuto) {
    var d = el("div", "m-sugestie");
    var tx = el("span", "m-sugestie-text");
    d.appendChild(tx);
    d.appendChild(semnInfo("Trailing-ul sugerat = 2,5 × cât se mișcă ZEC pe oră (media ultimelor 24 de ore, ATR pe lumânări "
      + "de 1h). Mai strâns, îl atinge zgomotul." + (cuAuto ? " Auto-update: trailing-ul ia singur valoarea sugerată când se "
      + "schimbă (o face serverul, la fiecare minut); nu o ia dacă pragul nou ar trece peste prețul de acum." : "")));
    var rand = el("div", "m-sugestie-rand");
    var b = el("button", "m-sugestie-buton"); b.type = "button";
    b.addEventListener("click", function () {
      var i = d.parentNode && d.parentNode.querySelector('[data-c="trail_pct"]');
      if (!miscare || !i) return;
      i.value = procentText(trailSugerat());
      i.dispatchEvent(new Event("input"));
      i.focus();
    });
    rand.appendChild(b);
    if (cuAuto) {
      var l = el("label", "m-sugestie-auto");
      var x = el("input"); x.type = "checkbox"; x.setAttribute("data-c", "trail_auto");
      l.appendChild(x); l.appendChild(document.createTextNode("auto-update"));
      l.title = "Trailing-ul ia singur valoarea sugerată când se schimbă (o face serverul, la fiecare minut). "
        + "Nu o ia dacă pragul nou ar trece peste prețul de acum: auto-update nu vinde singur.";
      rand.appendChild(l);
    }
    d.appendChild(rand);
    umpleSugestie(d);
    return d;
  }
  function umpleSugestie(d) {
    var t = d.querySelector(".m-sugestie-text"), b = d.querySelector(".m-sugestie-buton");
    if (!miscare) { t.textContent = "Se calculează…"; b.hidden = true; return; }
    var s = procentText(trailSugerat());
    t.textContent = "ZEC ~" + nr(miscare.pct, 1) + "% pe oră · trailing sugerat " + s + "%";
    b.textContent = "Pune " + s + "%";
    b.hidden = false;
    if (d.laSugestie) d.laSugestie();
  }

  /* ---------------------------------------------------------- recomandarea pentru o poziție */

  // Reguli alese de Cristi pe 05.12.2026 — o formalizare, NETESTATĂ pe istoric:
  //   trailing = sugestia (2,5 × mișcarea pe oră);
  //   SL = 1% sub minimul pe 24h, dar nu mai aproape de intrare de 2 × mișcarea pe oră;
  //   pornirea = prețul la care primul prag al trailing-ului e deja peste intrare
  //   (cu comisionul vânzării), rotunjit în sus la 5. TP rămâne cum e.
  // `cost` = prețul pe 1 ZEC cu comisionul cumpărării; `f` = comisionul pe o parte.
  function recomandare(cost, f) {
    if (!miscare || !(cost > 0)) return null;
    var pct = trailSugerat(), m = miscare.pct / 100;
    return { pct: pct,
             sl: Math.floor(Math.min(miscare.min24 * 0.99, cost * (1 - 2 * m))),
             act: Math.ceil(cost * (1 + f) / (1 - pct / 100) / 5) * 5 };
  }

  // Rândul cu recomandarea și butonul care completează SL, trailing și pornirea din
  // formularul în care stă. Nu salvează. `intrare()` = costul pe 1 ZEC sau null.
  function recomandareRand(intrare, f) {
    var d = el("div", "m-sugestie m-recomandare");
    d.appendChild(el("span", "m-sugestie-text"));
    d.appendChild(semnInfo("Recomandarea: trailing-ul sugerat; SL 1% sub minimul pe 24 h, dar nu mai aproape de intrare de "
      + "2 × mișcarea pe oră; pornirea trailing-ului acolo unde primul lui prag e deja peste intrare (cu comisionul). "
      + "Butonul completează SL, trailing și pornirea; TP rămâne cum e. Verifici și salvezi tu."));
    var rand = el("div", "m-sugestie-rand");
    var b = el("button", "m-sugestie-buton", "Pune recomandarea"); b.type = "button";
    b.title = "Completează SL, trailing și pornirea; TP rămâne cum e. Verifici și salvezi tu.";
    b.addEventListener("click", function () {
      var x = recomandare(intrare(), f), c = d.parentNode;
      if (!x || !c) return;
      [["sl", pretCamp(x.sl)], ["trail_pct", procentText(x.pct)], ["trail_activare", pretCamp(x.act)]].forEach(function (p) {
        var i = c.querySelector('[data-c="' + p[0] + '"]');
        if (i) { i.value = p[1]; i.dispatchEvent(new Event("input")); }
      });
    });
    rand.appendChild(b);
    d.appendChild(rand);
    d.umple = function () {
      var x = recomandare(intrare(), f);
      b.hidden = !x;
      d.querySelector(".m-sugestie-text").textContent = x
        ? "Recomandare: SL " + nr(x.sl, 0) + " · trailing " + procentText(x.pct) + "% · pornește la " + nr(x.act, 0)
        : (miscare ? "Recomandare: după ce scrii prețul" : "Recomandare: se calculează…");
    };
    d.umple();
    return d;
  }

  /* ---------------------------------------------------------- taburi */

  // Adresa: nimic = banca contului intrat (CR pentru cristi și claude, AD pentru ad),
  // #cr, #ad, #bancile, #panica, #zec0810 (băncile I–L, ijkl.js) (#claude, vechiul tab CL, duce acum la cel implicit). Nu #banci: există un element cu id="banci", iar
  // browserul ar sări direct la el, cu bara de sus ieșită din ecran.
  var TABURI = { mea: "tab-mea", ad: "tab-ad", bancile: "tab-banci", panica: "tab-panica", zec0810: "tab-ijkl" };
  var BUTOANE = { mea: "buton-mea", ad: "buton-ad", bancile: "buton-banci", panica: "buton-panica", zec0810: "buton-ijkl" };
  var IMPLICIT = UTILIZATOR === "ad" ? "ad" : "mea";
  var tabActiv = IMPLICIT;

  function alegeTab(nume, scrieAdresa) {
    if (nume === "cr") nume = "mea";
    if (!TABURI[nume]) nume = IMPLICIT;
    tabActiv = nume;
    Object.keys(TABURI).forEach(function (t) {
      $(TABURI[t]).hidden = t !== nume;
      $(BUTOANE[t]).setAttribute("aria-selected", t === nume ? "true" : "false");
    });
    document.body.classList.toggle("pe-lucru", nume !== "bancile" && nume !== "panica");
    if (scrieAdresa) history.replaceState(null, "", nume === IMPLICIT ? location.pathname : "#" + (nume === "mea" ? "cr" : nume));
    if (vederi[nume]) vederi[nume].incarca();
    if (nume === "zec0810" && window.ijklIncarca) window.ijklIncarca();
  }

  vederi.mea = Vedere($("vedere-mea"), 4);
  vederi.ad = Vedere($("vedere-ad"), 6);

  Object.keys(BUTOANE).forEach(function (t) { $(BUTOANE[t]).addEventListener("click", function () { alegeTab(t, true); }); });
  window.addEventListener("hashchange", function () { alegeTab(location.hash.slice(1), false); });
  alegeTab(location.hash.slice(1), false);

  cerePretul();
  setInterval(function () { if (!document.hidden) cerePretul(); }, 3000);
  cereMiscarea();
  setInterval(function () { if (!document.hidden) cereMiscarea(); }, 5 * 60000);
  setInterval(function () { var v = vederi[tabActiv]; if (v && !document.hidden) v.incarca(); }, 15000);
  document.addEventListener("visibilitychange", function () {
    if (!document.hidden) { cerePretul(); var v = vederi[tabActiv]; if (v) v.incarca(); }
  });
})();
