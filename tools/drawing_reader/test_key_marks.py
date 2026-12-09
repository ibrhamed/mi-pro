"""P2 check (docs/horus_asbuilt_port_spec_2026-12-09.md §4 P2): the owner key's marks on a made-up drawing.

A one-page PDF with a red cable route (xc reads «3+1AS» itself; the layer only adds the key's note there) and the key's labels on it: «AS25», «I6», «AS3+1», «3+1AS», «P5X9», «HDD»; a «T1»
away from every route and a «T2» on the route at its end (equipment names, never segments); a «NG13» on a cable stroke
inside the sheet's title table (sheet metadata, never takeoff). Every row is counted once, and the key-order segments carry
xc's proposal.cable_count.
Prints one JSON line: the owner_key summary and the rows the layer read. Exit 0 when every expectation holds.
Usage: python -I -B test_key_marks.py   (the reader's venv: pymupdf)
"""
import json
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import pymupdf as fitz  # noqa: E402
import horus_extract  # noqa: E402


def drawing():
    doc = fitz.open()
    page = doc.new_page(width=842, height=595)
    red = (1, 0, 0)
    page.draw_line((60, 300), (560, 300), color=red, width=1.5)        # the cable route
    for x, text in ((80, 'AS25'), (160, 'I6'), (240, 'AS3+1'), (320, '3+1AS'), (400, 'P5X9')):
        page.insert_text((x, 296), text, fontsize=8)                    # labels sitting on the route
    page.insert_text((470, 296), 'AS 12', fontsize=8)
    page.insert_text((420, 312), 'HDD', fontsize=8)                     # beside the «P5X9» crossing
    page.insert_text((700, 120), 'T1', fontsize=8)                      # an equipment name far from any route
    page.insert_text((549, 296), 'T2', fontsize=8)                      # an equipment name on the route at its end
    page.draw_rect(fitz.Rect(600, 400, 820, 560), color=(0, 0, 0), width=1)   # the sheet's title table (date + PAGE)
    for y in (440, 480, 520):
        page.draw_line((600, y), (820, y), color=(0, 0, 0), width=.5)
    page.draw_line((700, 400), (700, 560), color=(0, 0, 0), width=.5)
    page.draw_line((600, 432), (820, 432), color=red, width=1.5)       # a cable stroke drawn through the table
    for x, y, text in ((610, 430, 'NG13'), (610, 470, 'PAGE-'), (640, 470, '1'), (710, 470, '262089911'),
                       (720, 550, '30-07-2026')):
        page.insert_text((x, y), text, fontsize=8)
    return doc.tobytes()


def main():
    out = horus_extract.run(drawing())
    rows = [r for r in out['extraction']['observations'] if (r.get('proposal') or {}).get('key_rule')]
    got = {r['raw_text'].replace(' ', ''): (r['kind'], r.get('length'), r.get('surface'),
                                           (r.get('proposal') or {}).get('joint_allowance'),
                                           (r.get('proposal') or {}).get('pipe_count'),
                                           (r.get('proposal') or {}).get('construction')) for r in rows}
    want = {
        'AS25': ('segment', '25', 'AS', None, None, None),
        'I6': ('segment', '6', 'I', None, None, None),
        'AS3+1': ('segment', '3', 'AS', '1', None, None),
        '3+1AS': ('segment', None, 'AS', None, None, None),   # drawings' order: the length is the reviewer's
        'P5X9': ('pipe', '9', None, None, 5, 'boring'),
        'AS12': ('segment', '12', 'AS', None, None, None),
    }
    k = out['owner_key']
    ok = got == want and len(rows) == len(want) and k['key_order_off_route'] == 1 and k['key_order_at_cable_end'] == 1 \
        and k['key_order_in_frame'] == 1 and k['plus_for_review'] == 1 and k['hdd_marked'] == 1 \
        and all(isinstance((r.get('proposal') or {}).get('cable_count'), int)
                for r in rows if r.get('method') == 'owner_key_order' and r['kind'] == 'segment') \
        and all((r.get('proposal') or {}).get('authority') == 'proposal_only' for r in rows if r.get('method') == 'owner_key_order')
    print(json.dumps({'ok': ok, 'summary': out['owner_key'], 'got': got}, ensure_ascii=False))
    return 0 if ok else 1


if __name__ == '__main__':
    sys.exit(main())
