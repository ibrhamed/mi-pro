"""Owner key marks for the new as-built reader — MI PRO port step P2 (docs/horus_asbuilt_port_spec_2026-12-09.md §2.1,
§2.6, §4 P2, §5 #1-#2).

Source (official, the owner's): «مفاتيح ورموز المخطط» (C:\\Users\\ibrha\\Downloads\\مفاتيح_ورموز_المخطط.pdf, 2026-12-09;
summarised in docs/RESUME_ultra_2026-12-09_b.md «الرموز اللي في الملف الأول»):
  AS25 = asphalt 25 m, NG13 = earth 13 m, T8 = tiles 8 m, I6 = interlock 6 m, CP12 = pulled in an existing pipe (no dig)
  P5X9 = a crossing 9 m long with 5 pipes;  HDD = horizontal drilling
  AS3+1 = 3 m dug + 1 m allowance for the joint — never a 1 m segment of its own
The copied HORUS reader (xc/, unchanged) reads the drawings' own order only (12.5AS, 9X5P) and stops «3+1AS» for review.
This layer adds, on the same words and outside the sheet frame / table (xc.drawing_layout):
  * the key's order «AS25» / «AS 25» / «I6» as segment observations (same shape as xc's, method 'owner_key_order');
  * «P5X9» (P count X length) as pipe observations (same shape as xc's «9X5P»: length, pipe_count, pipe_total);
  * the key's «+1» rule on «AS3+1» (key order): length = the first number, proposal.joint_allowance = the second;
    the drawings' order «3+1AS» / «1+3NG» keeps xc's review (length None) with the key's meaning as a note;
  * «HDD»: a proposal construction='boring' on the nearest segment / pipe of the page (<= 80 pt), else an 'hdd_mark'
    observation for review.
Every row stays a proposal (state 'pending', authority 'proposal_only'): nothing here is a confirmed quantity.
Both orders are accepted; nothing the drawings already read is changed (a note only on the «+» rows; spec §5 #1, #2).
"""
import math
import re
from decimal import Decimal

SURFACES = ('AS', 'NG', 'CP', 'T', 'I')
NUM = r'\d+(?:[.,]\d+)?'
# the key's order: code first («AS25», «AS 25», «AS3+1», «I6»); a word on its own, so «PAGE-1» / «S/12» never match
KEY_SEGMENT = re.compile(r'^(AS|NG|CP|T|I)\s*(' + NUM + r')(?:\s*\+\s*(' + NUM + r'))?$')
# the drawings' order with the joint allowance («3+1AS»), as xc's PATTERN reads it (length None there)
PLUS_SEGMENT = re.compile(r'^(' + NUM + r')\s*\+\s*(' + NUM + r')\s*(AS|NG|CP|T|I)$')
KEY_PIPE = re.compile(r'^P\s*(\d+)\s*[Xx×]\s*(' + NUM + r')$')
HDD = re.compile(r'^HDD$')
HDD_REACH = 80.0
END_REACH = 15.0
KEY_SOURCE = 'owner key «مفاتيح ورموز المخطط» (2026-12-09)'


def _num(text):
    return str(Decimal(text.replace(',', '.')))


def _centre(box):
    return ((box[0] + box[2]) / 2, (box[1] + box[3]) / 2)


def _gap(a, b):
    """Distance between two boxes (0 when they touch)."""
    dx = max(b[0] - a[2], a[0] - b[2], 0)
    dy = max(b[1] - a[3], a[1] - b[3], 0)
    return math.hypot(dx, dy)


def _segment(page_no, box, raw, length, surface, allowance, method, source_id):
    proposal = {'authority': 'proposal_only', 'key_rule': KEY_SOURCE, 'warnings': []}
    if allowance is not None:
        proposal['joint_allowance'] = allowance
        proposal['warnings'].append('مفتاح المالك: «+' + allowance + '» سماح للوصلة، مش مقطع لوحده')
    return {'page': page_no, 'bbox': box, 'raw_text': raw, 'kind': 'segment', 'length': length, 'surface': surface,
            'cable_count': None, 'voltage': None, 'milling_extra': None, 'tile_type': None, 'curb_crossings': None,
            'method': method, 'proposal': proposal, 'state': 'pending', 'source_id': source_id}


