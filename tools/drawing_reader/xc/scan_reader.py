# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\scan_reader.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Extra segment readings for scanned as-built sketches (hand-written for HORUS; not part of the source copy).

One upright English OCR pass misses most labels on these low-resolution scans: many are written vertically, and some
are an Arabic word beside a bare number. A scanned page is therefore read again, sharpened, at two sizes and three
turns, and the passes vote per position. Every result is a pending proposal for visual review. A number without a
symbol or a work word is never taken, so the sketch's summary table is not read as quantities.
"""
import io
import json
import math
import os
import re
import subprocess
import tempfile
import time
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

import pymupdf as fitz

from . import data_path
from . import horus_marks as marks
from .asbuilt import PATTERN, tess_exe
from .asbuilt_segments import source_id

METHOD = 'scan_multi_pass_ocr'
TESSERACT_SCALES = (3.0, 2.5)
TURNS = (0, 90, 270)
MAX_SIDE = 3500
WINDOWS_SCALES = (3.0, 2.0, 1.6)  # The Arabic engine reads different words at different sizes.
WINDOWS_MAX_SIDE = 2400  # Windows OCR refuses much larger pictures.
SAME_SPOT = 9  # points between the centres of two readings of one label
STRONG = 3  # votes needed to replace a value the page already has
PASS_TIMEOUT = 60

# The work words as the Windows Arabic engine renders them on these scans.
_REMOVE = re.compile(r'^[فقهوم][دكذ]$')  # «فك»: فك، قك، هد، ود، مد
_REFIT = re.compile(r'^(?:و[تبمن]?ر|ومنس)')  # «وتركيب»: وتركب، وبرئ، ورئب، وركس، ومنسب
_BOTH = re.compile(r'^[فقهوم][دكذ]و[تبمن]?ر')  # the two words read as one
_NUMBER = re.compile(r'^[()]*(\d+\.\d+)[()]*([^\dA-Za-z]*)$')
_TILE_PREFIXES = ('سرام', 'سيرام')
_CONCRETE = ('صبه', 'صبة')
_HEADERS = ('سرام', 'سيرام', 'صبه', 'صبة', 'بلاط', 'تراب', 'اسفلت', 'أسفلت')


def is_scanned(page):
    """One picture covers the page and there is practically no vector line work."""
    largest = max((fitz.Rect(i['bbox']).get_area() for i in page.get_image_info()), default=0)
    return largest >= page.rect.get_area() * 0.6 and len(page.get_cdrawings()) < 20


def _picture(page):
    """The page at the scan's own resolution; rendering straight at a larger size blurs the strokes."""
    from PIL import Image
    info = max(page.get_image_info(), key=lambda i: fitz.Rect(i['bbox']).get_area())
    box = fitz.Rect(info['bbox'])
    own = max(info['width'], info['height']) / max(box.width, box.height, 1)
    own = max(1.0, min(own, MAX_SIDE / max(page.rect.width, page.rect.height)))
    pix = page.get_pixmap(matrix=fitz.Matrix(own, own), alpha=False)
    return Image.frombytes('RGB', (pix.width, pix.height), pix.samples).convert('L')


def _upright(box, turn, width, height):
    """A box found in the turned picture, in the upright picture's pixels (PIL turns counter-clockwise)."""
    x0, y0, x1, y1 = box
    if turn == 90:
        return (width - y1, x0, width - y0, x1)
    if turn == 270:
        return (y0, height - x1, y1, height - x0)
    return box


def _straightened(box, angle, width, height):
    """Windows OCR reports boxes in a frame levelled by the text angle it detected; turn them back about the centre."""
    if not angle:
        return box
    turn = math.radians(angle)
    x, y = (box[0] + box[2]) / 2 - width / 2, (box[1] + box[3]) / 2 - height / 2
    half_width, half_height = (box[2] - box[0]) / 2, (box[3] - box[1]) / 2
    cx = width / 2 + x * math.cos(turn) - y * math.sin(turn)
    cy = height / 2 + x * math.sin(turn) + y * math.cos(turn)
    return (cx - half_width, cy - half_height, cx + half_width, cy + half_height)


