# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\engineering_rules.py
# Copied 2026-12-09 for MI PRO port step P7 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Physical takeoff rules. Contract additional-volume lookups never enter here."""
from decimal import Decimal

def voltage_counts(count, voltage, mix):
    if count is None:return None
    if mix:
        if sum(int(x['count']) for x in mix) != count:
            return None
        counts = {}
        for x in mix:
            counts[x['voltage']] = counts.get(x['voltage'], 0) + int(x['count'])
        return counts
    return {voltage: count} if voltage in ('MV', 'LV', 'HV') else None
def tile_width(counts):
    if not counts or any(k not in ('MV', 'LV') or n is None or not isinstance(n,int) or isinstance(n,bool) or n < 0 for k, n in counts.items()):
        return None
    mv, lv = counts.get('MV', 0), counts.get('LV', 0)
    return (max(Decimal('.4'), Decimal('.3') * mv) if mv else Decimal(0)) + (max(Decimal('.4'), Decimal('.1') * (lv + 1)) if lv else Decimal(0))
def section(surface, count, voltage, mix, width=None, depth=None):
    counts = voltage_counts(count, voltage, mix)
    w = Decimal(str(width)) if width is not None else None
    d = Decimal(str(depth)) if depth is not None else None
    if surface == 'AS':
        if w is None:
            w = Decimal('.20') * (count + 1)
        if d is None and counts and len(counts) == 1:
            d = {'MV': Decimal('.85'), 'LV': Decimal('.65')}.get(next(iter(counts)))
    return w, d, tile_width(counts)
