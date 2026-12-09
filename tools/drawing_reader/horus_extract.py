# Adapted from HORUS (read-only source): C:\laragon\www\horus\scripts\render\commands\asbuilt_extract.py
# (the `asbuilt-extract` helper command that pdf_render.py dispatches). MI PRO port step P1
# (docs/horus_asbuilt_port_spec_2026-12-09.md §1, §4 P1). The reading itself is the copied xc package, unchanged.
"""HORUS as-built reader for MI PRO — show only.

Runs xc.asbuilt.extract (the HORUS pymupdf reader) on one drawing PDF and prints, as JSON:
  extraction          the reader's output in the HORUS shape (observations, metadata_readings, pages, ...); with the owner
                      key layer on (default) it also holds the key's rows (method 'owner_key_order', proposal.key_rule)
  accessory_insert    indexes of the pipe/joint/termination observations HORUS would insert (asbuilt_extract.run)
  reader              accessory_reader.VERSION
  equipment_inventory xc.equipment_inventory.detect per read page (HORUS reads it per page the same way); every row keeps
                      action='unknown' and installed_quantity=None
  cable_ends          per page, the cable ends (xc.route_contacts.terminals over xc.drawing_colors.edges) by the inventory
                      symbol they touch (box +-0.3 pt, accessory_reader's contact test), 'no_symbol' when none: an end
                      with no symbol stays unknown (owner rule; HORUS accessory_reader.py:89-91)
Every reading is a proposal (authority 'proposal_only'): nothing here is a confirmed quantity, and the caller
(src/DrawingReader.php) only stores the file for display. The run is blind like HORUS's golden: only the committed palette
and symbol rules (data/), never private owner decisions.

Usage: horus_extract.py <pdf> [--pages 1,2,...] [--out <file>]
The result carries status 'done'. Errors the reader raises as ValueError give {"status": "failed", "error": "..."} with exit
code 2 (as HORUS's pdf_render.py); with --out any other failure is written the same way (exit 1), and the file is replaced
in one rename (DrawingReader runs this detached and reads the file later).
"""
import json
import os
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
SCHEMA = 'horus-xc-extract/1'
# this wrapper's own layers (owner key P2, frames P3, cable paths / milling P7): two results compare (P8, DrawingRevisions)
# only when they come from the same wrapper version — accessory_reader.VERSION ('reader') does not move with them
EXTRACT_VERSION = 'mipro-horus-extract/p7'


def _milling(r, milling_model, section):
    """P7: one AS segment's milling width, both readings («extra» / «total»): the construction is 'boring' when the key's
    HDD marked it, else excavation (no reviewed construction fact exists in MI PRO yet); the trench width from the reader's
    PROPOSED cable count (never a sample-majority guess) — both are proposals the page labels as such."""
    p = r.get('proposal') or {}
    construction = 'boring' if p.get('construction') == 'boring' else 'new_trench'
    widths = p.get('milling_candidates') or []
    width = widths[0]['written_width'] if len(widths) == 1 else None
    n = p.get('cable_count') if p.get('count_basis') != 'sample_majority' else None
    trench = section('AS', n, None, [], None)[0] if isinstance(n, int) and not isinstance(n, bool) else None
    return {'source_id': r.get('source_id'), 'construction': construction, 'written_width': width,
            'candidates': len(widths), 'trench_width': None if trench is None else format(trench.normalize(), 'f'),
            'as_extra': milling_model.derive('AS', construction, width, 'extra', trench),
            'as_total': milling_model.derive('AS', construction, width, 'total', trench)}


