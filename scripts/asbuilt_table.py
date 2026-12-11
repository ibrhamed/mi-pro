"""Batch 31 (D): read the excavation / extension table printed at the bottom of a SCANNED As-Built sketch.

Ported as it is from the owner's reference engine D:\\Deskt\\mq-whsource\\engine\\ingest_asbuilt.py::read_table (ADR-024
there; read-only reference, not edited). What is the same: the grid is found from the ruled lines, every excavation cell
is read by two readers (drawn digit templates + Tesseract) and kept only when they agree, an extension size is accepted
only when extra + inside-trench = total, a cell that is not clear stays empty with a warning — nothing is guessed.
What is changed for MI PRO (and only this):
  - Tesseract is called as a process (scripts/extract_pdf.py find_tesseract), not through pytesseract;
  - the Arabic headers of the two variable columns need «ara»: tessdata = env MIPRO_TESSDATA, else the owner's
    %LOCALAPPDATA%\\maqawelona\\tessdata when it holds ara.traineddata, else Tesseract's own (no «ara» = the column header
    is not read = the column stays «unassigned», as in the reference);
  - each column's state is kept (ok / blank / unsure / unassigned) so MI PRO can tell a blank cell from a cell not read;
  - the result is also printed as a cell block (table_block) that scripts/extract_pdf.py adds to a scanned page's text,
    read by OcrService::scannedLengthTable:
        --- ASBUILT TABLE (cells) ---
        ABEXC|<column>|<value>|<state>        column: asphalt earth tiles reinstall ceramic slab pull joints col<n>
        ABEXT|<size>|<extra>|<trench>|<total>|<state>   size 500 / 300 / 185 / 70; «?» = a cell not read; state ok / unsure
    Only numbers between «|» and lower-case words: no token of it reads as a sketch label («60.2AS», «SP», «300LT»).
Guide v2 (owner, docs/drawing_symbols_guide_v2_2026-12-10.md p1): «the excavation / extension table printed under the
drawing is the base» — the reference's own docstring calls it a reference for the labels (ADR-017 / 024); the newer owner
guide governs (coordinator's design note docs/design_A2_C_D_exit_test_2026-12-11.md, D).

Usage: asbuilt_table.py <image | pdf> [--page N] [--dpi 200]   → one JSON line {ok, page, excavation, states, extension, …}
"""
import json
import os
import re
import subprocess
import sys
import tempfile
from functools import lru_cache

import numpy as np
from PIL import Image, ImageDraw, ImageFont, ImageOps

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from extract_pdf import find_tesseract  # noqa: E402  (the one Tesseract lookup of MI PRO)

BLOCK_HEADER = "--- ASBUILT TABLE (cells) ---"

# حفرية columns, left to right. Five are fixed in every drawing seen; the 2nd and 3rd from the right are drawn as
# ترابي / بلاط or with «فك وتركيب» in place of one of them, so only those two are told apart by their header.
COLS = ["sp", "pull", "slab", "ceramic", None, None, "asphalt"]
VARIABLE = {4: ("tiles", "reinstall"), 5: ("earth", "reinstall")}
# stems of what Tesseract makes of the thin stretched Arabic headers (seen on the approved scans)
STEMS = {"reinstall": ("فك", "قك", "هك", "ترك", "ركيب"), "earth": ("راب", "ثرا", "ترا", "ابى", "ابي"), "tiles": ("بلا", "لاط")}
SIZES = ["500", "300LT", "185LT", "70LT"]  # تمديد groups, left to right
VERSION = "bl13-1+mipro-b31"


def _tessdata() -> str | None:
    env = (os.environ.get("MIPRO_TESSDATA") or "").strip()
    if env and os.path.isdir(env):
        return env
    owner = os.path.join(os.environ.get("LOCALAPPDATA") or os.path.expanduser(r"~\AppData\Local"), "maqawelona", "tessdata")
    if os.path.isfile(os.path.join(owner, "ara.traineddata")):
        return owner
    return None


