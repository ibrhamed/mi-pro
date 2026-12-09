# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\horus_marks.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Spatial mark assembly from HORUS; no source-specific owner decisions."""
import re

_NUMBER = re.compile(r'^\d+(?:\.\d+)?$')
_SYMBOLS = {'AS': 'AS', 'A5': 'AS', 'NG': 'NG', 'N6': 'NG', 'NQ': 'NG', 'T': 'T', 'CP': 'CP'}
_WHOLE_PIPE = re.compile(r'^(\d+(?:\.\d+)?)[xX×]([0-9Il]+)[pP]$')
_MARK_SHAPE = re.compile(r'^([0-9Oo]*)(\.[0-9Oo]+)?(AS|A5|NG|N6|NQ|T|CP)$', re.I)
_FRACTION = re.compile(r'^\.(\d+)(AS|NG|T|CP)$')
_COUNT_P = re.compile(r'^([0-9Il]+)[pP]$')
_X_COUNT = re.compile(r'^[xX×]([0-9Il]+)$')
_X_COUNT_P = re.compile(r'^[xX×]([0-9Il]+)[pP]$')
_NUMBER_X_COUNT = re.compile(r'^(\d+(?:\.\d+)?)[xX×]([0-9Il]+)$')
def _pipe_count(text):
    return str(text).replace('I', '1').replace('l', '1')
def _repair_mark(token):
    """Read a letter O inside a callout as zero. The length itself is not invented."""
    match = _MARK_SHAPE.fullmatch(token)
    if not match or not (match.group(1) or match.group(2)):
        return None
    number = (match.group(1) + (match.group(2) or '')).replace('O', '0').replace('o', '0')
    if not re.fullmatch(r'(?:\d+(?:\.\d+)?|\.\d+)', number):
        return None
    return number + _SYMBOLS[match.group(3).upper()]
_TILE_WORDS = {'سراميك', 'سيراميك', 'سراميد', 'سرامبك', 'بلاط', 'بردورة'}
def _is_tile(text):
    folded = re.sub(r'[\u0640\u064B-\u0652]', '', str(text or '').strip())
    return folded in _TILE_WORDS or folded.startswith(('سرام', 'بلاط', 'بردور'))
def _normalize_token(text):
    """Repair a whole callout. A trailing 7 stays a digit and is never read as T."""
    token = str(text or '').strip().replace('،', ',')
    comma = re.fullmatch(r'(\d+),(\d+)(AS|A5|NG|N6|NQ|T|CP)', token, re.I)
    if comma:
        token = comma.group(1) + '.' + comma.group(2) + comma.group(3)
    if re.fullmatch(r'[Il1][,.]O?NG', token, re.I):
        return '1.0NG'
    if re.fullmatch(r'[,.]O?NG', token, re.I):
        return '.0NG'
    joint = re.fullmatch(r'SP-(\d+)', token, re.I)
    if joint:
        return 'SP' + joint.group(1)
    pipe = _WHOLE_PIPE.fullmatch(token)
    if pipe:
        return pipe.group(1) + 'X' + _pipe_count(pipe.group(2)) + 'P'
    repaired = _repair_mark(token)
    return repaired if repaired else token
def _placed(words):
    placed = []
    for word in words or []:
        if isinstance(word, dict):
            text = str(word.get('text') or '').strip()
            if not text:
                continue
            x = word.get('x')
            placed.append({'text': text, 'x': None if x is None else float(x), 'y': float(word.get('y') or 0),
                           'width': float(word.get('width') or 0), 'height': float(word.get('height') or 0)})
        else:
            text = str(word).strip()
            if text:
                placed.append({'text': text, 'x': None, 'y': 0, 'width': 0, 'height': 0})
    return placed
def _overlaps(left, right):
    width = min(left['x'] + left['width'], right['x'] + right['width']) - max(left['x'], right['x'])
    height = min(left['y'] + left['height'], right['y'] + right['height']) - max(left['y'], right['y'])
    if width <= 0 or height <= 0:
        return False
    small = min(max(left['width'] * left['height'], 1), max(right['width'] * right['height'], 1))
    return width * height / small > 0.3
def _same_text(left, right):
    return _normalize_token(left['text']).upper() == _normalize_token(right['text']).upper()
def _span(text, parts):
    x0 = min(part['x'] for part in parts)
    y0 = min(part['y'] for part in parts)
    x1 = max(part['x'] + part['width'] for part in parts)
    y1 = max(part['y'] + part['height'] for part in parts)
    return {'text': text, 'x': x0, 'y': y0, 'width': x1 - x0, 'height': y1 - y0}
def _near(left, right):
    gap = right['x'] - (left['x'] + left['width'])
    height = max(left['height'], right['height'], 1)
    return -0.4 * height <= gap <= max(2.0 * height, 8)
def _near_tile(left, right):
    gap = right['x'] - (left['x'] + left['width'])
    height = max(left['height'], right['height'], 1)
    return -height <= gap <= max(6.0 * height, 18)
