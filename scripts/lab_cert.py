# The lab certificate («شهادة إنجاز اختبارات المختبر») read from the page image -> the «كمية العينات» of each test.
#
# Ported from the owner's mq-cert-verify\engine\lab.py (+ number() / rows() of engine\certificate.py, ADR-079 / ADR-097;
# docs/design_reading_batch_lab_matlist_2026-12-12.md §3-أ): a row is taken only when it proves itself (total = count ×
# the contract price of one test), a count of 1 never from a «1» alone. Changes for MI PRO: the unit prices come from the
# caller (contract_items, 2021), Tesseract is extract_pdf.py's own call (no pytesseract), Windows OCR is winrt_ocr.ps1
# -Words, and the whole reading is kept ONLY when the certificate's printed total equals the sum of the proven rows
# (owner rule) — else no number at all. The approved statement («بيان الأعمال») carries the same codes: never read.
# A file with no certificate page (test sheets, the visual inspection) is not judged at all: no block.
#
# Output (OcrService appends it to the document's text; OcrService::parseLabCertificatePdf reads it):
#   --- LAB CERTIFICATE GRID ---
#   LABGRID|confirmed|<total>                 then   LABGRID|<code>|<qty>|<price>|<total>|<proof votes>
#   LABGRID|unconfirmed|<why>                 and no row
#   or the text NOT_A_CERTIFICATE (no page shows lab codes with prices / amounts): no block is added
#
# Usage: lab_cert.py <pdf|image> --prices code=price,... [--tmp <dir for the page images>]
#        lab_cert.py --words <fixture.json> --prices ...   (tests)
import json
import os
import re
import subprocess
import sys
import tempfile
import time
from concurrent.futures import ThreadPoolExecutor
from statistics import median

GRID_HEADER = "--- LAB CERTIFICATE GRID ---"
NOT_A_CERTIFICATE = "NOT_A_CERTIFICATE"
MAX_PAGES, MAX_COUNT = 12, 500
DPI = 200
BUDGET_SECONDS = 60.0    # every OCR call ends inside it; under OcrService's own limit (75 s), which kills the tree
WORKERS = 4              # pages read at the same time (the OCR engines are processes of their own)
MIN_CODES = 3            # a certificate page shows at least 3 of the lab codes (the form lists them all)
WORK_CODES_STATEMENT = 3  # a page with 3 other contract work codes is a statement / BOQ, never the certificate
BLANK_LEVEL = 225  # a pixel darker than this is ink
BLANK_INK = 0.0005  # a page with less ink than this part of it is blank

CODE = re.compile(r"\d{9}")
FIX = str.maketrans("tlIi|!OoESsB", "111111008558")  # OCR letters inside numbers: '2E457.4' -> 28457.4
NUM = re.compile(r"[\d.,]+")
WORK_CODE = re.compile(r"(?<!\d)(?!307)[13-9]0\d{7}(?!\d)")  # a 9-digit contract code outside 307 (orders start with 2)
# an amount inside whatever the OCR glued to it («2,526.00SR», «|3,300.00_», «1,234»), never a part of a longer number
AMOUNT = re.compile(r"(?<![\d.,])(?:\d{1,3}(?:,\d{3})+(?:[.,]\d{2})?|\d{1,3}(?:\.\d{3})+[.,]\d{2}|\d+[.,]\d{2})(?![.,]?\d)")
DATE = re.compile(r"\d{1,4}[./-]\d{1,2}[./-]\d{1,4}")


class TimeUp(Exception):
    pass


def amounts_in(token):
    """The amounts printed in one OCR token, suffixes and dressing ignored (dates are not amounts)."""
    out = []
    raw = token or ""
    # letters are read as digits only inside a number: a junk word of a hidden text layer ('l,ili-l') is no amount
    for t in {raw, raw.translate(FIX) if len(re.findall(r"\d", raw)) >= 3 else raw}:
        if DATE.search(t):
            continue
        for m in AMOUNT.findall(t):
            digits = int(re.sub(r"\D", "", m))
            out.append(digits / 100 if re.search(r"[.,]\d{2}$", m) else float(digits))
    return out