def _group(idx) -> list[int]:
    out: list[list[int]] = []
    for i in idx:
        if out and i - out[-1][-1] <= 2:
            out[-1].append(i)
        else:
            out.append([i])
    return [int(np.mean(o)) for o in out]


def _deskew(g: Image.Image) -> Image.Image:
    """Rotate so the table's ruled lines are level (scans are off by up to ~1.5°)."""
    small = g.resize((max(1, g.width // 4), max(1, g.height // 4)))
    best = max(range(-20, 21), key=lambda t: (np.asarray(small.rotate(t / 10, fillcolor=255)) < 200).mean(1).max())
    return g.rotate(best / 10, resample=Image.BICUBIC, fillcolor=255)


def _ocr(cell: Image.Image, lang: str = "eng", extra: str = "") -> str:
    """The reference's pytesseract call (--psm 7) as a Tesseract process; "" when Tesseract or the language is missing."""
    tess = find_tesseract()
    if not tess:
        return ""
    c = ImageOps.expand(cell.resize((cell.width * 3, cell.height * 3), Image.LANCZOS), 20, 255)
    fd, path = tempfile.mkstemp(suffix=".png", prefix="mipro_abt_")
    os.close(fd)
    try:
        c.save(path)
        args = [tess, path, "stdout", "--psm", "7", "-l", lang]
        td = _tessdata()
        # review L2 (batch 31): the dir only when it holds EVERY language of this call (an «eng» call keeps Tesseract's own
        # tessdata when the chosen dir has no eng.traineddata)
        if td and all(os.path.isfile(os.path.join(td, f"{lg}.traineddata")) for lg in lang.split("+") if lg):
            args[1:1] = ["--tessdata-dir", td]
        for part in extra.split():
            args.append(part)
        p = subprocess.run(args, capture_output=True, text=True, timeout=20, encoding="utf-8", errors="ignore")
        return (p.stdout or "").strip()
    except Exception:
        return ""
    finally:
        try:
            os.remove(path)
        except OSError:
            pass


GLYPH = (24, 32)  # template size (w, h)


def _norm(a: np.ndarray) -> np.ndarray:
    """A glyph's ink, cropped, centred in a box 0.8 × its height wide (keeps a «1» narrow), resized and centred."""
    ys, xs = np.where(a)
    a = a[ys.min():ys.max() + 1, xs.min():xs.max() + 1]
    h, w = a.shape
    W = max(w, int(0.8 * h))
    box = np.zeros((h, W), bool)
    box[:, (W - w) // 2:(W - w) // 2 + w] = a
    v = np.asarray(Image.fromarray(box.astype(np.uint8) * 255).resize(GLYPH, Image.BILINEAR), float)
    v -= v.mean()
    return v / (np.linalg.norm(v) or 1)


@lru_cache
def _templates() -> dict[str, list[np.ndarray]]:
    """Digits 0-9 drawn in the template's sans-serif fonts (the table is typed in Arial)."""
    out: dict[str, list[np.ndarray]] = {str(d): [] for d in range(10)}
    fonts = []
    for name in ("arial.ttf", "arialbd.ttf", "tahoma.ttf"):
        try:
            fonts.append(ImageFont.truetype(name, 64))
        except OSError:  # not a Windows machine
            pass
    for f in fonts or [ImageFont.load_default(size=64)]:
        for d in out:
            im = Image.new("L", (80, 90), 255)
            ImageDraw.Draw(im).text((8, 4), d, font=f, fill=0)
            out[d].append(_norm(np.asarray(im) < 128))
    return out


def _digit(a: np.ndarray) -> tuple[str, float]:
    """The best-matching digit and its margin over the runner-up (correlation)."""
    v = _norm(a)
    scores = sorted(((max(float((v * t).sum()) for t in ts), d) for d, ts in _templates().items()), reverse=True)
    return scores[0][1], scores[0][0] - scores[1][0]


def _glyphs(cell: Image.Image):
    """Ink of a cell split into glyphs by empty columns: (x0, x1, y0, y1) plus the ink mask."""
    a = np.asarray(cell) < 160
    a[:, :2] = a[:, -2:] = a[:2] = a[-2:] = False
    a[a.mean(1) > 0.3] = False  # a ruled line clipped into the cell
    cols = a.any(0)
    glyphs = []  # (x0, x1, y0, y1)
    x = 0
    while x < len(cols):
        if cols[x]:
            x1 = x
            while x1 + 1 < len(cols) and cols[x1 + 1]:
                x1 += 1
            ys = np.where(a[:, x:x1 + 1].any(1))[0]
            glyphs.append((x, x1, ys[0], ys[-1]))
            x = x1 + 1
        else:
            x += 1
    return glyphs, a


def read_number(cell: Image.Image) -> tuple[float | None, str, bool]:
    """(value, reading, confirmed) of one value cell; value None when the cell is blank («....»).

    The unit «م» is the template's leftmost glyph and starts lower than the digits (no ascender): it is dropped when
    it is alone or clearly lower-topped. Digits are matched against drawn templates; a dot on the digits' baseline
    between digits is the decimal point. confirmed = Tesseract reads the same digits. Raises ValueError (with what
    was seen) when a digit is not clear or the decimal point is ambiguous.
    shortcut: assumes the template's «م» sits left of the number; a cell holding a lone digit with no «م» reads blank.
    """
    glyphs, a = _glyphs(cell)
    h = a.shape[0]
    tall = [gl for gl in glyphs if gl[3] - gl[2] >= 0.3 * h]
    if tall and (len(tall) == 1 or tall[0][2] - min(gl[2] for gl in tall[1:]) > 0.15 * (tall[1][3] - tall[1][2])):
        tall = tall[1:]  # the «م»
    if not tall:
        return None, "", True
    top, bot = min(gl[2] for gl in tall), max(gl[3] for gl in tall)
    size = bot - top + 1
    parts = []  # digit column spans
    for x0, x1, _, _ in tall:
        n = max(1, round((x1 - x0 + 1) / (0.62 * size)))  # touching digits share one column run
        step = (x1 - x0 + 1) / n
        parts += [(int(x0 + k * step), int(x0 + (k + 1) * step)) for k in range(n)]
    digits, weak = "", False
    for a0, a1 in parts:
        d, margin = _digit(a[top:bot + 1, a0:a1])
        digits += d
        weak |= margin < 0.04
    # the decimal point: darkness at the baseline in a gap between digits, read on the grey (scans fade it to ~200)
    gray = np.asarray(cell)
    base = gray[max(0, bot - int(0.35 * size)):bot + 3].astype(int)
    dark = [int(np.clip(225 - base[:, p1 + 1:n0 - 1], 0, None).sum()) for (_, p1), (n0, _) in zip(parts, parts[1:])]
    # measured on the approved scans: a printed point scores ≥1.7 size², specks ≤1.0 size²; between is unclear
    ranked = sorted(range(len(dark)), key=lambda i: -dark[i])
    best = dark[ranked[0]] / size ** 2 if dark else 0
    at = ranked[0] + 1 if best > 1.3 else len(digits)
    text = digits[:at] + ("." + digits[at:] if at < len(digits) else "")
    if weak or 0.5 < best <= 1.3 or (len(dark) > 1 and dark[ranked[1]] / size ** 2 > 0.5):
        raise ValueError(text)  # an unclear digit, a faint point, or two gaps that could each hold the point
    # second opinion on the digits from Tesseract on the same ink (grey, which it reads better than a mask)
    clean = np.full(a.shape, 255, np.uint8)
    for a0, a1 in parts:
        clean[:, a0:a1] = gray[:, a0:a1]
    clean = clean[max(0, top - 4):bot + 5, max(0, parts[0][0] - 6):parts[-1][1] + 7]
    other = _ocr(ImageOps.expand(Image.fromarray(clean), 10, 255), extra="-c tessedit_char_whitelist=0123456789")
    return float(text), text, other.replace(" ", "") == digits


def _cells(ink: np.ndarray, top: int, mid: int, bot: int, n: int):
    """The n value cells (left to right) of one ruled table, with the header box above each, label cell dropped.

    A value cell is a span between column lines under which the top, middle and bottom rules all run. That drops
    the row label (it spans both rows: no middle rule), the gap to the page border and the title block.
    Returns None when the count is not n.
    """
    vx = _group(np.where(ink[mid + 3:bot - 2].mean(0) > 0.93)[0])  # a rule runs the full height; digits never do
    p = max(3, (bot - mid) // 8)
    ruled = lambda y, a, b: ink[y - 3:y + 4, a + p:b - p].any(0).mean()  # noqa: E731
    cols = [(a, b) for a, b in zip(vx, vx[1:]) if b - a > 3 * p and min(ruled(y, a, b) for y in (top, mid, bot)) > 0.6]
    if len(cols) == n + 1:  # the label's own text crosses the middle: of the candidates it is the least ruled there
        cols.remove(min(cols, key=lambda c: ruled(mid, *c)))
    if len(cols) != n:
        return None
    return [((a + p, top + p, b - p, mid - p), (a + p, mid + p, b - p, bot - p)) for a, b in cols]


def read_table(page: Image.Image) -> dict:
    """The حفرية and تمديد values of one As-Built page image (≥200 dpi works best)."""
    w, h = page.size
    g = _deskew(page.convert("L").crop((0, int(h * .7), int(w * .75), h)))
    ink = np.asarray(g) < 200
    faint = np.asarray(g) < 225  # column rules fade on photocopies
    lines = _group(np.where(ink.mean(1) > 0.4)[0])
    if len(lines) < 6:
        raise ValueError("جدول الحفرية غير موجود في الصفحة")
    warnings: list[str] = []
    # MI PRO: states[column] = ok / blank / unsure / unassigned (the reference keeps only the values it is sure of)
    out = {"excavation": {}, "unassigned": [], "extension": {}, "warnings": warnings, "raw": {}, "states": {},
           "excavation_found": False, "extension_found": False, "version": VERSION}

    def read(box, key):
        """(value, confirmed) of a cell; an unclear one is (None, False) with a warning."""
        try:
            v, out["raw"][key], sure = read_number(g.crop(box))
            return v, sure
        except ValueError as e:
            out["raw"][key] = str(e)
            warnings.append(f"خلية «{key}» غير واضحة (قُرئت «{e}») — أدخلها يدوياً")
            return None, False

    # حفرية: 7 value cells
    cells = _cells(faint, *lines[0:3], len(COLS))
    if cells is None:
        warnings.append("تعذر تحديد أعمدة جدول الحفرية — أدخل أطوال الحفر يدوياً")
    out["excavation_found"] = cells is not None
    for i, (hb, vb) in enumerate(cells or []):
        key, where = COLS[i], f"العمود {len(COLS) - i} من اليمين"
        if key == "sp":  # splice points are written as counts like '4-500', not metres: shown, never computed
            if any(y1 - y0 >= 0.3 * (vb[3] - vb[1]) for *_, y0, y1 in _glyphs(g.crop(vb))[0]):
                out["excavation"][key] = out["raw"][key] = _ocr(g.crop(vb))
            continue
        try:
            v, out["raw"][key or where], sure = read_number(g.crop(vb))
        except ValueError as e:
            out["raw"][key or where] = str(e)
            warnings.append(f"خلية «{key or where}» غير واضحة (قُرئت «{e}») — أدخلها يدوياً")
            out["states"][key or f"col{len(COLS) - i}"] = "unsure"
            continue
        if v is None:
            if key is not None:
                out["states"][key] = "blank"
            else:
                out["states"][f"col{len(COLS) - i}"] = "blank"
            continue
        if key is None:
            head = g.crop(hb)
            name = _ocr(head, "ara") + " " + _ocr(head.point(lambda x: 0 if x < 190 else 255), "ara")
            found = [k for k in VARIABLE[i] if any(s in name for s in STEMS[k])]
            key = found[0] if len(found) == 1 else None
        if not sure:  # nothing else checks a حفرية cell: two readers must agree
            warnings.append(f"{where}: قُرئ {v:g} لكن القراءة الثانية لم تؤكده — تأكد وأدخله")
            out["states"][key or f"col{len(COLS) - i}"] = "unsure"
        elif key is None:
            choices = [k for k in VARIABLE[i]]
            out["unassigned"].append({"column": len(COLS) - i, "value": v, "choices": choices})
            warnings.append(f"{where} ({v:g} م): العنوان غير مقروء — حدّده")
            out["states"][f"col{len(COLS) - i}"] = "unassigned"
        else:
            out["excavation"][key] = round(out["excavation"].get(key, 0) + v, 3)
            out["states"][key] = "ok"
    # تمديد: 12 value cells, 3 per size; extra + trench = total confirms a size's three readings together
    cells = _cells(faint, *lines[3:6], 3 * len(SIZES))
    if cells is None:
        warnings.append("تعذر تحديد خلايا جدول التمديد — أدخل أطوال الكابلات يدوياً")
    out["extension_found"] = cells is not None
    for s, size in enumerate(SIZES if cells else []):
        extra, trench, total = (read(cells[3 * s + i][1], f"{size}/{n}")[0] for i, n in enumerate(("extra", "trench", "total")))
        if extra is trench is total is None:
            continue
        ok = None not in (extra, trench, total) and abs(extra + trench - total) < 0.05
        if not ok:
            warnings.append(f"تمديد {size}: الإضافي {extra} + داخل الحفر {trench} ≠ الإجمالي {total} — راجعه")
        out["extension"][size] = {"extra": extra, "trench": trench, "total": total, "verified": ok}
    return out


def _num(v) -> str:
    return "?" if v is None else ("%g" % v)


def table_block(page: Image.Image) -> str:
    """The cell block of one page image for the page's stored text, or "" (no excavation grid on the page)."""
    try:
        t = read_table(page)
    except Exception:
        return ""
    if not t["excavation_found"]:
        return ""
    lines = [BLOCK_HEADER]
    for key, state in t["states"].items():
        value = t["excavation"].get(key) if state == "ok" else None
        if state == "unassigned":
            value = next((u["value"] for u in t["unassigned"] if "col%d" % u["column"] == key), None)
        lines.append("ABEXC|%s|%s|%s" % (key, "" if value is None else "%g" % value, state))
    for size, e in t["extension"].items():
        lines.append("ABEXT|%s|%s|%s|%s|%s" % (re.sub(r"\D", "", size), _num(e["extra"]), _num(e["trench"]), _num(e["total"]),
                                              "ok" if e["verified"] else "unsure"))
    if not t["extension_found"]:
        lines.append("ABNOTE|extension_cells")
    return "\n".join(lines)


def _image_of(path: str, page: int, dpi: int) -> Image.Image:
    if path.lower().endswith(".pdf"):
        try:
            import pymupdf as fitz
        except Exception:
            import fitz  # type: ignore
        doc = fitz.open(path)
        pix = doc[page - 1].get_pixmap(dpi=dpi, colorspace=fitz.csGRAY)
        return Image.frombytes("L", (pix.width, pix.height), pix.samples)
    return Image.open(path)


def main() -> None:
    args = sys.argv[1:]
    if not args:
        print(json.dumps({"ok": False, "error": "missing file path"}))
        return
    page = int(args[args.index("--page") + 1]) if "--page" in args else 1
    dpi = int(args[args.index("--dpi") + 1]) if "--dpi" in args else 200
    try:
        im = _image_of(args[0], page, dpi)
        t = read_table(im)
        print(json.dumps({"ok": True, "page": page, **t, "block": table_block(im)}, ensure_ascii=False))
    except Exception as exc:
        print(json.dumps({"ok": False, "page": page, "error": str(exc)}, ensure_ascii=False))


if __name__ == "__main__":
    main()