def run(raw, pages=None, owner_key=True):
    sys.path.insert(0, str(HERE))
    import xc
    # the committed reader data only (HORUS AsbuiltGolden BLIND_DATA); windows_ocr.ps1 keeps xc's own default path
    xc.DATA.update({'cable_palette.json': str(HERE / 'data' / 'cable_palette.json'),
                    'drawing_symbol_rules.json': str(HERE / 'data' / 'drawing_symbol_rules.json')})
    from xc.asbuilt import extract, page_document
    from xc.accessory_reader import same_location, VERSION
    from xc.equipment_inventory import detect
    from xc.drawing_colors import edges
    from xc.route_contacts import terminals
    import hashlib
    out = extract(raw, pages)
    sha = hashlib.sha256(raw).hexdigest()
    doc = page_document(raw)
    # P2: the owner key's marks (key order «AS25» / «P5X9», «HDD», the «+1» joint allowance) — key_marks.py. Off for the
    # parity measure (horus_golden.py: owner_key=False), so the golden keeps measuring the copied HORUS reader alone.
    import key_marks
    from xc.asbuilt import geometry
    from xc.asbuilt_segments import source_id
    from xc.drawing_layout import regions
    key_pages = {p['page']: doc[p['page'] - 1] for p in out['pages']}
    page_words = {n: pg.get_text('words') for n, pg in key_pages.items()}
    page_zones = {n: regions(pg) for n, pg in key_pages.items()}
    page_paths = {n: [{'id': str(i), 'color': c, 'points': [a, b]} for i, (a, b, c) in enumerate(edges(pg, sha))]
                  for n, pg in key_pages.items()}
    key_summary = key_marks.apply(out['observations'], page_words, page_zones,
                                  {n: geometry(pg, sha) for n, pg in key_pages.items()},
                                  lambda page_no, kind, box, text: source_id(sha, page_no, kind, box, text),
                                  {n: terminals(paths) for n, paths in page_paths.items()}) if owner_key else None
    # P3: the sheet frame (title block, legend, summary table: drawing_layout's 'drawing_frame_anchor_cluster') and the
    # words inside it, per page — src/DrawingSummaryCheck.php reads the summary table from them (HORUS SourceDrawingPage
    # 'excluded_regions' + 'words'); only the frame's words, never the whole page
    from xc.drawing_layout import inside
    frames = []
    for n in sorted(key_pages):
        zones = [z['bbox'] for z in page_zones[n] if z.get('reason') == 'drawing_frame_anchor_cluster']
        words = [[round(float(v), 3) for v in w[:4]] + [str(w[4])] for w in page_words[n]
                 if any(inside(((w[0] + w[2]) / 2, (w[1] + w[3]) / 2), z) for z in zones)]
        frames.append({'page': n, 'zones': [[round(float(v), 3) for v in z] for z in zones], 'words': words})
    # P7: each page's cable edges [x1, y1, x2, y2] for the asphalt runs (src/AsphaltRuns.php, HORUS AsphaltRuns::runs), and the
    # milling width of each AS segment (xc.milling_model.derive, copied): the written width comes only from a milling zone whose
    # leader route and exact length sum tie it to the segment (asbuilt_segments), and «extra or total» is never chosen here —
    # HORUS model_preview: «تحديد هل عرض الكشط إضافي أم كامل؛ لا ينقل إلى P تلقائياً» — so both readings are shown
    from xc import milling_model
    from xc.engineering_rules import section
    cable_paths = [{'page': n, 'paths': [[round(float(v), 2) for v in (*e['points'][0], *e['points'][1])] for e in page_paths[n]]}
                   for n in sorted(key_pages)]
    milling = []
    for r in out['observations']:
        if r.get('kind') != 'segment' or r.get('surface') != 'AS':
            continue
        try:
            milling.append(_milling(r, milling_model, section))
        except Exception as e:  # one odd reading never fails the whole new reader
            milling.append({'source_id': r.get('source_id'), 'error': type(e).__name__ + ': ' + str(e)[:200]})
    # asbuilt_extract.run: the accessory rows HORUS inserts (one per location)
    kept, insert = [], []
    for i, r in enumerate(out['observations']):
        if r['kind'] in ('pipe', 'joint', 'termination') and not any(same_location(r, x) for x in kept):
            kept.append(r)
            insert.append(i)
    inventory, ends = [], []
    for p in out['pages']:
        page = doc[p['page'] - 1]
        rows = detect(page, sha, p['page'])
        inventory.extend(rows)
        paths = page_paths[p['page']]
        boxes = [(r['type'], box) for r in rows for box in (r.get('symbol_boxes') or [r['bbox']])]
        by_kind = {}
        for x, y in terminals(paths):
            kind = next((t for t, b in boxes if b[0] - .3 <= x <= b[2] + .3 and b[1] - .3 <= y <= b[3] + .3), 'no_symbol')
            by_kind[kind] = by_kind.get(kind, 0) + 1
        ends.append({'page': p['page'], 'total': sum(by_kind.values()), 'by_symbol': by_kind})
    return {'schema': SCHEMA, 'reader': VERSION, 'extract_version': EXTRACT_VERSION, 'source_sha': sha, 'extraction': out, 'accessory_insert': insert,
            'equipment_inventory': inventory, 'cable_ends': ends, 'owner_key': key_summary,
            'frames': frames, 'cable_paths': cable_paths, 'milling': milling}


def main(argv):
    args = argv[1:]
    if not args or args[0].startswith('--'):
        print(__doc__, file=sys.stderr)
        return 64
    pdf, pages, target = Path(args[0]), None, None
    i = 1
    while i < len(args):
        if args[i] == '--pages' and i + 1 < len(args):
            pages = [int(v) for v in args[i + 1].split(',') if v.strip()]
            i += 2
        elif args[i] == '--out' and i + 1 < len(args):
            target = Path(args[i + 1])
            i += 2
        else:
            print('unknown argument: ' + args[i], file=sys.stderr)
            return 64
    try:
        result = run(pdf.read_bytes(), pages)
        result['status'] = 'done'
        code = 0
    except ValueError as e:
        result, code = {'schema': SCHEMA, 'status': 'failed', 'error': str(e)}, 2
    except Exception as e:  # with --out the caller runs detached: the reason is kept in the file, never lost
        if target is None:
            raise
        result, code = {'schema': SCHEMA, 'status': 'failed', 'error': type(e).__name__ + ': ' + str(e)[:300]}, 1
    text = json.dumps(result, ensure_ascii=False, default=str)
    if target is None:
        sys.stdout.buffer.write(text.encode('utf-8'))
    else:
        # written beside and renamed: a reader never sees half a file
        part = target.with_name(target.name + '.part')
        part.write_text(text, encoding='utf-8')
        os.replace(part, target)
    return code

if __name__ == '__main__':
    sys.exit(main(sys.argv))