def _lines(words):
    ordered = sorted(words, key=lambda word: (word['y'] + word['height'] / 2, word['x']))
    lines = []
    for word in ordered:
        center = word['y'] + word['height'] / 2
        if lines:
            line = lines[-1]
            height = max([word['height']] + [item['height'] for item in line] + [1])
            midline = sum(item['y'] + item['height'] / 2 for item in line) / len(line)
            if abs(center - midline) <= 0.6 * height:
                line.append(word)
                continue
        lines.append([word])
    for line in lines:
        line.sort(key=lambda word: word['x'])
    return lines
def _date_fragment(line, index, token):
    """A date misread such as 01 10t 2026 is not a tile length."""
    if not re.fullmatch(r'\d{1,2}[tT]', token):
        return False
    neighbors = []
    if index:
        neighbors.append(line[index - 1]['text'].strip())
    if index + 1 < len(line):
        neighbors.append(line[index + 1]['text'].strip())
    return any(re.fullmatch(r'0\d', item) or re.search(r'20\d{2}|/', item) for item in neighbors)
def _join_line(line):
    emitted, index = [], 0
    while index < len(line):
        word = line[index]
        text = word['text'].strip()
        number = _NUMBER.fullmatch(text)
        if number and index + 3 < len(line):
            cross, count, pipe = line[index + 1], line[index + 2], line[index + 3]
            if (re.fullmatch(r'[xX×]', cross['text'].strip()) and re.fullmatch(r'^[0-9Il]+$', count['text'].strip())
                    and re.fullmatch(r'[pP]', pipe['text'].strip())
                    and _near(word, cross) and _near(cross, count) and _near(count, pipe)):
                emitted.append(_span(text + 'X' + _pipe_count(count['text'].strip()) + 'P', (word, cross, count, pipe)))
                index += 4
                continue
        if number and index + 2 < len(line):
            cross, tail = line[index + 1], line[index + 2]
            count_p = _COUNT_P.fullmatch(tail['text'].strip())
            xcount = _X_COUNT.fullmatch(cross['text'].strip())
            if re.fullmatch(r'[xX×]', cross['text'].strip()) and count_p and _near(word, cross) and _near(cross, tail):
                emitted.append(_span(text + 'X' + _pipe_count(count_p.group(1)) + 'P', (word, cross, tail)))
                index += 3
                continue
            if xcount and re.fullmatch(r'[pP]', tail['text'].strip()) and _near(word, cross) and _near(cross, tail):
                emitted.append(_span(text + 'X' + _pipe_count(xcount.group(1)) + 'P', (word, cross, tail)))
                index += 3
                continue
        if text.strip() in {'1', 'I', 'l'} and index + 1 < len(line):
            nxt = line[index + 1]
            following = line[index + 2] if index + 2 < len(line) else None
            if _normalize_token(nxt['text']) == '.0NG' and _near(word, nxt):
                emitted.append(_span('1.0NG', (word, nxt)))
                index += 2
                continue
            if (following and len(nxt['text'].strip()) <= 1 and _normalize_token(following['text']) == '.0NG'
                    and _near(word, following)):
                emitted.append(_span('1.0NG', (word, nxt, following)))
                index += 3
                continue
        if number and index + 1 < len(line) and _near(word, line[index + 1]):
            if _is_tile(line[index + 1]['text']) and _near_tile(word, line[index + 1]):
                emitted.append(_span(text + 'T', (word, line[index + 1])))
                index += 2
                continue
            fraction = _FRACTION.fullmatch(_normalize_token(line[index + 1]['text']))
            if fraction and re.fullmatch(r'\d+', text):
                emitted.append(_span(text + '.' + fraction.group(1) + fraction.group(2), (word, line[index + 1])))
                index += 2
                continue
            glued = _X_COUNT_P.fullmatch(line[index + 1]['text'].strip())
            if glued:
                emitted.append(_span(text + 'X' + _pipe_count(glued.group(1)) + 'P', (word, line[index + 1])))
                index += 2
                continue
            symbol = _SYMBOLS.get(line[index + 1]['text'].strip().upper())
            if symbol and ('.' in text or symbol in {'T', 'CP'}):
                emitted.append(_span(text + symbol, (word, line[index + 1])))
                index += 2
                continue
            if text in {'70', '185', '300'} and line[index + 1]['text'].strip().upper() == 'LT':
                emitted.append(_span(text + 'LT', (word, line[index + 1])))
                index += 2
                continue
        pieces = _NUMBER_X_COUNT.fullmatch(text)
        if pieces and index + 1 < len(line) and re.fullmatch(r'[pP]', line[index + 1]['text'].strip()) and _near(word, line[index + 1]):
            emitted.append(_span(pieces.group(1) + 'X' + _pipe_count(pieces.group(2)) + 'P', (word, line[index + 1])))
            index += 2
            continue
        if text.upper() == 'SP' and index + 1 < len(line) and re.fullmatch(r'\d+', line[index + 1]['text'].strip()) and _near(word, line[index + 1]):
            emitted.append(_span('SP' + line[index + 1]['text'].strip(), (word, line[index + 1])))
            index += 2
            continue
        normalized = _normalize_token(text)
        if _date_fragment(line, index, normalized):
            normalized = re.sub(r'[tT]$', '', normalized)
        emitted.append(_span(normalized, (word,)))
        index += 1
    return emitted
def _dedupe_placed(words):
    kept = []
    for word in words:
        if any(_same_text(word, item) and _overlaps(word, item) for item in kept):
            continue
        kept.append(word)
    return kept