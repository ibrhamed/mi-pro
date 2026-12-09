# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\confirmed_lengths.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Explicit owner decisions; never a general decimal repair heuristic.
Generic form of the source module: the decisions (drawing sha, page, original text, label centre, confirmed value, evidence) are
operational data, so they live in the private confirmed_lengths.json (horus:import-source-rules); no file = no decisions.
The match and the written fields are the source's: same page, same raw text, label centre within the tolerance (3 in the source).
"""
import json
from . import data_path


def apply(sha, observations):
    path = data_path('confirmed_lengths.json')
    decisions = json.loads(path.read_text(encoding='utf8')).get(sha, []) if path.exists() else []
    for d in decisions:
        for r in observations:
            b = r.get('bbox', [])
            if r.get('page') == d['page'] and r.get('raw_text') == d['original_text'] and len(b) == 4 and abs((b[0] + b[2]) / 2 - d['centre'][0]) < d['tolerance'] and abs((b[1] + b[3]) / 2 - d['centre'][1]) < d['tolerance']:
                r['length'] = d['value']; r['proposal'] = r.get('proposal') or {}
                r['proposal']['length_confirmation'] = {'value': d['value'], 'original_text': d['original_text'], 'authority': d['authority'], 'evidence': d['evidence']}
