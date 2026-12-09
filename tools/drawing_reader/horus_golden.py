# Ported from HORUS (read-only source): C:\laragon\www\horus\app\Console\Commands\AsbuiltGolden.php
# (score() and totals(), the plain run without --capture). MI PRO port step P1, parity check of the copied xc reader under
# MI PRO's Python (docs/horus_asbuilt_port_spec_2026-12-09.md §4 P1).
"""Blind golden accuracy of the HORUS as-built reader under MI PRO's Python. Reads only; writes the report JSON when --out.

Usage: horus_golden.py <golden-folder-with-manifest.json> [--out <report.json>]
Each case's drawing copy is sha-256 checked, read with horus_extract.run (committed palette + symbol rules only, never the
owner's private decisions), and every confirmed reading is paired one to one with the nearest overlapping extracted segment
label on its page; length (decimal equality), surface and cable count (the reader's proposal) are then compared.
"""
import hashlib
import json
import math
import sys
import time
from decimal import Decimal, InvalidOperation
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from horus_extract import run as horus_run  # noqa: E402

FIELDS = ['length', 'surface', 'cable_count']


def _decimal_equal(a, b):
    try:
        return Decimal(str(a)) == Decimal(str(b))
    except InvalidOperation:
        return False


def score(confirmed, extracted):
    def centre(b):
        return ((b[0] + b[2]) / 2, (b[1] + b[3]) / 2)
    candidates = []
    for i, c in enumerate(confirmed):
        for j, e in enumerate(extracted):
            x, y = c['bbox'], e['bbox']
            if int(e['page']) != int(c['page']) or not (x[0] <= y[2] and x[2] >= y[0] and x[1] <= y[3] and x[3] >= y[1]):
                continue
            (cx, cy), (ex, ey) = centre(x), centre(y)
            distance = math.hypot(cx - ex, cy - ey)
            if distance < max(8, (x[2] - x[0] + x[3] - x[1]) / 2, (y[2] - y[0] + y[3] - y[1]) / 2):
                candidates.append((distance, i, j))
    candidates.sort(key=lambda t: t[0])  # PHP usort on the distance only; ties keep insertion order (stable)
    pair, used = {}, set()
    for _, i, j in candidates:
        if i in pair or j in used:
            continue
        pair[i] = j
        used.add(j)
    readings, pairs = [], []
    for i, c in enumerate(confirmed):
        e = extracted[pair[i]] if i in pair else None
        read = None if e is None else {'length': e.get('length'), 'surface': e.get('surface'),
                                       'cable_count': (e.get('proposal') or {}).get('cable_count')}
        row = {'matched': e is not None}
        for f in FIELDS:
            want = c.get(f)
            got = None if read is None else read.get(f)
            if want is None:
                row[f] = None
            elif got is None:
                row[f] = False
            else:
                row[f] = _decimal_equal(want, got) if f == 'length' else str(want) == str(got)
        readings.append(row)
        pairs.append(read)
    return readings, pairs


def totals(readings):
    out = {}
    for f in ['matched'] + FIELDS:
        scored = [r[f] for r in readings if r[f] is not None]
        correct = sum(1 for v in scored if v)
        out[f] = {'correct': correct, 'total': len(scored), 'accuracy': round(100 * correct / len(scored), 1) if scored else None}
    return out


def main(argv):
    if len(argv) < 2:
        print(__doc__, file=sys.stderr)
        return 64
    folder = Path(argv[1])
    target = Path(argv[argv.index('--out') + 1]) if '--out' in argv else None
    manifest = json.loads((folder / 'manifest.json').read_text(encoding='utf-8'))
    results, everything = [], []
    for case in manifest['cases']:
        raw = (folder / case['file']).read_bytes()
        if hashlib.sha256(raw).hexdigest() != case['sha']:
            print(case['file'] + ': copy missing or changed', file=sys.stderr)
            return 1
        started = time.monotonic()
        try:
            out = horus_run(raw, owner_key=False)['extraction']   # the copied HORUS reader alone (P2 layer off)
            extracted = [r for r in out['observations'] if r['kind'] == 'segment']
            error = None
        except Exception as failure:  # a drawing the reader cannot read scores every confirmed reading as missed
            extracted, error = [], str(failure)
        readings, _ = score(case['readings'], extracted)
        everything.extend(readings)
        results.append({'work_order': case.get('work_order'), 'sha': case['sha'][:12], 'confirmed': len(case['readings']),
                        'extracted': len(extracted), 'error': error, 'seconds': round(time.monotonic() - started, 1),
                        'fields': totals(readings)})
        print(json.dumps(results[-1], ensure_ascii=False), flush=True)
    summary = {'manifest_captured_at': manifest.get('captured_at'), 'fields': totals(everything), 'cases': results}
    print(json.dumps({'fields': summary['fields']}, ensure_ascii=False))
    if target is not None:
        target.write_text(json.dumps(summary, ensure_ascii=False, indent=2), encoding='utf-8')
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