def number(token):
    """OCR number token -> float or None: '1.009.6' -> 1009.6, '6,659.5' -> 6659.5, '007' -> 0.07, '214_5' -> 214.5."""
    raw = token or ""
    digits = len(re.findall(r"\d", raw))
    if not digits or re.search(r"[A-Za-z]", raw) and digits < 2 or re.search(r"[()]", raw):
        return None
    t = re.sub(r"[^\d.,]", "", re.sub(r"(?<=\d)[-_](?=\d)", ".", raw.translate(FIX)))
    t = "0." + t[1:] if re.fullmatch(r"0\d+", t) else t
    if not re.search(r"\d", t) or CODE.fullmatch(t):
        return None
    if "," in t and "." in t:
        t = t.replace(",", "")
    elif "," in t:
        t = t.replace(",", "") if re.fullmatch(r"\d{1,3}(,\d{3})+", t) else t.replace(",", ".")
    if t.count(".") > 1:
        head, _, tail = t.rpartition(".")
        t = head.replace(".", "") + "." + tail
    try:
        return float(t.strip("."))
    except ValueError:
        return None


def rows(words):
    """Words (x0, y0, x1, y1, text) -> rows top to bottom, words left to right. A word joins the row whose mean centre is
    within ¾ of a word height (at least 4 pt)."""
    tol = max(4.0, 0.75 * median([w[3] - w[1] for w in words])) if words else 4.0
    out = []
    for w in sorted(words, key=lambda w: (w[1] + w[3]) / 2):
        y = (w[1] + w[3]) / 2
        r = next((r for r in out if abs(r["y"] - y) <= tol), None)
        if r is None:
            r = {"y": y, "words": []}
            out.append(r)
        r["words"].append(w)
        r["y"] = sum((v[1] + v[3]) / 2 for v in r["words"]) / len(r["words"])
    for r in out:
        r["words"].sort(key=lambda w: w[0])
    return _pair(out, 2.5 * tol)


def _pair(out, gap):
    """A code standing alone a little below (or above) the amounts of its row (scans set slightly askew) joins them."""
    def codeish(w):
        return 8 <= len(w[4]) <= 10 and len(re.findall(r"\d", w[4])) >= 6

    def code_only(r):
        return any(codeish(w) for w in r["words"]) and all(
            codeish(w) or number(w[4]) is None or len(w[4]) <= 2 for w in r["words"])

    def amounts(r):
        return not any(codeish(w) for w in r["words"]) and sum(number(w[4]) is not None for w in r["words"]) >= 2
    i = 0
    while i < len(out) - 1:
        a, b = out[i], out[i + 1]
        if b["y"] - a["y"] <= gap and (code_only(a) and amounts(b) or amounts(a) and code_only(b)):
            a["words"] = sorted(a["words"] + b["words"], key=lambda w: w[0])
            a["y"] = (a["y"] + b["y"]) / 2
            del out[i + 1]
        i += 1
    return out


def _cands(token):
    v = number(token)
    if v is None:
        return set()
    out = {v}
    if v == int(v) and v >= 100:  # «632400»: the decimal point of 6324.00 was lost
        out.add(v / 100)
    return out


def _scan(tokens, price, votes):
    nums = [_cands(t) for t in tokens]
    codes = {t for t in tokens if t in price}
    for i, ai in enumerate(nums):
        for j, qj in enumerate(nums):
            if i == j:
                continue
            for a in ai:
                for q in qj:
                    if q != int(q) or not 2 <= q <= MAX_COUNT or a <= q:  # a count of 1: below, from the row itself
                        continue
                    for code, p in price.items():
                        if abs(a - q * p) < 0.05:
                            with_price = any(abs(v - p) < 0.01 for m, c in enumerate(nums) if m not in (i, j) for v in c)
                            if not (with_price or code in codes):
                                continue  # 825 = 5 × 165 on a cable-kit row: a coincidence without the code or price
                            key = (code, int(q))
                            votes[key] = votes.get(key, 0) + with_price + (code in codes)
    for code in codes:  # ADR-097: total = unit price, two places on the item's own row, so the count can only be 1
        if sum(any(abs(v - price[code]) < 0.01 for v in c) for c in nums) >= 2:
            votes[(code, 1)] = votes.get((code, 1), 0) + 2
    for code in codes:  # the count itself misread: the row's total ÷ its own unit price, both on the row
        p = price[code]
        if any(abs(v - p) < 0.01 for c in nums for v in c):
            for a in {v for c in nums for v in c if v > p}:
                q = a / p
                if abs(q - round(q)) < 1e-6 and 2 <= round(q) <= MAX_COUNT:
                    key = (code, int(round(q)))
                    votes[key] = votes.get(key, 0) + 1


