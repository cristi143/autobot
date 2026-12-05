# Rulare: pypy3 zec_singur_date.py ore.json ; pypy3 banca_h.py ore.json  (05.12.2026, planul băncii H)
# Banca H propusă: 0% ZEC, 100% timp de 24h după semnalul de panică (mecanica excepției lui F,
# exc_targets din zec_singur.py cu w=0, up=1). Funcțiile sunt copiate neschimbate din zec_singur.py.
import json, math, random, bisect, sys, calendar, time
H = 3600000
K = 0.00125            # cost pe parte, ca în planul D–G
raw = json.load(open(sys.argv[1]))
def grid(rows):
    t0, t1 = rows[0][0], rows[-1][0] - H
    n = (t1 - t0) // H + 1
    c = [None] * n
    for r in rows:
        i = (r[0] - t0) // H
        if 0 <= i < n: c[i] = r[4]
    for i in range(n):
        if c[i] is None: c[i] = c[i - 1]
    return t0, c
T0, C = grid(raw['ZECUSDT']); N = len(C)
def idx(y, m, d): return (calendar.timegm((y, m, d, 0, 0, 0)) * 1000 - T0) // H
def year(i): return time.gmtime((T0 + i * H) / 1000).tm_year
def roll_sig(c):
    n = len(c)
    lr = [0.0] + [math.log(c[i] / c[i - 1]) for i in range(1, n)]
    vol = [None] * n
    for i in range(24, n):
        w = lr[i - 23:i + 1]; m = sum(w) / 24
        vol[i] = math.sqrt(sum((x - m) ** 2 for x in w) / 24)
    sig = [False] * n; srt = []
    for i in range(24, n):
        if len(srt) == 720:
            r = bisect.bisect_left(srt, vol[i]) / 720.0
            sig[i] = r >= 0.8 and c[i] < c[i - 24]
        bisect.insort(srt, vol[i])
        if len(srt) > 720: srt.pop(bisect.bisect_left(srt, vol[i - 720]))
    return sig
SIG = roll_sig(C)
WARM = 745
def sim(a, b, tgt, ev, band):
    usdc = 1000.0; q = 0.0; peak = 0.0; dd = 0.0; nt = 0; ex = 0.0
    tl = isinstance(tgt, list)
    for i in range(a, b):
        p = C[i]; cap = usdc + q * p
        w = tgt[i] if tl else tgt
        dif = w * cap - q * p
        if abs(dif) > band * cap or (ev is not None and ev[i] and abs(dif) > 1e-9):
            if dif > 0:
                dq = min(dif / p, max(0.0, usdc) / (p * (1 + K))); usdc -= dq * p * (1 + K); q += dq
            else:
                dq = -dif / p; usdc += dq * p * (1 - K); q -= dq
            nt += 1
        v = usdc + q * p
        if v > peak: peak = v
        d = 1 - v / peak
        if d > dd: dd = d
        ex += q * p / v
    yrs = (b - a) / 8766.0
    cagr = (v / 1000.0) ** (1 / yrs) - 1
    return v, cagr, dd, (cagr / dd if dd > 0 else 0), nt, ex / (b - a)
def exc_targets(a, b, sig, w, up=0.25):
    tgt = [w] * N; ev = [False] * N; act = False; exp = None; n = 0; starts = []
    for i in range(a, b):
        if act and exp <= i: act = False; ev[i] = True
        if not act and (exp is None or exp < i) and sig[i]:
            act = True; exp = i + 24; ev[i] = True; n += 1; starts.append(i)
        if act: tgt[i] = min(1.0, w + up)
    return tgt, ev, n, starts
def placebo_sig(a, b, n, rng):
    L = b - a; free = L - n * 25
    cuts = sorted(rng.randint(0, free) for _ in range(n))
    sig = [False] * N
    for k, cpos in enumerate(cuts): sig[min(b - 1, a + cpos + k * 25)] = True
    return sig
def fmt(r): return 'final %7.0f  pe an %+6.1f%%  cădere %4.1f%%  Calmar %5.2f  tranz %4d  în piață %3.0f%%' % (r[0], r[1]*100, r[2]*100, r[3], r[4], r[5]*100)
def pct(x, lst): return 100.0 * sum(1 for y in lst if y < x) / len(lst)

PER = [('antrenare 2019-08..2022-12', max(WARM, idx(2019, 8, 1)), idx(2023, 1, 1)),
       ('test 2023-01..2026-12-05', idx(2023, 1, 1), N),
       ('doar 2026 (01.01–05.12)', idx(2026, 1, 1), N),
       ('tot 2019-08..2026-12-05', max(WARM, idx(2019, 8, 1)), N)]
for lab, a, b in PER:
    print('\n===', lab)
    print('  ZEC ținut       ', fmt(sim(a, b, 1.0, None, 0.05)))
    print('  D 50/50         ', fmt(sim(a, b, 0.5, None, 0.05)))
    t, e, n, _ = exc_targets(a, b, SIG, 0.3, 0.25); print('  F 30+25         ', fmt(sim(a, b, t, e, 0.05)))
    for up in (1.0, 0.5):
        t, e, n, st = exc_targets(a, b, SIG, 0.0, up); r = sim(a, b, t, e, 0.05)
        print('  H %3.0f%%          ' % (up*100), fmt(r), ' semnale', n)
        if up == 1.0:
            print('    aceeași expunere fixă', fmt(sim(a, b, r[5], None, 0.05)))
            rng = random.Random(12345); pl = []
            for k in range(200):
                t2, e2, n2, _ = exc_targets(a, b, placebo_sig(a, b, n, rng), 0.0, up); pl.append(sim(a, b, t2, e2, 0.05))
            print('    placebo (aceleași %d intrări, la întâmplare): H peste %.0f%% din placebo la final, %.0f%% la Calmar; mediana placebo %.0f'
                  % (n, pct(r[0], [x[0] for x in pl]), pct(r[3], [x[3] for x in pl]), sorted(x[0] for x in pl)[100]))
            g = [math.log(C[i + 24] / C[i]) for i in st if i + 24 < N]
            m = sum(g) / len(g); sd = math.sqrt(sum((x - m) ** 2 for x in g) / (len(g) - 1))
            print('    pe tranzacție (brut, log, 24h): medie %+.2f%%  abatere %.1f%%  t %+.2f  pozitive %.0f%%  cea mai proastă %+.1f%%  cea mai bună %+.1f%%'
                  % (m*100, sd*100, m / (sd / math.sqrt(len(g))), 100*sum(1 for x in g if x > 0)/len(g), min(g)*100, max(g)*100))
print('\n=== pe ani (randament în anul calendaristic)')
for y in range(2019, 2027):
    a = max(WARM, idx(y, 1, 1), idx(2019, 8, 1)); b = min(N, idx(y + 1, 1, 1))
    z = sim(a, b, 1.0, None, 0.05); d = sim(a, b, 0.5, None, 0.05)
    t, e, n, st = exc_targets(a, b, SIG, 0.0, 1.0); h = sim(a, b, t, e, 0.05)
    print('  %d  ZEC %+7.1f%%  D %+7.1f%%  H %+7.1f%% (cădere %4.1f%%, %3d semnale)' % (y, (z[0]/1000-1)*100, (d[0]/1000-1)*100, (h[0]/1000-1)*100, h[2]*100, n))
