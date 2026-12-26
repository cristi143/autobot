"""Datele de referință pentru proba de echivalență a băncilor I, J, K, L (motor/probe/ijkl-echivalenta.php).

Rulează simularea Sim13 (historical_data/Simulator/Sim13.py) pe ZECUSDC, pe aceleași reguli ca băncile:
armare 08:00–10:00 New York din 20 în 20 de minute × ferestre 120–180 din 20 în 20 (28 de felii),
aștept 40%, intru la +0,3 ATR, renunț la −0,3 ATR, ATR15 pe zile, comision 0,075%, alunecare 0,05%,
dobândă 3,5%/an pe USDC; I = 24 h + «nu merge» 11 h / +0,5 ATR, J = 28 h + același, K = 24 h, L = 28 h.
Banca M: o singură felie (08:00, fereastra 140) cu toți cei 10.000 USDC, 30 h, fără «nu merge».
Banca N: tranzacțiile feliilor lui I, cu BANI COMUNI (fiecare intrare cumpără cu min(USDC liber, valoare / 7)),
socotite ca în historical_data/Simulator/rezultate/2026-12-27_bani_comuni/comuni.py.

    python3 cercetare/gen_ijkl.py <dosar> [de_la AAAA-LL-ZZ] [pana_la AAAA-LL-ZZ]

Scrie în <dosar> (nu în git):
  ijkl_minute.csv   minutele exact cum le-a citit simularea (t,o,h,l,c), de la de_la − 45 de zile
  ijkl_ref.json     perioada și, pe bancă și felie, tranzacțiile simulării
"""
import json
import os
import sys

SIM = os.path.expanduser("~/Claude/01_Dunitru/historical_data/Simulator")
sys.path.insert(0, SIM)
import Sim13 as z  # noqa: E402

dosar = sys.argv[1]
de_la = sys.argv[2] if len(sys.argv) > 2 else "2026-01-01"
pana_la = sys.argv[3] if len(sys.argv) > 3 else "2026-12-20"
os.makedirs(dosar, exist_ok=True)

PAIR = "ZECUSDC"
GRILA = [(h, w) for h in range(480, 601, 20) for w in (120, 140, 160, 180)]
BANCI = {"I": (24.0, 11.0, GRILA), "J": (28.0, 11.0, GRILA), "K": (24.0, 0.0, GRILA), "L": (28.0, 0.0, GRILA),
         "M": (30.0, 0.0, [(480, 140)])}
a = z.day_ms(de_la)
b = z.day_ms(pana_la) + z.DAY_MS
ref = {"de_la": a, "pana_la": b, "capital_felie": 10000.0 / 28, "capital": {}, "banci": {}}
for banca, (hold, stag, felii_b) in BANCI.items():
    felii = []
    cap = 10000.0 / len(felii_b)
    ref["capital"][banca] = cap
    base = dict(pair=PAIR, zone="New York", weekdays=False, thr_unit="ATR", exit_unit="ATR",
                capital=cap, n_ctrl=0, int_pct=3.5)
    for h, w in felii_b:
        c = dict(wait=40.0, y=0.3, x=0.3, atr_n=15, fee=0.075, slip=0.05, sl=0.0,
                 hold=hold, stag_h=stag, stag_x=0.5 if stag else 0.0, hhmm=h, window=w)
        r = z.simulate(z.make_p(base, c, a, b))
        felii.append({"armare": h, "fereastra": w, "final": r["final"],
                      "tranzactii": [{"intrare": t["entry_t"], "iesire": t["exit_t"], "pret_intrare": t["entry"],
                                      "pret_iesire": t["exit"], "motiv": t["reason"], "dupa": t["after"]}
                                     for t in r["trades"]]})
    ref["banci"][banca] = felii
    print(banca, sum(len(f["tranzactii"]) for f in felii), "tranzacții", flush=True)

# minutele, exact cele din memoria simulării (aceeași încălzire: 3 × 15 zile)
m = z.load_minutes(PAIR, a - 45 * z.DAY_MS, b)


def bani_comuni(felii_i, kdiv, t_a, t_b, m, fee=0.00075, rata=0.035):
    """Banca N din tranzacțiile lui I: la același minut întâi ieșirile, apoi intrările în ordinea feliilor."""
    import bisect
    T, O = m.t, m.o
    px = lambda t: O[min(bisect.bisect_left(T, t), len(T) - 1)]
    ev = []
    for k, f in enumerate(felii_i):
        for t in f["tranzactii"]:
            ev.append((t["intrare"], 1, k, t))
            if t["motiv"] != "final":
                ev.append((t["iesire"], 0, k, t))
    ev.sort(key=lambda e: (e[0], e[1], e[2]))
    yr = 365.25 * z.DAY_MS
    t_a = T[bisect.bisect_left(T, t_a)]                 # ca simularea: banii pornesc la primul minut cu date
    cash, last, pos, out, sarite = 10000.0, t_a, {}, [[] for _ in felii_i], 0
    for t, kind, k, tr in ev:
        cash *= (1 + rata) ** ((t - last) / yr); last = t
        key = (k, tr["intrare"])
        if kind == 0:
            if key in pos:
                q = pos.pop(key); cash += q * tr["pret_iesire"] * (1 - fee)
        else:
            val = cash + sum(q * px(t) for q in pos.values())
            amt = min(cash, val / kdiv)
            if amt > 1e-6 * val:
                q = amt * (1 - fee) / tr["pret_intrare"]
                pos[key] = q; cash -= amt
                out[k].append({"intrare": tr["intrare"], "iesire": None if tr["motiv"] == "final" else tr["iesire"],
                               "cantitate": q, "suma": amt, "motiv": tr["motiv"]})
            else:
                sarite += 1
    return {"felii": out, "sarite": sarite, "usdc_final": cash * (1 + rata) ** ((t_b - last) / yr)}


ref["comun"] = {"N": dict(bani_comuni(ref["banci"]["I"], 7, a, b, m), k=7)}
print("N:", sum(len(f) for f in ref["comun"]["N"]["felii"]), "intrări cu bani,", ref["comun"]["N"]["sarite"], "sărite", flush=True)
with open(os.path.join(dosar, "ijkl_minute.csv"), "w") as f:
    f.write("t,o,h,l,c\n")
    for i in range(len(m.t)):
        f.write("%d,%r,%r,%r,%r\n" % (m.t[i], m.o[i], m.h[i], m.l[i], m.c[i]))
with open(os.path.join(dosar, "ijkl_ref.json"), "w") as f:
    json.dump(ref, f)
print("gata:", len(m.t), "minute")