def _y(w):
    return (w[1] + w[3]) / 2


def _aligned(words, price, votes):
    """ADR-097: the form lists every test with its unit price in one fixed order. Scanned askew, a code falls a row away
    from its amounts. When the unit prices down the price column equal, rank by rank and for every rank, the contract
    prices of the codes down the code column, the k-th price row is the k-th item."""
    codes = sorted((w for w in words if w[4] in price), key=_y)
    if len(codes) < 3:
        return
    known = set(price.values())
    cand = [(w, v) for w in words for v in _cands(w[4]) if v in known]
    if not cand:
        return
    x = max((w[0] for w, _ in cand), key=lambda x0: sum(abs(w[0] - x0) <= 15 for w, _ in cand))  # the price column
    col = sorted(((w, v) for w, v in cand if abs(w[0] - x) <= 15), key=lambda t: _y(t[0]))
    if [v for _, v in col] != [price[w[4]] for w in codes]:  # one rank off anywhere and nothing is taken
        return
    tol = max(4.0, 0.75 * sorted(w[3] - w[1] for w in words)[len(words) // 2])
    for (pw, p), cw in zip(col, codes):
        row = [w for w in words if w is not pw and abs(_y(w) - _y(pw)) <= tol]
        nums = [_cands(w[4]) for w in row]
        for i, qi in enumerate(nums):
            for q in qi:
                if q == int(q) and 1 <= q <= MAX_COUNT and any(abs(a - q * p) < 0.05 for j, aj in enumerate(nums) if j != i for a in aj):
                    key = (cw[4], int(q))
                    votes[key] = votes.get(key, 0) + 2


def _tokens(ws):
    """A row's words -> its texts: a number split in two touching pieces joined, a text repeated at the same place kept
    once — so one printed amount is never counted as two."""
    out = []
    for w in ws:
        a = out[-1] if out else None
        if a and 0 <= w[0] - a[2] <= 4 and NUM.fullmatch(a[4]) and NUM.fullmatch(w[4]):
            out[-1] = (a[0], a[1], w[2], max(a[3], w[3]), a[4] + w[4])
        else:
            out.append(tuple(w[:5]))
    one = []
    for w in out:
        if not any(v[4] == w[4] and abs(v[0] - w[0]) < 2 for v in one):
            one.append(w)
    return [w[4] for w in one]


def _total_printed(readings, price, items, total):
    """The certificate's printed total = the sum of the proven rows: the sum stands on a row of its own (no test code, no
    other test's unit price), no printed amount other than a unit price is larger, and with a single proven row the sum is
    also seen once more than that row itself prints it."""
    prices = set(price.values())

    def is_(a, b):
        return abs(a - b) < 0.05

    own_row = False
    for words in readings:
        for r in rows(words):
            toks = _tokens(r["words"])
            raw = [w[4] for w in r["words"]]
            split = [a + b for a, b in zip(raw, raw[1:])  # an amount the OCR cut at its separator («2,» «526.00SR»)
                     if a[-1:] in ",." and b[:1].isdigit() or a[-1:].isdigit() and b[:1] in (",", ".")]
            for t in toks + raw + split:
                if any(v > total + 0.05 and not any(is_(v, p) for p in prices) for v in amounts_in(t)):
                    return False  # a larger amount is printed: the sum is not the certificate's total
            hits = sum(any(is_(v, total) for v in _cands(t)) for t in toks)
            other_price = any(is_(v, p) and not is_(p, total) for t in toks for v in _cands(t) for p in prices)
            if hits == 1 and not other_price and not any(t in price for t in toks):
                own_row = own_row or len(items) > 1
                if len(items) == 1:
                    q = items[0][1]
                    need = 3 if q == 1 else 2  # unit price (q = 1) + the row's total + the certificate's total
                    everywhere = sum(any(is_(v, total) for v in _cands(t)) for rr in rows(words) for t in _tokens(rr["words"]))
                    own_row = own_row or everywhere >= need
    return own_row


def _lab_codes(readings, price):
    return {w[4].strip("|[]{}():;._-") for words in readings for w in words} & set(price)


def _certificate_page(readings, price, codes):
    """A page of the certificate form: 3 lab codes, or a lab code with a unit price / an amount beside it, or (codes not
    read) a price column of 3 different lab unit prices. A test sheet or the visual inspection shows none of these."""
    tokens = [w[4] for words in readings for w in words]
    money = [v for t in tokens for v in amounts_in(t)]
    if len({p for p in price.values() if any(abs(v - p) < 0.01 for v in money)}) >= 3 or len(codes) >= MIN_CODES:
        return True
    if not codes:
        return False
    return any(v >= min(price.values()) for v in money) or any(abs(v - price[c]) < 0.01 for t in tokens for v in _cands(t) for c in codes)


def read_page(readings, price):
    """One page's readings (lists of words) -> (state, items, total); state: «confirmed», «unconfirmed» (a certificate
    page that does not prove itself, or an unrecognised page with a row «count x lab unit price»), «statement», «other»
    (not a certificate page) or «unread» (no reader gave a word)."""
    if not any(readings):
        return "unread", [], 0.0
    votes, works = {}, set()
    codes = _lab_codes(readings, price)
    for words in readings:
        for w in words:
            works.update(WORK_CODE.findall(w[4]))
        for r in rows(words):
            _scan(_tokens(r["words"]), price, votes)
        _aligned(words, price, votes)
    if not _certificate_page(readings, price, codes):
        # not recognised as the form, yet a row proves a count of a lab test: it may be the certificate -> «راجع»
        return "unconfirmed" if votes and len(works) < WORK_CODES_STATEMENT else "other", [], 0.0
    if len(works) >= WORK_CODES_STATEMENT:
        return "statement", [], 0.0
    best = {}
    for (code, q), v in votes.items():
        if code not in best or v > best[code][1]:
            best[code] = (q, v)
    if len(codes) < MIN_CODES or not best:
        return "unconfirmed", [], 0.0  # lab codes with money on the page and nothing proven: it may hold counts
    items = [(c, q, v) for c, (q, v) in sorted(best.items())]
    total = round(sum(q * price[c] for c, q, _ in items), 2)
    if not _total_printed(readings, price, items, total):
        return "unconfirmed", [], 0.0
    return "confirmed", items, total


def block(results, price, incomplete=""):
    """The text block of the document from its pages' results (read_page), or NOT_A_CERTIFICATE."""
    states = {state for state, _, _ in results}
    if not incomplete and "unread" in states:
        incomplete = "page_not_read"
    if incomplete:
        return GRID_HEADER + "\nLABGRID|unconfirmed|" + incomplete
    if not states - {"other"}:
        return NOT_A_CERTIFICATE
    confirmed = [(items, total) for state, items, total in results if state == "confirmed"]
    bad = "unconfirmed" in states
    distinct = {tuple((c, q) for c, q, _ in items) for items, _ in confirmed}
    if bad or len(distinct) != 1:
        why = "total_not_proven" if bad else ("two_certificates" if len(distinct) > 1 else "no_rows")
        return GRID_HEADER + "\nLABGRID|unconfirmed|" + why
    items, total = confirmed[0]
    lines = [GRID_HEADER, f"LABGRID|confirmed|{total:.2f}"]
    lines += [f"LABGRID|{c}|{q}|{price[c]:.2f}|{q * price[c]:.2f}|{v}" for c, q, v in items]
    return "\n".join(lines)


def _winrt_words(png, timeout=30.0):
    script = os.path.join(os.path.dirname(os.path.abspath(__file__)), "winrt_ocr.ps1")
    if os.name != "nt" or not os.path.isfile(script):
        return []
    try:
        p = subprocess.run(["powershell", "-NoProfile", "-ExecutionPolicy", "Bypass", "-File", script, "-ImagePath", png,
                            "-Lang", "en-US", "-Words"], capture_output=True, timeout=timeout, encoding="utf-8",
                           errors="ignore")
        got = json.loads((p.stdout or "").strip().lstrip("\ufeff") or "[]")
        k = DPI / 72
        return [(x / k, y / k, (x + w) / k, (y + h) / k, str(t).strip()) for x, y, w, h, t in got if str(t).strip()]
    except Exception:
        return []


def _blank(img):
    """A page with almost no ink (the back of a two-sided scan); the scanner's shadow on the margins is left out."""
    w, h = img.size
    inner = img.crop((w // 25, h // 25, w - w // 25, h - h // 25))
    return sum(inner.histogram()[:BLANK_LEVEL]) < BLANK_INK * inner.width * inner.height


def _file_readings(path, price):
    """(page results, why the reading is incomplete) of a PDF / image file."""
    here = os.path.dirname(os.path.abspath(__file__))
    if here not in sys.path:
        sys.path.insert(0, here)  # run with -I (no script folder on the path)
    from PIL import Image
    from extract_pdf import _wh_tsv, find_tesseract, fitz

    tess = find_tesseract()
    k = DPI / 72
    deadline = time.time() + BUDGET_SECONDS

    def left():
        rest = deadline - time.time()
        if rest < 1.0:
            raise TimeUp()
        return rest

    def tesseract(img, psm):
        if not tess:
            return []
        words = _wh_tsv(tess, img, psm, timeout=left())
        left()  # a call cut by the budget gave nothing: the page is not read, never judged
        return [(x / k, y / k, (x + w) / k, (y + h) / k, t) for x, y, w, h, t in words]

    def winrt(img):
        fd, png = tempfile.mkstemp(suffix=".png", prefix="mipro_lab_")
        os.close(fd)
        try:
            img.save(png)
            words = _winrt_words(png, min(30.0, left()))
            left()
            return words
        finally:
            try:
                os.remove(png)
            except OSError:
                pass

    def one(page):
        text, img = page
        readings = [text] if text else []
        res = read_page(readings, price)
        for reader in (winrt, lambda im: tesseract(im, 4), lambda im: tesseract(im, 6)):
            if res[0] in ("confirmed", "statement"):
                return res
            if len(readings) >= 2 + bool(text) and res[0] == "other" and not _lab_codes(readings, price):
                break  # two engines read the page and neither saw a lab code: a third is not asked
            readings.append(reader(img))
            res = read_page(readings, price)
        if res[0] == "unread" and _blank(img):
            return "other", [], 0.0  # no reader gave a word because there is nothing on it
        if res[0] in ("other", "unread") and not _lab_codes(readings, price):
            for turn in (90, 270):  # scanned sideways: the page turned a quarter, by one reader
                turned = img.rotate(turn, expand=True)
                words = winrt(turned) or tesseract(turned, 6)
                if read_page([words], price)[0] not in ("other", "unread"):
                    return read_page([words], price)
        return res

    with fitz.open(path) as doc:
        if doc.page_count > MAX_PAGES:
            return [], "too_many_pages"
        pages = []
        for page in doc:  # rendered here: PyMuPDF is not used from the worker threads
            pix = page.get_pixmap(dpi=DPI, colorspace=fitz.csGRAY)
            pages.append(([tuple(w[:5]) for w in page.get_text("words")],
                          Image.frombytes("L", (pix.width, pix.height), pix.samples)))
    try:
        with ThreadPoolExecutor(max_workers=min(WORKERS, os.cpu_count() or 1)) as pool:
            return list(pool.map(one, pages)), ""
    except TimeUp:
        return [], "time_limit"


def main():
    args = sys.argv[1:]
    try:
        price = {c: float(p) for c, p in (x.split("=") for x in args[args.index("--prices") + 1].split(",")) if float(p) > 0}
        if not price:
            raise ValueError("no unit prices")
        if "--tmp" in args:  # the caller's folder: it removes it even when this run is killed
            tempfile.tempdir = args[args.index("--tmp") + 1]
        if args[0] == "--words":  # tests: saved word lists {"pages": [[reading, ...], ...]}, no OCR
            with open(args[1], encoding="utf-8") as fh:
                data = json.load(fh)
            results = [read_page([[tuple(w) for w in r] for r in pg], price) for pg in data["pages"]]
            why = ""
        else:
            results, why = _file_readings(args[0], price)
        print(json.dumps({"ok": True, "text": block(results, price, why)}, ensure_ascii=False))
    except Exception as exc:
        print(json.dumps({"ok": False, "error": str(exc)}, ensure_ascii=False))


if __name__ == "__main__":
    main()