def _joined(words):
    """The page words with a key code standing alone and the number right after it on the same line joined into one word
    («AS» «12» -> «AS12», «P5X» «9» stays as written): the PDF splits «AS 12» at the space."""
    out, skip = [], set()
    ws = [w for w in words if str(w[4]).strip()]
    for i, w in enumerate(ws):
        if i in skip:
            continue
        text = str(w[4]).strip().upper()
        if text in SURFACES:
            nxt = next((j for j, v in enumerate(ws) if j != i and j not in skip
                        and re.fullmatch(NUM + r'(?:\+' + NUM + r')?', str(v[4]).strip())
                        and 0 <= v[0] - w[2] <= 6 and min(w[3], v[3]) - max(w[1], v[1]) > 0.5 * (w[3] - w[1])), None)
            if nxt is not None:
                v = ws[nxt]
                skip.add(nxt)
                out.append((min(w[0], v[0]), min(w[1], v[1]), max(w[2], v[2]), max(w[3], v[3]),
                            str(w[4]).strip() + ' ' + str(v[4]).strip()))
                continue
        out.append(tuple(w[:5]))
    return out


def apply(observations, words_by_page, frames_by_page, lines_by_page, source_id, ends_by_page=None):
    """observations: xc.asbuilt.extract()['observations'] (changed in place for the «+1» rule, rows appended).
    words_by_page: {page: [(x0, y0, x1, y1, text, ...)]} as page.get_text('words').
    frames_by_page: {page: zones} from xc.drawing_layout.regions (a word inside is sheet metadata, not takeoff).
    lines_by_page: {page: xc.asbuilt.geometry(page, sha)}: a key-order label counts only on a cable line (xc's
                   count_proposal finds one): «T1» / «I2» naming equipment away from a route is never a segment.
    ends_by_page: {page: [[x, y], ...]} the cable ends (xc.route_contacts.terminals): a key-order label within
                   END_REACH of a cable end names the equipment there («T1» at a transformer), never a segment.
    source_id: xc.asbuilt_segments.source_id(sha, page, kind, box, text) bound to the drawing.
    Returns a summary {'key_order_segments', 'key_order_off_route', 'key_order_at_cable_end', 'key_order_in_frame',
    'key_pipes', 'joint_allowance', 'plus_for_review', 'hdd_marked', 'hdd_unplaced'}."""
    from xc.drawing_layout import contains_box
    from xc.asbuilt import count_proposal
    summary = {'key_order_segments': 0, 'key_order_off_route': 0, 'key_order_at_cable_end': 0, 'key_order_in_frame': 0,
               'key_pipes': 0, 'joint_allowance': 0, 'plus_for_review': 0, 'hdd_marked': 0, 'hdd_unplaced': 0}

    # the drawings' order «3+1AS» / «1+3NG» (both written on the real 172 drawing): which figure is the length is not
    # settled there (the key writes «AS3+1» only), so xc's review stays (length None) and the key's meaning is added as a
    # note — never a guessed length (owner rule: no guessing)
    for r in observations:
        if r.get('kind') != 'segment':
            continue
        m = PLUS_SEGMENT.match(re.sub(r'\s+', '', str(r.get('raw_text') or '')).upper())
        if not m:
            continue
        p = r.get('proposal') or {}
        p['key_rule'] = KEY_SOURCE
        p.setdefault('warnings', []).append('مفتاح المالك: «AS3+1» = 3 م حفر + 1 م سماح للوصلة؛ هنا الترتيب «'
                                            + m.group(1) + '+' + m.group(2) + '» — حدّد الطول في المراجعة')
        r['proposal'] = p
        summary['plus_for_review'] += 1

    for page_no, words in words_by_page.items():
        zones = frames_by_page.get(page_no) or []
        lines = lines_by_page.get(page_no) or []
        ends = (ends_by_page or {}).get(page_no) or []
        added = []
        hdd_boxes = []
        for w in _joined(words):
            text = str(w[4]).strip()
            box = [round(float(v), 3) for v in w[:4]]
            if not text:
                continue
            # the key is printed in capitals (as xc's own pattern): «as12» in a note is not a label
            compact = re.sub(r'\s+', '', text)
            if contains_box(box, zones):
                if KEY_SEGMENT.match(compact) or KEY_PIPE.match(compact):
                    summary['key_order_in_frame'] += 1
                continue
            m = KEY_SEGMENT.match(compact)
            if m:
                surface, length, allowance = m.group(1), _num(m.group(2)), (_num(m.group(3)) if m.group(3) else None)
                cables = count_proposal(box, lines)
                if cables is None:
                    summary['key_order_off_route'] += 1
                    continue
                if any(_gap(box, [x, y, x, y]) <= END_REACH for x, y in ends):
                    summary['key_order_at_cable_end'] += 1
                    continue
                row = _segment(page_no, box, text, length, surface, allowance, 'owner_key_order',
                               source_id(page_no, 'segment', box, text))
                # xc's shape: the count proposal fields sit in proposal itself (cable_count, stable, ...)
                row['proposal'] = {**cables, **row['proposal'],
                                   'warnings': list(cables.get('warnings') or []) + row['proposal']['warnings']}
                added.append(row)
                summary['key_order_segments'] += 1
                if allowance is not None:
                    summary['joint_allowance'] += 1
                continue
            m = KEY_PIPE.match(compact)
            if m:
                count, length = int(m.group(1)), _num(m.group(2))
                added.append({'page': page_no, 'bbox': box, 'raw_text': text, 'kind': 'pipe', 'length': length,
                              'surface': None, 'cable_count': None, 'voltage': None, 'method': 'owner_key_order',
                              'proposal': {'pipe_count': count, 'pipe_total': str(Decimal(length) * count),
                                           'diameter': None, 'supplier': None, 'authority': 'proposal_only',
                                           'key_rule': KEY_SOURCE},
                              'state': 'pending', 'source_id': source_id(page_no, 'pipe', box, text)})
                summary['key_pipes'] += 1
                continue
            if HDD.match(compact):
                hdd_boxes.append((box, text))
        observations.extend(added)
        # HDD: the drilling method of the nearest run on the page (a proposal; the user confirms it)
        runs = [r for r in observations if r.get('page') == page_no and r.get('kind') in ('segment', 'pipe') and r.get('bbox')]
        for box, text in hdd_boxes:
            near = min(runs, key=lambda r: _gap(box, r['bbox']), default=None)
            if near is not None and _gap(box, near['bbox']) <= HDD_REACH \
                    and (near.get('proposal') or {}).get('construction') != 'boring':
                p = near.get('proposal') or {}
                p['construction'] = 'boring'
                p['construction_evidence'] = {'raw_text': text, 'bbox': box, 'gap_pt': round(_gap(box, near['bbox']), 1),
                                              'key_rule': KEY_SOURCE}
                near['proposal'] = p
                summary['hdd_marked'] += 1
            else:
                observations.append({'page': page_no, 'bbox': box, 'raw_text': text, 'kind': 'hdd_mark', 'length': None,
                                     'method': 'owner_key_order', 'state': 'pending',
                                     'proposal': {'construction': 'boring', 'applies_to': None,
                                                  'authority': 'proposal_only', 'key_rule': KEY_SOURCE,
                                                  'warnings': ['«HDD» من غير مقطع قريب: حدّد المقطع في المراجعة']},
                                     'source_id': source_id(page_no, 'hdd_mark', box, text)})
                summary['hdd_unplaced'] += 1
    return summary