def _tesseract(exe, image):
    buffer = io.BytesIO()
    image.save(buffer, 'PNG', compress_level=1)
    run = subprocess.run([exe, 'stdin', 'stdout', '-l', 'eng', '--psm', '11', 'tsv'], input=buffer.getvalue(),
                         capture_output=True, timeout=PASS_TIMEOUT, env={**os.environ, 'OMP_THREAD_LIMIT': '1'})
    if run.returncode:
        raise ValueError('tesseract')
    words = []
    for line in run.stdout.decode('utf-8', 'replace').splitlines()[1:]:
        cell = line.split('\t')
        if len(cell) < 12 or not cell[11].strip():
            continue
        x, y, width, height = map(float, cell[6:10])
        words.append({'text': cell[11], 'x': x, 'y': y, 'width': width, 'height': height})
    return words


def _windows(image):
    with tempfile.TemporaryDirectory(prefix='horus-scan-') as folder:
        path = Path(folder) / 'page.png'
        image.save(path, 'PNG', compress_level=1)
        run = subprocess.run(['powershell.exe', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', str(data_path('windows_ocr.ps1')),
                              '-ImagePath', str(path), '-Language', 'ar-SA'], capture_output=True, timeout=PASS_TIMEOUT,
                             creationflags=0x08000000)
    if run.returncode:
        raise ValueError('windows_ocr')
    out = json.loads(run.stdout.decode('utf-8-sig'))
    return out['words'], float(out.get('angle') or 0)


def _suffixed(placed):
    """Labels such as «2.5NG», assembled inside one turned picture."""
    joined = []
    for line in marks._lines(marks._placed(placed)):
        joined.extend(marks._join_line(line))
    for token in joined:
        match = PATTERN.fullmatch(token['text'])
        # A lone «I» after a number is a drawn stroke misread on these scans, not a printed symbol.
        if match and '+' not in match.group(1) and match.group(1).count('.') <= 1 and match.group(2) != 'I':
            yield {'length': match.group(1), 'surface': match.group(2), 'raw': token['text'], 'token': token, 'arabic': None}


def _fold(text):
    return re.sub(r'[ـً-ْ"\'.،]', '', text)


def _worded(placed):
    """A bare decimal beside «فك وتركيب» (interlock relaid), «سيراميك» or «صبه»."""
    for line in marks._lines(marks._placed(placed)):
        numbers, words = [], []
        for word in line:
            match = _NUMBER.fullmatch(word['text'].replace('ـ', ''))
            if match:
                numbers.append((match.group(1), word))
                if match.group(2):
                    words.append((_fold(match.group(2)), word))
            else:
                words.append((_fold(word['text']), word))
        # Two different surface names on one line are the headings of the summary table.
        if len({head for text, _ in words for head in _HEADERS if text.startswith(head)} - {'سيرام', 'صبة', 'أسفلت'}) > 1:
            continue
        for number, spot in numbers:
            reach = 5 * max(spot['height'], 1)
            near = [text for text, word in words
                    if max(word['x'] - (spot['x'] + spot['width']), spot['x'] - (word['x'] + word['width']), 0) <= reach]
            refit = next((text for text in near if _REFIT.match(text)), None)
            remove = next((text for text in near if _REMOVE.match(text)), None)
            joined = next((text for text in near if _BOTH.match(text)), None)
            tile = next((text for text in near if text.startswith(_TILE_PREFIXES) or text in _CONCRETE), None)
            if tile:
                surface, literal = 'T', tile
            elif joined or (refit and remove):
                surface, literal = 'I', joined or remove + ' ' + refit
            else:
                continue
            yield {'length': number, 'surface': surface, 'raw': number + ' ' + literal, 'token': spot, 'arabic': literal}


