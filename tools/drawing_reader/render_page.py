"""One drawing page for the order page's viewer — MI PRO port step P4 (docs/horus_asbuilt_port_spec_2026-12-09.md §2.9, §4 P4).

Writes, for one page of a drawing PDF:
  <png>   the page rendered by pymupdf, in the same display coordinates the reader uses (xc.asbuilt.page_document: rotation
          removed), so the reader's boxes and the cable paths sit on it without any transform (HORUS drawing-scene.js draws
          its <image> at the page's width x height the same way)
  <json>  {"schema": "mipro-drawing-page/1", "page", "page_count", "width", "height", "scale", "source_sha",
           "paths": [[x1, y1, x2, y2, color], ...]}   the colored cable edges (xc.drawing_colors.edges, display coordinates)
Show only: nothing here is a quantity. Both files are written beside and renamed, so a reader never sees half a file.
Usage: render_page.py <pdf> --page N --png <file.png> --json <file.json>
Exit 0 done, 2 the page does not exist or the PDF cannot be read, 64 bad arguments.
"""
import hashlib
import json
import os
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
SCHEMA = 'mipro-drawing-page/1'
MAX_PIXELS = 2400  # the long side of the PNG; enough to read a 12.5AS label at full zoom, small enough to load fast


def _atomic(target: Path, data: bytes) -> None:
    part = target.with_name(target.name + '.' + str(os.getpid()) + '.part')   # two renders of one page never share it
    part.write_bytes(data)
    os.replace(part, target)


def render(raw: bytes, page_no: int):
    sys.path.insert(0, str(HERE))
    import xc
    xc.DATA.update({'cable_palette.json': str(HERE / 'data' / 'cable_palette.json'),
                    'drawing_symbol_rules.json': str(HERE / 'data' / 'drawing_symbol_rules.json')})
    from xc.asbuilt import page_document
    from xc.drawing_colors import edges
    doc = page_document(raw)
    if not 1 <= page_no <= len(doc):
        raise ValueError('صفحة غير موجودة')
    page = doc[page_no - 1]
    w, h = float(page.rect.width), float(page.rect.height)
    scale = min(2.0, MAX_PIXELS / max(w, h, 1.0))
    import pymupdf as fitz
    png = page.get_pixmap(matrix=fitz.Matrix(scale, scale), alpha=False).tobytes('png')
    sha = hashlib.sha256(raw).hexdigest()
    paths = [[round(float(a[0]), 1), round(float(a[1]), 1), round(float(b[0]), 1), round(float(b[1]), 1), str(color)]
             for a, b, color in edges(page, sha)]
    meta = {'schema': SCHEMA, 'page': page_no, 'page_count': len(doc), 'width': round(w, 3), 'height': round(h, 3), 'scale': round(scale, 4),
            'source_sha': sha, 'paths': paths}
    return png, meta


def main(argv):
    args = argv[1:]
    if not args or args[0].startswith('--'):
        print(__doc__, file=sys.stderr)
        return 64
    pdf, opts = Path(args[0]), {}
    i = 1
    while i < len(args):
        if args[i] in ('--page', '--png', '--json') and i + 1 < len(args):
            opts[args[i]] = args[i + 1]
            i += 2
        else:
            print('unknown argument: ' + args[i], file=sys.stderr)
            return 64
    if not {'--page', '--png', '--json'} <= set(opts) or not opts['--page'].isdigit():
        print(__doc__, file=sys.stderr)
        return 64
    try:
        png, meta = render(pdf.read_bytes(), int(opts['--page']))
    except (ValueError, RuntimeError, OSError) as e:
        print(json.dumps({'schema': SCHEMA, 'status': 'failed', 'error': type(e).__name__ + ': ' + str(e)[:300]},
                         ensure_ascii=False))
        return 2
    try:
        _atomic(Path(opts['--png']), png)
        _atomic(Path(opts['--json']), json.dumps(meta, ensure_ascii=False).encode('utf-8'))
    except OSError as e:  # another render of the same page holds the file: its result is the same page
        print(json.dumps({'schema': SCHEMA, 'status': 'failed', 'error': 'OSError: ' + str(e)[:300]}, ensure_ascii=False))
        return 2
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
