# Adapted from HORUS (read-only source): C:\laragon\www\horus\scripts\render\commands\asbuilt_extract.py
# (the `asbuilt-extract` helper command that pdf_render.py dispatches). MI PRO port step P1
# (docs/horus_asbuilt_port_spec_2026-12-09.md §1, §4 P1). The reading itself is the copied xc package, unchanged.
"""HORUS as-built reader for MI PRO — show only.

Runs xc.asbuilt.extract (the HORUS pymupdf reader) on one drawing PDF and prints, as JSON:
  extraction          the reader's output, byte-for-byte the HORUS shape (observations, metadata_readings, pages, ...)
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


def run(raw, pages=None):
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
    # asbuilt_extract.run: the accessory rows HORUS inserts (one per location)
    kept, insert = [], []
    for i, r in enumerate(out['observations']):
        if r['kind'] in ('pipe', 'joint', 'termination') and not any(same_location(r, x) for x in kept):
            kept.append(r)
            insert.append(i)
    sha = hashlib.sha256(raw).hexdigest()
    inventory, ends = [], []
    doc = page_document(raw)
    for p in out['pages']:
        page = doc[p['page'] - 1]
        rows = detect(page, sha, p['page'])
        inventory.extend(rows)
        paths = [{'id': str(i), 'color': color, 'points': [a, b]} for i, (a, b, color) in enumerate(edges(page, sha))]
        boxes = [(r['type'], box) for r in rows for box in (r.get('symbol_boxes') or [r['bbox']])]
        by_kind = {}
        for x, y in terminals(paths):
            kind = next((t for t, b in boxes if b[0] - .3 <= x <= b[2] + .3 and b[1] - .3 <= y <= b[3] + .3), 'no_symbol')
            by_kind[kind] = by_kind.get(kind, 0) + 1
        ends.append({'page': p['page'], 'total': sum(by_kind.values()), 'by_symbol': by_kind})
    return {'schema': SCHEMA, 'reader': VERSION, 'source_sha': sha, 'extraction': out, 'accessory_insert': insert,
            'equipment_inventory': inventory, 'cable_ends': ends}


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