def readings(page, deadline):
    """Candidate labels of every pass, and the engines that could not run; no pass starts after the deadline."""
    from PIL import Image
    longest = max(page.rect.width, page.rect.height)
    exe = tess_exe()
    jobs, failed = [], set()
    if exe:
        for scale in dict.fromkeys(min(scale, MAX_SIDE / longest) for scale in TESSERACT_SCALES):
            jobs += [('tesseract', scale, turn) for turn in TURNS]
    else:
        failed.add('tesseract')
    if os.name == 'nt':
        for scale in dict.fromkeys(min(scale, WINDOWS_MAX_SIDE / longest) for scale in WINDOWS_SCALES):
            jobs += [('windows', scale, turn) for turn in TURNS]
    else:
        failed.add('windows')
    picture = _picture(page)
    sized = {scale: picture.resize((round(page.rect.width * scale), round(page.rect.height * scale)), Image.LANCZOS)
             for scale in {job[1] for job in jobs}}

    def one(job):
        engine, scale, turn = job
        if time.monotonic() > deadline:
            return engine, None
        image = sized[scale]
        turned = image.rotate(turn, expand=True, fillcolor=255) if turn else image
        try:
            words, angle = (_tesseract(exe, turned), 0.0) if engine == 'tesseract' else _windows(turned)
        except (ValueError, KeyError, OSError, subprocess.TimeoutExpired):
            return engine, None
        placed = [{'text': w['text'], 'x': w['x'] / scale, 'y': w['y'] / scale, 'width': w['width'] / scale,
                   'height': w['height'] / scale} for w in words]
        found = list(_suffixed(placed))
        if engine == 'windows':
            found += list(_worded(placed))
        for reading in found:
            token = reading.pop('token')
            box = (token['x'] * scale, token['y'] * scale, (token['x'] + token['width']) * scale,
                   (token['y'] + token['height']) * scale)
            box = _straightened(box, angle, turned.width, turned.height)
            reading['box'] = tuple(v / scale for v in _upright(box, turn, image.width, image.height))
        return engine, found

    candidates = []
    with ThreadPoolExecutor(max_workers=min(4, os.cpu_count() or 1)) as pool:
        for engine, found in pool.map(one, jobs):
            if found is None:
                failed.add(engine)
            else:
                candidates += found
    return candidates, failed


def _centre(box):
    return (box[0] + box[2]) / 2, (box[1] + box[3]) / 2


def _value(length, surface):
    try:
        return float(length), surface
    except (TypeError, ValueError):
        return None


def vote(candidates):
    """One entry per position: the value most passes read there, a written decimal winning a tie."""
    spots = []
    for reading in candidates:
        if float(reading['length']) <= 0:
            continue
        x, y = _centre(reading['box'])
        spot = next((s for s in spots if abs(x - s['x']) < SAME_SPOT and abs(y - s['y']) < SAME_SPOT), None)
        if spot is None:
            spot = {'x': x, 'y': y, 'readings': []}
            spots.append(spot)
        spot['readings'].append(reading)
    for spot in spots:
        values = [_value(r['length'], r['surface']) for r in spot['readings']]
        count = Counter(values)
        best = max(count, key=lambda v: (count[v], v[0] != int(v[0])))
        agreeing = [r for r, v in zip(spot['readings'], values) if v == best]
        # A surface inferred from an Arabic word stays marked as such, whichever pass came first.
        spot.update(value=best, votes=count[best], chosen=next((r for r in agreeing if r['arabic']), agreeing[0]),
                    others=sorted({r['length'] + r['surface'] for r, v in zip(spot['readings'], values) if v != best}))
    return spots


def _at(box, spot):
    x, y = _centre(box)
    return (abs(x - spot['x']) < SAME_SPOT and abs(y - spot['y']) < SAME_SPOT) or (
        box[0] <= spot['x'] <= box[2] and box[1] <= spot['y'] <= box[3])


def _row(spot, replaced, sha, page_number):
    chosen = spot['chosen']
    box = [round(float(v), 3) for v in chosen['box']]
    warnings = ['قراءة من مخطط ممسوح؛ راجع الطول ونوع السطح على الأصل', 'لم يثبت عدد الكابلات من خطوط متصلة']
    if spot['votes'] == 1:
        warnings.append('ظهرت هذه القيمة في محاولة قراءة واحدة فقط')
    if chosen['arabic']:
        warnings.append('نوع السطح استنتج من كلمة عربية قرئت «' + chosen['arabic'] + '»؛ تأكد منها على الأصل')
    if chosen['surface'] == 'CP':
        warnings.append('تفسير CP غير محسوم لهذا المصدر؛ لا يفترض حفرًا أو سحبًا')
    proposal = {'milling_candidates': [], 'warnings': warnings, 'authority': 'proposal_only', 'scan_votes': spot['votes']}
    others = sorted(set(spot['others']) | set(replaced))
    if others:
        proposal['alternative_readings'] = others
        warnings.append('قراءات أخرى لنفس الموضع: ' + '، '.join(others))
    return {'page': page_number, 'bbox': box, 'raw_text': chosen['raw'], 'kind': 'segment', 'length': chosen['length'],
            'surface': chosen['surface'], 'cable_count': None, 'voltage': None, 'milling_extra': None, 'tile_type': None,
            'curb_crossings': None, 'state': 'pending', 'method': METHOD, 'proposal': proposal,
            'source_id': source_id(sha, page_number, 'segment', box, chosen['raw']), 'source_sha': sha}


