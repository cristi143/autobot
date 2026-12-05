# Recalcul al controalelor din volcad.py cu randamente LOG (fara efectul de convexitate al
# randamentelor simple) si fara comision. Aceleasi evenimente: H=24, tranzactii fara suprapunere.
import sys, math, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import volcad as V

def evenimente(D, kind, thr=0.8):
    h0, p, vol, rank, _ = D; n = len(p); out = []; i = 24; free = 0
    # media anuala a randamentului log pe 24h (toate orele)
    ym = {}
    for j in range(0, n - 24):
        y = V.year(h0 + j); a = ym.setdefault(y, [0.0, 0.0, 0]); a[0] += math.log(p[j + 24] / p[j]); a[1] += p[j + 24] / p[j] - 1; a[2] += 1
    ml = {y: a[0] / a[2] for y, a in ym.items()}; ms = {y: a[1] / a[2] for y, a in ym.items()}
    while i < n - 24:
        if i >= free and rank[i] is not None:
            r24 = math.log(p[i] / p[i - 24])
            ok = (rank[i] >= thr and r24 < 0) if kind == 'cadere' else (rank[i] >= thr and r24 > 0) if kind == 'crestere' else rank[i] < 0.2
            if ok:
                y = V.year(h0 + i); g = p[i + 24] / p[i]
                out.append(((h0 + i) // 24, y, (g - 1) - ms[y], math.log(g) - ml[y]))
                free = i + 24
        i += 1
    return out

def rez(tr, idx, ani=None):
    tr = [t for t in tr if ani is None or t[1] in ani]
    m, t, nd = V.daily_t(tr, idx)
    return f'{m*100:+6.2f}% t={t:+5.1f} (n={len(tr)})'

syms = sorted(s for s in os.listdir(V.B) if s.endswith('USDT') and os.path.isdir(f'{V.B}/{s}/candles_1m'))
nev = [s for s in syms if s not in V.SEEN | V.GOLD]
data = {s: V.prep(s) for s in nev + ['ZECUSDT', 'BTCUSDT']}
A, Bp = set(range(2019, 2023)), set(range(2023, 2027))
for grup, ss in [('20 perechi nevazute', nev), ('ZEC', ['ZECUSDT']), ('BTC', ['BTCUSDT'])]:
    print(f'\n=== {grup} (exces brut fata de media anului, pe 24h) ===')
    for kind in ['cadere', 'crestere', 'mica']:
        tr = [t for s in ss for t in evenimente(data[s], kind)]
        print(f'  {kind:<9} simplu {rez(tr, 2)} | LOG {rez(tr, 3)} | LOG 2019-22 {rez(tr, 3, A)} | LOG 2023-26 {rez(tr, 3, Bp)}')