def _broken(row_length, length):
    """«5» or «20» where «2.5» or «2.0» is written: the decimal point or the leading digits were lost."""
    return bool(row_length) and '.' not in row_length and '.' in length and length.replace('.', '').endswith(row_length)


def _overlaps(left, right):
    width = min(left[2], right[2]) - max(left[0], right[0])
    height = min(left[3], right[3]) - max(left[1], right[1])
    small = min((left[2] - left[0]) * (left[3] - left[1]), (right[2] - right[0]) * (right[3] - right[1]))
    return width > 0 and height > 0 and width * height > 0.3 * max(small, 1)


def tidy(rows):
    """On a scan a zero length, a bare «1I» and the tail of a longer label are misreadings, not segments."""
    segments = [r for r in rows if r['kind'] == 'segment' and r.get('length') is not None]

    def junk(row):
        length = row['length']
        if _value(length, None) == (0.0, None):
            return True
        if '.' in length:
            return False
        return row.get('surface') == 'I' or any(
            other.get('surface') == row.get('surface') and _broken(length, other['length']) and _overlaps(row['bbox'], other['bbox'])
            for other in segments)

    dropped = [r for r in segments if junk(r)]
    for row in segments:
        # These sketches write one decimal («2.0»), so a whole number may have lost its point.
        if '.' not in row['length'] and row not in dropped and row.get('proposal') is not None:
            row['proposal'].setdefault('warnings', []).append('طول بلا علامة عشرية؛ تأكد أنها لم تسقط (مثل 20 بدل 2.0)')
    return [r for r in rows if r not in dropped], len(dropped)


def merge(rows, spots, sha, page_number):
    """Add the labels the page does not have; replace a value only when several passes agree against it."""
    result = list(rows)
    for spot in sorted(spots, key=lambda s: -s['votes']):
        near = [r for r in result if r['kind'] == 'segment' and _at(r['bbox'], spot)]
        if any(_value(r.get('length'), r.get('surface')) == spot['value'] for r in near):
            continue
        broken = near and all(r.get('surface') == spot['value'][1] and _broken(r.get('length'), spot['chosen']['length']) for r in near)
        if near and not broken and (spot['votes'] < STRONG or any(r['method'] == METHOD for r in near)):
            label = spot['chosen']['length'] + spot['chosen']['surface']
            for row in near:
                row['proposal'].setdefault('warnings', []).append('قراءة أخرى لنفس الموضع: ' + label)
            continue
        result = [r for r in result if r not in near]
        result.append(_row(spot, [r['raw_text'] for r in near], sha, page_number))
    return result


def extend(page, rows, sha, page_number, deadline):
    """(rows, notes) for one page; a page that is not a scan comes back unchanged and without notes."""
    if not is_scanned(page):
        return rows, []
    prefix = 'صفحة ' + str(page_number) + ': '
    if time.monotonic() > deadline:
        return rows, [prefix + 'لم تنفذ القراءة الإضافية للرسم الممسوح لضيق المهلة؛ قسّم الملف']
    candidates, failed = readings(page, deadline)
    notes = [prefix + 'رسم ممسوح؛ أضيفت قراءة متعددة الزوايا، وكل ناتجها مقترح يراجع على الأصل']
    if 'tesseract' in failed:
        notes.append(prefix + 'لم تكتمل قراءة الوسوم الإنجليزية بكل الزوايا')
    if 'windows' in failed:
        notes.append(prefix + 'لم تكتمل قراءة الكلمات العربية (فك وتركيب، سيراميك، صبه)؛ راجعها يدويًا')
    rows, dropped = tidy(merge(rows, vote(candidates), sha, page_number))
    if dropped:
        notes.append(prefix + 'أسقطت قراءات مجتزأة أو صفرية من الرسم الممسوح، عددها ' + str(dropped))
    return rows, notes
