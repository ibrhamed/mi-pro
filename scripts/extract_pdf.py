import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import unicodedata
import warnings

warnings.filterwarnings("ignore")

try:
    import pymupdf as fitz
except Exception:
    import fitz  # type: ignore


def find_tesseract() -> str | None:
    for cand in [
        shutil.which("tesseract"),
        r"C:\Program Files\Tesseract-OCR\tesseract.exe",
        r"C:\Program Files (x86)\Tesseract-OCR\tesseract.exe",
    ]:
        if cand and os.path.isfile(cand):
            return cand
    return None


def tesseract_has_lang(tess: str, lang: str) -> bool:
    try:
        p = subprocess.run(
            [tess, "--list-langs"],
            capture_output=True,
            text=True,
            timeout=8,
            encoding="utf-8",
            errors="ignore",
        )
        return lang in (p.stdout + "\n" + p.stderr).splitlines()
    except Exception:
        return False


def ocr_image_winrt(img_path: str) -> str:
    ps_script = os.path.join(os.path.dirname(os.path.abspath(__file__)), "winrt_ocr.ps1")
    if not os.path.isfile(ps_script):
        return ""
    texts = []
    for lang in ("ar-SA", "en-US"):
        try:
            p = subprocess.run(
                ["powershell", "-NoProfile", "-ExecutionPolicy", "Bypass", "-File", ps_script, "-ImagePath", img_path, "-Lang", lang],
                capture_output=True,
                text=True,
                timeout=20,
                encoding="utf-8",
                errors="ignore",
            )
            t = (p.stdout or "").strip()
            if t:
                texts.append(t)
                if lang == "ar-SA" and len(t) > 25:
                    break
        except Exception:
            continue
    return "\n".join(texts).strip()


OCR_ENGINE_SEPARATOR = "--- OCR ENGINE 2 ---"


def ocr_image(img_path: str) -> tuple[str, str]:
    tess = find_tesseract()
    if tess:
        lang = "ara+eng" if tesseract_has_lang(tess, "ara") else "eng"
        try:
            p = subprocess.run(
                [tess, img_path, "stdout", "-l", lang, "--psm", "6"],
                capture_output=True,
                text=True,
                timeout=25,
                encoding="utf-8",
                errors="ignore",
            )
            txt = (p.stdout or "").strip()
            if txt and (lang == "ara+eng" or len(txt) >= 15):
                # If Tesseract only had English, also try WinRT Arabic to capture Arabic labels
                if lang == "eng":
                    ar_txt = ocr_image_winrt(img_path)
                    if ar_txt:
                        # batch 31 (D): a line between the two readings of the same image (OcrService::OCR_ENGINE_SEPARATOR) —
                        # a sketch label read by both engines is one label, not two (262003121 p.6: 111.4 m for 60.2)
                        return (ar_txt + "\n" + OCR_ENGINE_SEPARATOR + "\n" + txt).strip(), "winrt-ar+tesseract"
                return txt, f"tesseract-{lang}"
        except Exception:
            pass

    winrt_txt = ocr_image_winrt(img_path)
    if winrt_txt:
        return winrt_txt, "winrt-ocr"

    return "", "none"


# ---------------------------------------------------------------------------------------------------------------------
# Warehouse statement grid reader («تقرير موازنة مواد امر عمل», e.g. 262089911 المستودع.jpeg).
# The whole-page OCR of a low-resolution statement screenshot reads only a few of its rows (order 172: 3 of 31), so the
# statement is read cell by cell: the table grid (its ruled lines) is found, each row's code and number cells are cropped,
# upscaled and read digit-only by Tesseract, under several image variants; a cell keeps the reading a strict majority of
# the variants agree on, else it is «?» (not read — never a guess). A cell without ink is blank («»). The columns are the
# statement's fixed right-to-left layout: كود المادة | امر العمل | توصيف المادة | المصروف من الكهرباء | المستخدم بالموقع |
# رجيع | متبقي موازنة | … . Output lines (OcrService::parseWarehouseReportScreen reads them; it checks every row against
# المتبقي = المصروف − المستخدم − الرجيع):  WHGRID|<code>|<TOTAL|WO|>|<issued>|<used>|<returned>|<balance>|<description>
# ---------------------------------------------------------------------------------------------------------------------
WH_GRID_HEADER = "--- WAREHOUSE GRID (cells) ---"
WH_NUM_CHARS = "0123456789-."
# (upscale, threshold; 0 = grey, no threshold) — measured on order 172's statement: each variant alone misreads 1-6 of
# its 155 cells (3 / 8 confusions, dropped digits), never the same cell the same way in a majority of them
WH_VARIANTS = ((4, 130), (5, 130), (4, 120), (4, 140), (4, 0))
WH_LOOKS_LIKE = re.compile(r"(?:موازن[ةه]|المصروف|المسنحدم|المستخدم|TOTAL\s*\)?\s*[89S]\S{5,7})", re.IGNORECASE)


def _wh_runs(flags, gap=1):
    out = []
    for i, f in enumerate(flags):
        if not f:
            continue
        if out and i - out[-1][1] <= gap:
            out[-1][1] = i
        else:
            out.append([i, i])
    return [(a, b) for a, b in out]


def _wh_tsv(tess, img, psm, whitelist=None, timeout=60):
    fd, p = tempfile.mkstemp(suffix=".png", prefix="mipro_wh_")
    os.close(fd)
    try:
        img.save(p)
        args = [tess, p, "stdout", "-l", "eng", "--psm", str(psm)]
        if whitelist:
            args += ["-c", "tessedit_char_whitelist=" + whitelist]
        args.append("tsv")
        r = subprocess.run(args, capture_output=True, text=True, timeout=timeout, encoding="utf-8", errors="ignore")
        words = []
        for ln in (r.stdout or "").splitlines()[1:]:
            c = ln.split("\t")
            if len(c) >= 12 and c[11].strip() != "":
                words.append((int(c[6]), int(c[7]), int(c[8]), int(c[9]), c[11].strip()))
        return words
    except Exception:
        return []
    finally:
        try:
            os.remove(p)
        except Exception:
            pass


def warehouse_grid_rows(img_path: str) -> list:
    """The statement rows read cell by cell (see the block comment above); [] when the image is not that table."""
    tess = find_tesseract()
    if not tess:
        return []
    try:
        from PIL import Image
        import numpy as np
    except Exception:
        return []
    from concurrent.futures import ThreadPoolExecutor

    im = Image.open(img_path).convert("L")
    a = np.asarray(im).astype(int)
    h, w = a.shape
    lines = _wh_runs((a[:, int(w * 0.01):max(int(w * 0.99), 1)] < 235).mean(axis=1) > 0.5)
    if len(lines) < 4:
        return []
    start = 0
    for i, (y0, y1) in enumerate(lines):
        if y1 - y0 >= 8:  # the filled header band: the body starts below the last one
            start = i
    body = lines[start:]
    bands = [(body[i][1] + 1, body[i + 1][0]) for i in range(len(body) - 1) if body[i + 1][0] - body[i][1] > 8]
    if len(bands) < 2:
        return []
    top, bot = bands[0][0], bands[-1][1]
    vl = _wh_runs((a[top:bot, :] < 235).mean(axis=0) > 0.6)
    if vl and w - 1 - vl[-1][1] > 20:
        vl.append((w, w))  # the table's right edge line is not always in the image (cut at the edge)
    cols = [(vl[i][1] + 1, vl[i + 1][0] - 1) for i in range(len(vl) - 1) if vl[i + 1][0] - vl[i][1] > 12]
    if len(cols) < 8:
        return []
    # the statement's own scale: its digits are ~7 px high on a screen capture (order 172), ~25 px on a 200-dpi page;
    # every crop is brought to the same digit height before it is read (the variants were measured at 7 px)
    dh = []
    for (y0, y1) in bands:
        for c in cols[-7:-3]:
            rl = _wh_runs((a[y0 + 2:y1 - 1, c[0] + 2:c[1] - 1] < 160).any(axis=1), gap=1)
            if rl and rl[0][1] - rl[0][0] >= 4:
                dh.append(rl[0][1] - rl[0][0] + 1)
    f = 7.0 / float(sorted(dh)[len(dh) // 2]) if dh else 1.0
    code_c, wo_c, desc_c, iss_c, used_c, ret_c, bal_c = cols[-1], cols[-2], cols[-3], cols[-4], cols[-5], cols[-6], cols[-7]
    if (desc_c[1] - desc_c[0]) < max(c[1] - c[0] for c in (code_c, wo_c, iss_c, used_c, ret_c, bal_c)):
        return []  # not the statement layout: the description is its widest column

    def ink(x0, y0, x1, y1):
        return int((a[y0:y1, x0:x1] < 160).sum())

    def code_boxes(y0, y1):
        x0, x1 = code_c[0] + 1, code_c[1]
        cl = _wh_runs((a[y0:y1, x0:x1] < 160).any(axis=0), gap=max(3, round(3 / f)))
        # the expand / tree icon at the cell's left («⊞», «ı ı») is not part of the code
        left = 0
        while len(cl) >= 2 and cl[0][1] < (x1 - x0) * 0.35 and cl[0][1] - cl[0][0] <= 14 / f:
            left = cl[0][1] + 1
            cl = cl[1:]
        if not cl:
            return []
        cx0 = x0 + max(cl[0][0] - max(2, round(2 / f)), left)
        if x1 >= w - 3 and (a[y0:y1, w - 2:w] < 160).any():
            return None  # the code runs off the image's right edge: its last digit is cut — not read
        rl = [r for r in _wh_runs((a[y0:y1, cx0:x1] < 160).any(axis=1), gap=1) if r[1] - r[0] >= 3]
        if len(rl) < 2:
            return [(cx0, y0, x1, y1)]
        # a code wrapped on two lines («90711009» / «0») is read as one
        return [(cx0, y0 + r0, x1, y0 + r1 + 1) for r0, r1 in rl]

    rows = []
    for (y0, y1) in bands:
        yy0, yy1 = y0 + 2, y1 - 1
        cb = code_boxes(yy0, yy1)
        cells = [cb or [(code_c[0] + 2, yy0, code_c[1] - 1, yy1)]]
        blank = [cb == [], False, False, False, False]
        clipped = cb is None
        for k, c in enumerate((iss_c, used_c, ret_c, bal_c)):
            bx = (c[0] + 2, yy0, c[1] - 1, yy1)
            cells.append([bx])
            blank[k + 1] = ink(*bx) < 4 / (f * f)  # no ink = a blank cell (nothing printed), not a cell that was not read
        rows.append((cells, blank, clipped))

    def read_row(args):
        cells, scale, thr = args
        scale = scale * f
        gap = 60
        parts = []
        for boxes in cells:
            imgs = []
            for bx in boxes:
                c = im.crop(bx)
                c = c.resize((max(1, round(c.width * scale)), max(1, round(c.height * scale))), Image.LANCZOS)
                if thr:
                    c = c.point(lambda p, t=thr: 0 if p < t else 255)
                imgs.append(c)
            sep = round(6 * scale)
            cw = sum(i.width for i in imgs) + sep * (len(imgs) - 1)
            ch = max(i.height for i in imgs)
            cc = Image.new("L", (cw, ch), 255)
            x = 0
            for i in imgs:
                cc.paste(i, (x, (ch - i.height) // 2))
                x += i.width + sep
            parts.append(cc)
        H = max(p.height for p in parts) + 24
        W = sum(p.width for p in parts) + gap * (len(parts) + 1)
        canvas = Image.new("L", (W, H), 255)
        spans = []
        x = gap
        for p in parts:
            canvas.paste(p, (x, (H - p.height) // 2))
            spans.append((x - gap // 2, x + p.width + gap // 2))
            x += p.width + gap
        got = [[] for _ in cells]
        for (l, t, ww, hh, txt) in _wh_tsv(tess, canvas, 6, WH_NUM_CHARS):
            cx = l + ww // 2
            for i, sp in enumerate(spans):
                if sp[0] <= cx < sp[1]:
                    got[i].append((l, txt))
        return ["".join(t for _, t in sorted(g)) for g in got]

    jobs = [(row[0], s, t) for (s, t) in WH_VARIANTS for row in rows]
    with ThreadPoolExecutor(max_workers=max(2, min(8, (os.cpu_count() or 4)))) as ex:
        res = list(ex.map(read_row, jobs))
    n = len(rows)
    readings = [[res[v * n + r] for v in range(len(WH_VARIANTS))] for r in range(n)]
    if os.environ.get("MIPRO_WH_DEBUG"):
        for r in range(n):
            print(r, readings[r], file=sys.stderr)

    def vote(vals, pattern):
        good = [v for v in vals if re.fullmatch(pattern, v)]
        best = max(set(good), key=good.count) if good else None
        return best if best is not None and good.count(best) * 2 > len(vals) else "?"

    # «امر العمل» (TOTAL / the order number of a detail row) and «توصيف المادة»: one text read of each column
    def column_text(c, psm):
        sc = 3 * f
        slot = round(max(y1 - y0 for y0, y1 in bands) * sc) + 24
        canvas = Image.new("L", (round((c[1] - c[0]) * sc) + 40, slot * n), 255)
        for i, (y0, y1) in enumerate(bands):
            cr = im.crop((c[0] + 2, y0 + 2, c[1] - 1, y1 - 1))
            canvas.paste(cr.resize((max(1, round(cr.width * sc)), max(1, round(cr.height * sc))), Image.LANCZOS), (20, i * slot + 12))
        out = [[] for _ in range(n)]
        for (l, t, ww, hh, txt) in _wh_tsv(tess, canvas, psm):
            k = (t + hh // 2) // slot
            if 0 <= k < n:
                out[k].append((t // 30, l, txt))
        return [" ".join(x[2] for x in sorted(o)) for o in out]

    wo_txt = column_text(wo_c, 6)
    desc_txt = column_text(desc_c, 6)

    out = []
    prev_code = ""
    for r in range(n):
        cells, blank, clipped = rows[r]
        code = "" if clipped else "".join(ch for ch in vote([x[0] for x in readings[r]], r"\d{7,9}") if ch.isdigit())
        kind = "TOTAL" if re.search(r"T[O0]TA", wo_txt[r], re.IGNORECASE) else ("WO" if re.search(r"\d{8,}", wo_txt[r]) else "")
        if blank[0] and r > 0 and not rows[r - 1][2]:
            code = prev_code  # a code cell merged over its detail rows and the TOTAL row below them
        prev_code = code
        nums = []
        for k in range(1, 5):
            if blank[k]:
                nums.append("")
            else:
                nums.append(vote([x[k] for x in readings[r]], r"-?\d+(?:\.\d+)?"))
        desc = re.sub(r"[|\r\n]+", " ", desc_txt[r]).strip()
        out.append({"code": code, "kind": kind, "issued": nums[0], "used": nums[1], "returned": nums[2], "balance": nums[3], "desc": desc})
    # the statement shape: most rows carry a material code and a TOTAL / order number
    if sum(1 for o in out if o["code"]) * 2 < n or sum(1 for o in out if o["kind"]) * 2 < n:
        return []
    return out


def warehouse_grid_text(img_path: str) -> str:
    try:
        rows = warehouse_grid_rows(img_path)
    except Exception:
        rows = []
    if not rows:
        return ""
    return WH_GRID_HEADER + "\n" + "\n".join(
        "WHGRID|" + "|".join([o["code"], o["kind"], o["issued"], o["used"], o["returned"], o["balance"], o["desc"][:120]]) for o in rows
    )


def warehouse_grid_document(file_path: str) -> str:
    """The grid block of an image, or of every scanned page of a PDF (rendered at 200 dpi, one «--- PAGE n» block each)."""
    ext = os.path.splitext(file_path)[1].lower()
    if ext != ".pdf":
        return warehouse_grid_text(file_path)
    blocks = []
    doc = fitz.open(file_path)
    for idx, page in enumerate(doc):
        if (page.get_text("text") or "").strip():
            continue
        fd, tmp_png = tempfile.mkstemp(suffix=".png", prefix="mipro_wh_")
        os.close(fd)
        try:
            page.get_pixmap(dpi=200).save(tmp_png)
            g = warehouse_grid_text(tmp_png)
            if g:
                blocks.append(f"--- PAGE {idx + 1} (WAREHOUSE GRID) ---\n{g}")
        finally:
            try:
                os.remove(tmp_png)
            except Exception:
                pass
    return "\n\n".join(blocks)


# ---------------------------------------------------------------------------------------------------------------------
# Material-list grid reader («قائمة المواد (Material List)» of a work-order package, SEC form: S/N | ITEM NO. | MAT Group. |
# DESCRIPTION | UNIT | Planned Quantity | Actual Quantity | Balance, right to left).
# docs/matlist_reader_cause_2026-12-10.md: 18 of the 23 approved golden packages carry this page as a scan — 15 with the
# scanner's own text layer, garbled (no form header survives), 3 with none — and a whole-page OCR reads the table column by
# column and drops its blank cells, so no row can be put together. The page is read here cell by cell, like the warehouse
# statement above (same helpers: _wh_runs / _wh_tsv): the page is turned straight, the 9 column lines and the row bands are
# found, the column titles must read Planned / Actual / Balance, every cell is cropped at the page's own digit height and
# read by Tesseract under several variants, and a cell keeps the reading a strict majority agrees on, else «?» (never a
# guess). A figure must also fit the ink: each «1» a narrow glyph, every other digit a wide one (Tesseract reads a blurred
# «1» as «4» in every variant alike). A row of the table that cannot be read whole (faint S/N, a cell with ink that is not
# read, the table running on past the last row read) is still printed, as «?» — PackageMaterialList then refuses the page.
# Output lines (PackageMaterialList::parse reads them and checks every row: Balance = Planned − Actual, S/N 1, 2, 3 …):
#   MLGRID|<sn>|<code>|<group>|<unit>|<planned>|<actual>|<balance>     «?» = not read, «» = blank cell
# Every threshold below was set on the 11 development packages only (the 7 held-out packages were not looked at).
# ---------------------------------------------------------------------------------------------------------------------
ML_GRID_HEADER = "--- MATERIAL LIST GRID (cells) ---"
# a page is a scan when one image covers >= 90% of it: the 18 scanned material-list pages are one image covering 100% of
# the page; the 5 digital ones carry only a logo image (1% and 9%) or none
ML_SCAN_COVER = 0.9
ML_MAX_PAGE_PT = (900.0, 1250.0)   # the form is printed on A4 (595 x 842 pt), at most A3 (842 x 1191): a larger sheet (a
                                   # drawing) is not read — it would cost seconds and memory for nothing
ML_DPI = 200            # render resolution of a scanned page (the OCR path's own; digit height 14-17 px on the dev pages)
ML_QUICK_DPI = 72       # the cheap first look (0.06 s a page): the form's 9 column lines found on a 72 dpi copy, ±2° in 0.5°
                        # steps, ruling lines thickened by one pixel; on the 11 dev packages it keeps all 11 list pages and
                        # 26 of the 508 other scanned pages — only those are read at ML_DPI (0.8 s a page saved on the rest)
ML_LINE_DARK = 235      # ruling lines are light grey on these scans (252062016: the table's right edge is ~220)
ML_INK = 160            # glyph ink (the warehouse reader's threshold)
ML_FAINT = 200          # faint ink: a cell with >= ML_MIN_INK pixels this dark but not ML_INK-dark is «not read», never blank
ML_MIN_INK = 12         # pixels: less than this is scan noise, not a glyph
ML_HLINE_FILL = 0.5     # a ruling line = a pixel row dark over > 50% of the page width (5%-95%)
ML_VLINE_FILL = 0.85    # a column line = a pixel column dark over > 85% of a band's height
ML_LINE_TOL = 12        # px: a column line's crossings in different bands are the same line within ±12 px (200 dpi)
ML_LINE_SHARE = 0.8     # a column line is crossed in >= 80% of the bands that hold >= 9 crossings
ML_RUNS_ON_LINES = 7    # the table runs on below the last row read when >= 7 of its 9 column lines go on (the signature
                        # box under the form has 5 vertical lines, 252109136)
ML_MIN_COL = 20         # px: the narrowest column of the form (S/N) is ~45 px at 200 dpi; a narrower gap is a double line
ML_INSET = (5, 3, 4, 3)  # px cut off a cell (left, top, right, bottom) so its ruling lines are not read as ink
ML_TEXT_RUN = 6         # px: a text line in a cell is >= 6 px tall (a digit is 14-17 px; a dust speck less)
ML_SKEW = (2.0, 0.5, 0.1)  # deskew: ±2° searched in 0.5° steps, then refined in 0.1° steps (the dev scans are within ±1.2°)
ML_TARGET = 17.0        # digit height every crop is brought to (dev pages: 17 px read best, 85-88% of cells alone)
ML_VARIANTS = ((1.0, 0), (0.9, 0), (1.1, 0), (1.0, 170), (1.15, 170))  # (scale on ML_TARGET, threshold; 0 = grey)
ML_NARROW_MAX = 0.47    # glyph width / digit height: «1» 0.25-0.44, every other digit 0.50-0.78 (dev pages)
ML_DIGIT_W = {"1": (0.25, 0.47), "*": (0.5, 0.8)}  # the width ranges above, per glyph; touching glyphs: + 0.25 per gap
ML_MINUS = (0.3, 0.25, 0.2)  # a leading «-»: at most 0.3 x digit height tall, centred within 0.25, at least 0.2 long
ML_NUM_CHARS = "0123456789."   # «.» is read so that a «7,877» read as «7.877» is refused, not merged into «7877»
ML_UNIT_CHARS = "ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789"
# quantities are whole numbers: none of the 242 planned / actual figures of the 23 approved golden packages has a fraction,
# so a reading with a «.» (a fraction or a thousands separator read wrong) is «not read»
ML_PATTERNS = {"sn": r"[1-9]\d{0,3}", "code": r"0?[1-9]\d{6}", "group": r"[1-9]\d{9}", "unit": r"[A-Z][A-Z0-9]{0,3}",
               "planned": r"\d+", "actual": r"\d+", "balance": r"\d+"}
ML_SHAPE_CHECKED = ("sn", "code", "group", "planned", "actual", "balance")
# the column titles over Planned / Actual / Balance: at least 2 of these words must be read (the form, not another table)
ML_TITLE_WORDS = (r"PLAN", r"ACTU", r"BAL", r"QUANT")   # the grey shade blurs them: «Balerce», «Actua Quantny» (252062016)


def ml_page_fits(page) -> bool:
    """The page is A4 / A3 sized (ML_MAX_PAGE_PT), either way round."""
    try:
        w, h = sorted((float(page.rect.width), float(page.rect.height)))
        return w <= ML_MAX_PAGE_PT[0] and h <= ML_MAX_PAGE_PT[1]
    except Exception:
        return False


def page_is_scan(page) -> bool:
    """One image covers at least ML_SCAN_COVER of the page (a scanned sheet, whatever text layer the scanner added)."""
    try:
        area = float(page.rect.width * page.rect.height) or 1.0
        best = 0.0
        for img in page.get_images(full=True):
            for r in page.get_image_rects(img[0]):
                best = max(best, float(r.width * r.height) / area)
        return best >= ML_SCAN_COVER
    except Exception:
        return False


def _ml_quick_table(a, np, scale):
    """The form's 9 column lines (5th column the widest) on a low-resolution copy (ML_QUICK_DPI): True = worth reading."""
    from PIL import Image
    h, w = a.shape
    im = Image.fromarray(a)
    lim, coarse, _ = ML_SKEW
    n = int(round(lim / coarse))
    best = None
    for k in range(-n, n + 1):
        r = np.asarray(im.rotate(k * coarse, fillcolor=255)) if k else a
        d = r < ML_LINE_DARK
        dd = d.copy()
        dd[1:] |= d[:-1]
        dd[:-1] |= d[1:]
        hl = _wh_runs(dd[:, int(w * 0.05):int(w * 0.95)].mean(axis=1) > ML_HLINE_FILL, gap=1)
        if best is None or len(hl) > len(best[1]):
            best = (d, hl)
    d, hl = best
    tol = max(2, round(ML_LINE_TOL * scale))
    tall = []
    for i in range(len(hl) - 1):
        y0, y1 = hl[i][1] + 1, hl[i + 1][0]
        if y1 - y0 < 3:
            continue
        dv = d[y0:y1].copy()
        dv[:, 1:] |= d[y0:y1, :-1]
        dv[:, :-1] |= d[y0:y1, 1:]
        cr = [r for r in _wh_runs(dv.mean(axis=0) > ML_VLINE_FILL, gap=1) if r[0] >= 2 and r[1] <= w - 3]
        if len(cr) >= 9:
            tall.append(cr)
    if not tall:
        return False
    xs = sorted((c[0] + c[1]) / 2.0 for b in tall for c in b)
    clusters = []
    for x in xs:
        if clusters and x - clusters[-1][-1] <= tol:
            clusters[-1].append(x)
        else:
            clusters.append([x])
    cand = [sum(c) / len(c) for c in clusters if len(c) >= ML_LINE_SHARE * len(tall)]
    for k in range(len(cand) - 8):
        win = cand[k:k + 9]
        widths = [win[i + 1] - win[i] for i in range(8)]
        if widths[4] == max(widths) and min(widths) >= ML_MIN_COL * scale:
            return True
    return False


def _ml_hlines(a, np):
    w = a.shape[1]
    return _wh_runs((a[:, int(w * 0.05):int(w * 0.95)] < ML_LINE_DARK).mean(axis=1) > ML_HLINE_FILL, gap=2)


def _ml_deskew(im, np):
    """The page turned straight: the angle whose row profile is sharpest (the table rules line up), searched coarse then
    fine (ML_SKEW) on a half-size copy. None when no angle shows 3 ruling lines (not a table: nothing more is done)."""
    from PIL import Image
    small = im.resize((max(1, im.width // 2), max(1, im.height // 2)))
    memo = {}

    def score(ang):
        if ang not in memo:
            r = small.rotate(ang, resample=Image.BILINEAR, fillcolor=255) if ang else small
            prof = (np.asarray(r) < ML_LINE_DARK).mean(axis=1)
            memo[ang] = (float((prof ** 2).sum()), r)
        return memo[ang][0]

    lim, coarse, fine = ML_SKEW
    n = int(round(lim / coarse))
    best = max((round(k * coarse, 1) for k in range(-n, n + 1)), key=lambda x: (score(x), -abs(x)))
    m = int(round(coarse / fine))
    best = max((round(best + k * fine, 1) for k in range(-m + 1, m) if abs(best + k * fine) <= lim + 1e-9),
               key=lambda x: (score(x), -abs(x)))
    if len(_ml_hlines(np.asarray(memo[best][1]), np)) < 3:
        return None
    return im.rotate(best, resample=Image.BICUBIC, fillcolor=255) if best else im


def _ml_ocr_text(im, tess, box, wl, scale=3):
    from PIL import Image
    c = im.crop(box)
    c = c.resize((max(1, c.width * scale), max(1, c.height * scale)), Image.LANCZOS)
    cv = Image.new("L", (c.width + 80, c.height + 40), 255)
    cv.paste(c, (40, 20))
    return " ".join(wd[4] for wd in _wh_tsv(tess, cv, 6, wl))


def _ml_cell_box(c, y0, y1):
    return (c[0] + ML_INSET[0], y0 + ML_INSET[1], c[1] - ML_INSET[2], y1 - ML_INSET[3])


def _ml_structure(im, np, tess):
    """The 8 columns and the body rows of the form, or None when the image is not that table. A row is (y0, y1, whole):
    whole = False for a row of the table that cannot be read (it is printed all «?»)."""
    a = np.asarray(im)
    h, w = a.shape
    d = a < ML_LINE_DARK
    hl = _ml_hlines(a, np)
    if len(hl) < 3:
        return None

    def crossings(y0, y1):
        if y1 - y0 < ML_TEXT_RUN:
            return []
        return [r for r in _wh_runs(d[y0:y1, :].mean(axis=0) > ML_VLINE_FILL, gap=3) if r[0] >= 8 and r[1] <= w - 9]

    bands = [(hl[i][1] + 1, hl[i + 1][0], crossings(hl[i][1] + 1, hl[i + 1][0])) for i in range(len(hl) - 1)]
    tall = [b for b in bands if len(b[2]) >= 9]
    if not tall:
        return None
    # column lines: crossings clustered over the tall bands, kept when crossed in most of them (a description that happens
    # to align, or the scan's page edge, is crossed in a few bands only)
    xs = sorted((c[0] + c[1]) / 2.0 for b in tall for c in b[2])
    clusters = []
    for x in xs:
        if clusters and x - clusters[-1][-1] <= ML_LINE_TOL:
            clusters[-1].append(x)
        else:
            clusters.append([x])
    cand = [sum(c) / len(c) for c in clusters if len(c) >= ML_LINE_SHARE * len(tall)]
    lines = None
    for k in range(len(cand) - 8):  # the form's 9 lines: the 5th column (the description) is the widest
        win = cand[k:k + 9]
        widths = [win[i + 1] - win[i] for i in range(8)]
        if widths[4] == max(widths) and min(widths) >= ML_MIN_COL:
            lines = win
            break
    if lines is None:
        return None
    cols = [(round(lines[i]) + 3, round(lines[i + 1]) - 3) for i in range(8)]
    bal_c, pln_c, code_c, sn_c = cols[0], cols[2], cols[6], cols[7]

    def crosses_all(cr):
        return all(any(abs((c[0] + c[1]) / 2.0 - L) <= ML_LINE_TOL for c in cr) for L in lines)

    def crosses_most(cr):  # the table running on: 7 of its 9 lines go on (one faint line must not hide a row)
        return sum(1 for L in lines if any(abs((c[0] + c[1]) / 2.0 - L) <= ML_LINE_TOL for c in cr)) >= ML_RUNS_ON_LINES

    def text_runs(sub):
        return [r for r in _wh_runs(sub.any(axis=1), gap=2) if r[1] - r[0] >= ML_TEXT_RUN]

    def any_ink(y0, y1, thr):
        return any(int((a[y0 + ML_INSET[1]:y1 - ML_INSET[3], c[0] + ML_INSET[0]:c[1] - ML_INSET[2]] < thr).sum()) >= ML_MIN_INK
                   for c in cols)

    rows, title, last_band = [], None, None
    for bi, (y0, y1, cr) in enumerate(bands):
        if not crosses_all(cr):
            continue
        cc = a[y0 + 3:y1 - 3, code_c[0] + 5:code_c[1] - 4]
        if cc.size == 0:
            continue
        # the column-title band: its code cell holds two text lines («كود المادة» / «ITEM NO.»), a body cell one per row
        code_runs = max((text_runs(cc < t) for t in (ML_INK, min(ML_INK, int(cc.min()) + 60))), key=len)
        sn_runs = text_runs(a[y0 + 2:y1 - 1, sn_c[0] + 3:sn_c[1] - 2] < ML_INK)
        if len(sn_runs) <= 1 and len(code_runs) >= 2:
            if not rows:
                title = (y0, y1)
                continue
            rows.append((y0 + 2, y1 - 1, False))  # a body band that looks like a title: not read, never dropped
            last_band = bi
            continue
        if not sn_runs:
            if rows and any_ink(y0, y1, ML_FAINT):
                rows.append((y0 + 2, y1 - 1, False))  # a row with ink and no S/N read: not read, never dropped
                last_band = bi
            continue
        if len(sn_runs) == 1:
            rows.append((y0 + 2, y1 - 1, True))
        else:  # a faint ruling line merged rows into one band: split at the S/N text lines
            cuts = [y0 + 2] + [y0 + 2 + (sn_runs[k][1] + sn_runs[k + 1][0]) // 2 for k in range(len(sn_runs) - 1)] + [y1 - 1]
            rows.extend((cuts[k], cuts[k + 1], True) for k in range(len(sn_runs)))
        last_band = bi
    if not rows:
        return None
    if title is None:
        y0, y1, _ = rows[0]
        if re.search(r"ITEM|NO\.", _ml_ocr_text(im, tess, _ml_cell_box(code_c, y0 - 2, y1 + 1), ML_UNIT_CHARS + ".")):
            # on a grey-printed scan the column-title band is not told apart by its ink (252112714): its code cell reads
            # «ITEM NO.»
            title = (y0 - 2, y1 + 1)
            rows = rows[1:]
        else:
            # the titles right above the first row: printed on a grey shade, they are one thick dark run (the shade is
            # darker than ML_LINE_DARK, 252109093), else the band between the last two ruling lines above the row
            above = [r for r in hl if r[1] < y0]
            if above and above[-1][1] - above[-1][0] >= 2 * ML_TEXT_RUN:
                title = (above[-1][0], above[-1][1] + 1)
            elif len(above) >= 2:
                title = (above[-2][1] + 1, above[-1][0])
    if not rows or title is None:
        return None
    # the form, not another 8-column table: the titles over the three quantity columns read Planned / Actual / Balance
    # (read with no character list: the titles are in mixed case)
    tbox = (bal_c[0], title[0], pln_c[1], title[1])
    words = (_ml_ocr_text(im, tess, tbox, None) + " " + _ml_ocr_text(im.point(lambda p: 0 if p < 170 else 255), tess, tbox, None)).upper()
    if sum(1 for wd in ML_TITLE_WORDS if re.search(wd, words)) < 2:
        return None
    # the table runs on below the last row read (its column lines go on and an S/N cell there holds ink): a row was missed
    if last_band is not None and last_band + 1 < len(bands):
        y0, y1, _ = bands[last_band + 1]
        rh = sorted(r[1] - r[0] for r in rows)[len(rows) // 2]
        seg = (y0, min(y1, y0 + rh))
        if crosses_most(crossings(*seg)) and int((a[seg[0] + 2:seg[1] - 2, sn_c[0] + 3:sn_c[1] - 2] < ML_FAINT).sum()) >= ML_MIN_INK:
            rows.append((seg[0] + 2, seg[1] - 1, False))
    return a, cols, rows


def _ml_ink_box(a, np, bx):
    """The ink box of a cell, None when blank, «faint» when it holds ink too light to read."""
    x0, y0, x1, y1 = bx
    sub = a[y0:y1, x0:x1] < ML_INK
    ys = np.where(sub.any(axis=1))[0]
    xs = np.where(sub.any(axis=0))[0]
    if len(xs) == 0 or int(sub.sum()) < ML_MIN_INK:
        return "faint" if int((a[y0:y1, x0:x1] < ML_FAINT).sum()) >= ML_MIN_INK else None
    return (x0 + int(xs[0]), y0 + int(ys[0]), x0 + int(xs[-1]) + 1, y0 + int(ys[-1]) + 1)


def _ml_minus(a, np, ib, dh):
    """A leading minus read from the ink: the leftmost columns hold only a thin stroke at the digits' mid-height (it often
    touches the first digit on these scans, so it is found column by column, not as a separate ink run)."""
    x0, y0, x1, y1 = ib
    sub = a[y0:y1, x0:x1] < ML_INK
    mid = (y1 - y0 - 1) / 2.0
    tall, off, length = ML_MINUS
    k = 0
    while k < sub.shape[1]:
        ys = np.where(sub[:, k])[0]
        if len(ys) == 0:
            if k > 0:
                k += 1
                continue
            break
        if ys[-1] - ys[0] + 1 > tall * dh or abs((ys[0] + ys[-1]) / 2.0 - mid) > off * dh:
            break
        k += 1
    if k >= length * dh and k < sub.shape[1] - length * dh:
        return True, (x0 + k, y0, x1, y1)
    return False, ib


def _ml_shape_ok(a, ib, dh, txt):
    """The reading fits the ink: each «1» a narrow glyph, every other digit a wide one; touching glyphs: the total width."""
    digits = [ch for ch in txt if ch.isdigit()]
    if not digits:
        return False
    sub = a[ib[1]:ib[3], ib[0]:ib[2]] < ML_INK
    runs = [r for r in _wh_runs(sub.any(axis=0), gap=0) if (r[1] - r[0] + 1) >= 0.15 * dh]
    if len(runs) == len(digits):
        return all(((r[1] - r[0] + 1) / dh < ML_NARROW_MAX) == (ch == "1") for r, ch in zip(runs, digits))
    rng = [ML_DIGIT_W["1" if ch == "1" else "*"] for ch in digits]
    lo = sum(r[0] for r in rng)
    hi = sum(r[1] for r in rng) + 0.25 * (len(digits) - 1)
    return lo <= (ib[2] - ib[0]) / dh <= hi


def matlist_grid_rows(img_path: str, quick: bool = True) -> list:
    """The material-list rows read cell by cell (see the block comment above); [] when the image is not that table."""
    tess = find_tesseract()
    if not tess:
        return []
    try:
        from PIL import Image
        import numpy as np
    except Exception:
        return []
    from concurrent.futures import ThreadPoolExecutor

    im = Image.open(img_path).convert("L")
    sc = ML_QUICK_DPI / float(ML_DPI)
    if quick and not _ml_quick_table(np.asarray(im.resize((max(1, round(im.width * sc)), max(1, round(im.height * sc))))), np, sc):
        return []
    im = _ml_deskew(im, np)
    if im is None:
        return []
    st = _ml_structure(im, np, tess)
    if st is None:
        return []
    a, cols, rows = st
    bal_c, act_c, pln_c, unit_c, _desc_c, grp_c, code_c, sn_c = cols
    colmap = (("sn", sn_c), ("code", code_c), ("group", grp_c), ("unit", unit_c), ("planned", pln_c), ("actual", act_c), ("balance", bal_c))
    hs = [ib[3] - ib[1] for (y0, y1, whole) in rows if whole
          and isinstance(ib := _ml_ink_box(a, np, _ml_cell_box(code_c, y0, y1)), tuple)]
    if not hs:
        return []
    dh = float(sorted(hs)[len(hs) // 2])

    def read_cell(args):
        ib, wl, scale, thr, single = args
        c = im.crop((ib[0] - 4, ib[1] - 4, ib[2] + 4, ib[3] + 4))
        sc = scale * ML_TARGET / dh
        c = c.resize((max(1, round(c.width * sc)), max(1, round(c.height * sc))), Image.LANCZOS)
        if thr:
            c = c.point(lambda p, t=thr: 0 if p < t else 255)
        cv = Image.new("L", (c.width + 80, c.height + 40), 255)
        cv.paste(c, (40, 20))
        return "".join(t for (_, t) in sorted((wd[0], wd[4]) for wd in _wh_tsv(tess, cv, 10 if single else 7, wl)))

    cells, jobs, late = [], [], []
    for r, (y0, y1, whole) in enumerate(rows):
        for name, c in colmap:
            ib = _ml_ink_box(a, np, _ml_cell_box(c, y0, y1)) if whole else "faint"
            neg = False
            if isinstance(ib, tuple) and name == "balance":
                neg, ib = _ml_minus(a, np, ib, dh)
            cells.append((r, name, ib, neg))
            if isinstance(ib, tuple):
                single = (ib[2] - ib[0]) <= dh
                for vi, (s, t) in enumerate(ML_VARIANTS):
                    (jobs if vi < 3 else late).append((len(cells) - 1, (ib, ML_UNIT_CHARS if name == "unit" else ML_NUM_CHARS, s, t, single)))
    reads = {}
    with ThreadPoolExecutor(max_workers=max(2, min(8, (os.cpu_count() or 4)))) as ex:
        for k, txt in ex.map(lambda j: (j[0], read_cell(j[1])), jobs):
            reads.setdefault(k, []).append(txt)
        # variants 4 and 5 only where the first 3 do not already agree on one valid reading: 3 of 5 is a strict majority
        # whatever the last two read, so the vote below is the same as with all 5 read
        settled = {k for k, v in reads.items() if len(v) == 3 and len(set(v)) == 1
                   and re.fullmatch(ML_PATTERNS[cells[k][1]], v[0])}
        for k, txt in ex.map(lambda j: (j[0], read_cell(j[1])), [j for j in late if j[0] not in settled]):
            reads[k].append(txt)
    out = [{} for _ in rows]
    for k, (r, name, ib, neg) in enumerate(cells):
        if ib is None:
            out[r][name] = ""
            continue
        if ib == "faint":
            out[r][name] = "?"
            continue
        vals = reads.get(k, [])
        pat = ML_PATTERNS[name]
        good = [v for v in vals if re.fullmatch(pat, v)]
        best = max(set(good), key=good.count) if good else None
        n_all = len(ML_VARIANTS) if k not in settled else len(vals)
        v = best if best is not None and good.count(best) * 2 > n_all else "?"
        if name == "unit" and v == "?":
            # the unit is a label, not a figure (no quantity is taken from it): a one-glyph unit («M») is often not read at
            # all by some variants; it is kept when >= 2 variants agree and none read anything else
            nz = [x for x in vals if x]
            if len(nz) >= 2 and len(set(nz)) == 1 and re.fullmatch(pat, nz[0]):
                v = nz[0]
        if v != "?" and name in ML_SHAPE_CHECKED and not _ml_shape_ok(a, ib, dh, v):
            v = "?"
        if v != "?" and neg:
            v = "-" + v
        out[r][name] = v
    return out


def matlist_grid_text(img_path: str, quick: bool = True) -> str:
    try:
        rows = matlist_grid_rows(img_path, quick)
    except Exception:
        rows = []
    if not rows:
        return ""
    return ML_GRID_HEADER + "\n" + "\n".join(
        "MLGRID|" + "|".join(o.get(k, "?") for k in ("sn", "code", "group", "unit", "planned", "actual", "balance")) for o in rows
    )


def matlist_grid_page(page) -> str:
    """The grid block of one scanned A4 / A3 PDF page (rendered at ML_DPI), or ""."""
    if not ml_page_fits(page):
        return ""
    try:
        import numpy as np
        pix = page.get_pixmap(dpi=ML_QUICK_DPI, colorspace=fitz.csGRAY)
        if pix.n != 1 or not _ml_quick_table(np.frombuffer(pix.samples, dtype=np.uint8).reshape(pix.height, pix.stride)[:, :pix.width].copy(),
                                             np, ML_QUICK_DPI / float(ML_DPI)):
            return ""
    except Exception:
        return ""
    fd, tmp_png = tempfile.mkstemp(suffix=".png", prefix="mipro_ml_")
    os.close(fd)
    try:
        page.get_pixmap(dpi=ML_DPI).save(tmp_png)
        return matlist_grid_text(tmp_png, quick=False)  # the first look was taken on the page itself
    except Exception:
        return ""
    finally:
        try:
            os.remove(tmp_png)
        except Exception:
            pass


# ---------------------------------------------------------------------------------------------------------------------
# Office material list (digital PDF, «نموذج شهادة العدادات» / «(Material List) قائمة المواد»): the Arabic headers
# «الكمية المخططة / الكمية المنفذة / الفارق», no «Actual Quantity», S/N that may skip numbers, unit «EA» or «(EA) قطعة».
# The plain text layer prints the cells column by column and glues the unit to the planned figure, so the rows are put
# together from the word positions: each cell = the words under its column header, each row = the words on the line of its
# material code / S/N. A cell that is not exactly one value is «?» (never a guess). Output (PackageMaterialList::parse
# checks every row: actual - planned = difference):
#   MLROW|<sn>|<code>|<group>|<unit>|<planned>|<actual>|<difference>|<description>
# ---------------------------------------------------------------------------------------------------------------------
ML_ROWS_HEADER = "--- MATERIAL LIST ROWS (positions) ---"


def matlist_rows_block(page) -> str:
    """The positional row block of one digital PDF page in the office material-list form, or ""."""
    matrix = page.rotation_matrix
    words = []
    for w in page.get_text("words"):
        r = fitz.Rect(w[:4]) * matrix
        # a minus sign can come out of the text layer as a soft hyphen or another dash: read it as "-"
        text = re.sub("[­‐‑‒–−]", "-", unicodedata.normalize("NFKC", w[4])).strip()
        words.append((r.x0, (r.y0 + r.y1) / 2.0, r.x1, text, r.y1))
    texts = {w[3].lower() for w in words}
    if not ({"المنفذة", "المخططة"} <= texts) or "actual" in texts or not any("material" in t for t in texts):
        return ""

    def find(value):
        return next((w for w in words if w[3].upper() == value), None)

    def span(head, second):
        """Centre x of a header word, widened by its second word on the same line."""
        x0, x1 = head[0], head[2]
        for w in words:
            if w[3] == second and abs(w[1] - head[1]) <= 3 and (0 <= w[0] - x1 <= 15 or 0 <= x0 - w[2] <= 15):
                x0, x1 = min(x0, w[0]), max(x1, w[2])
        return (x0 + x1) / 2.0

    sn_w, item_w, unit_w = find("S/N"), find("ITEM"), find("UNIT")
    planned_w, actual_w, diff_w = find("المخططة"), find("المنفذة"), find("الفارق")
    if not (sn_w and item_w and unit_w and planned_w and actual_w and diff_w):
        return ""
    sn_x = (sn_w[0] + sn_w[2]) / 2.0
    code_x = span(item_w, "NO.")
    unit_x = (unit_w[0] + unit_w[2]) / 2.0
    planned_x = span(planned_w, "الكمية")
    actual_x = span(actual_w, "الكمية")
    diff_x = (diff_w[0] + diff_w[2]) / 2.0
    if not (diff_x < actual_x < planned_x < unit_x < code_x < sn_x):
        return ""  # not the layout of this form
    b_diff, b_actual, b_planned = (diff_x + actual_x) / 2.0, (actual_x + planned_x) / 2.0, (planned_x + unit_x) / 2.0
    unit_right = unit_x + (unit_x - planned_x) / 2.0
    code_left, code_right = code_x - (sn_x - code_x) / 2.0, (code_x + sn_x) / 2.0
    header_bottom = max(w[4] for w in (sn_w, item_w, unit_w))

    def mid(w):
        return (w[0] + w[2]) / 2.0

    body = [w for w in words if w[1] > header_bottom + 1 and w[3]]
    codes = [w for w in body if code_left <= mid(w) <= code_right and re.fullmatch(r"\d{6,9}", w[3])]
    serials = [w for w in body if code_right < mid(w) <= sn_x + (sn_x - code_right) and re.fullmatch(r"\d{1,4}", w[3])]
    ys = sorted(w[1] for w in codes)
    gaps = sorted(b - a for a, b in zip(ys, ys[1:]) if b - a > 4)
    tol = max(4.0, 0.45 * gaps[len(gaps) // 2]) if gaps else 7.0
    lines = []  # one y per printed row: its code, else (code not read) its S/N
    for w in codes + serials:
        if all(abs(w[1] - y) > tol for y in lines):
            lines.append(w[1])
    if not lines:
        return ""
    rows = [[] for _ in lines]
    for w in body:
        k = min(range(len(lines)), key=lambda i: abs(w[1] - lines[i]))
        if abs(w[1] - lines[k]) <= tol:
            rows[k].append(w)

    def one(found, pattern):
        return found[0] if len(found) == 1 and re.fullmatch(pattern, found[0]) else "?"

    out = []
    for _, row in sorted(zip(lines, rows)):
        row.sort(key=lambda w: (round(w[1]), w[0]))
        column = lambda lo, hi: [w[3] for w in row if lo <= mid(w) < hi]
        groups = [w for w in row if unit_right <= mid(w) < code_left and re.fullmatch(r"[1-9]\d{9}", w[3])]
        group = groups[0] if len(groups) == 1 else None
        desc_right = group[0] if group else code_left
        cells = [
            one(column(code_right, 10**9), r"[1-9]\d{0,3}"),
            one(column(code_left, code_right), r"0?[1-9]\d{6}"),
            group[3] if group else "?",
            " ".join(column(b_planned, unit_right)) or "?",
            one(column(b_actual, b_planned), r"\d[\d,]*(\.\d+)?"),
            one(column(b_diff, b_actual), r"\d[\d,]*(\.\d+)?"),
            one(column(-10**9, b_diff), r"[+-]?\d[\d,]*(\.\d+)?"),
            " ".join(w[3] for w in row if unit_right <= mid(w) and w[2] <= desc_right) or "?",
        ]
        out.append("MLROW|" + "|".join(c.replace("|", " ") for c in cells))
    return ML_ROWS_HEADER + "\n" + "\n".join(out)


def asbuilt_table_block(image, page=None) -> str:
    """Batch 31 (D): the excavation / extension table printed under a SCANNED sketch, as its cell block
    (scripts/asbuilt_table.py, ported from the owner's mq-whsource ingest_asbuilt.read_table), or "" when the page has no
    such grid. `image` = a PNG path or a PIL image (rendered at 200 dpi, the reference's «≥200 dpi»). A vector page is never
    read here: its text is exact and the drawing reader reads its table (the vector path is unchanged).
    Batch 34 (G5 §6.1): `page` = the PDF page, rendered again at asbuilt_table.HIRES_DPI only when the first reading left a
    تمديد cell empty (read_table_2pass)."""
    try:
        from PIL import Image
        here = os.path.dirname(os.path.abspath(__file__))
        if here not in sys.path:
            sys.path.insert(0, here)  # run with -I (no script folder on the path)
        from asbuilt_table import table_block, HIRES_DPI
        im = Image.open(image) if isinstance(image, str) else image

        def hires():
            pix = page.get_pixmap(dpi=HIRES_DPI, colorspace=fitz.csGRAY)
            return Image.frombytes("L", (pix.width, pix.height), pix.samples)

        return table_block(im, hires if page is not None else None)
    except Exception:
        return ""


def main() -> None:
    if len(sys.argv) < 2:
        print(json.dumps({"ok": False, "error": "missing file path"}))
        return

    # --warehouse-grid <file>: only the warehouse statement grid block (OcrService::warehouseGridText — re-reading a
    # stored statement without OCR-ing the whole page again)
    if sys.argv[1] == "--warehouse-grid":
        if len(sys.argv) < 3:
            print(json.dumps({"ok": False, "error": "missing file path"}))
            return
        try:
            print(json.dumps({"ok": True, "text": warehouse_grid_document(sys.argv[2])}, ensure_ascii=False))
        except Exception as exc:
            print(json.dumps({"ok": False, "error": str(exc)}, ensure_ascii=False))
        return

    file_path = sys.argv[1]
    ext = os.path.splitext(file_path)[1].lower()

    # Direct image OCR mode (PNG/JPG/JPEG/WEBP)
    if ext in (".png", ".jpg", ".jpeg", ".webp", ".bmp", ".tif", ".tiff"):
        txt, eng = ocr_image(file_path)
        if txt and WH_LOOKS_LIKE.search(txt) and not re.search(r"YSMS[0O]H9", txt, re.IGNORECASE):
            g = warehouse_grid_text(file_path)
            if g:
                txt = txt + "\n" + g
        print(
            json.dumps(
                {
                    "ok": True,
                    "pages": 1,
                    "vector_pages": 0,
                    "scanned_pages": 1,
                    "ocr_pages": 1 if txt else 0,
                    "ocr_engine": eng,
                    "title": os.path.basename(file_path),
                    "text": txt,
                },
                ensure_ascii=False,
            )
        )
        return

    try:
        doc = fitz.open(file_path)
        meta = doc.metadata or {}
        pages_text = []
        scanned_pages = 0
        vector_pages = 0
        ocr_pages = 0
        used_ocr_engine = ""
        # every scanned page is read (owner 2026-12-10: the lab visual inspection of 262089911 was page 11 of 11 and the old
        # cap of 6 OCR pages never read it) — no page is skipped
        max_ocr_pages = 10**6

        for idx, page in enumerate(doc):
            txt = (page.get_text("text") or "").strip()
            if txt:
                vector_pages += 1
                # a scanned sheet whose text layer the scanner made: that layer is kept as it is; a material list on it
                # is read again from the image, cell by cell (its block is added only when the page is that table)
                if page_is_scan(page):
                    g = matlist_grid_page(page)
                    if g:
                        txt = txt + "\n" + g
                    try:
                        from PIL import Image
                        pix = page.get_pixmap(dpi=200, colorspace=fitz.csGRAY)
                        ab = asbuilt_table_block(Image.frombytes("L", (pix.width, pix.height), pix.samples), page)
                    except Exception:
                        ab = ""
                    if ab:
                        txt = txt + "\n" + ab
                else:
                    try:
                        mr = matlist_rows_block(page)
                    except Exception:
                        mr = ""
                    if mr:
                        txt = txt + "\n" + mr
                pages_text.append(f"--- PAGE {idx + 1} ---\n{txt}")
            else:
                scanned_pages += 1
                if ocr_pages < max_ocr_pages:
                    tmp_png = None
                    try:
                        pix = page.get_pixmap(dpi=200)
                        fd, tmp_png = tempfile.mkstemp(suffix=".png", prefix="mipro_ocr_")
                        os.close(fd)
                        pix.save(tmp_png)
                        o_txt, o_eng = ocr_image(tmp_png)
                        if o_txt and WH_LOOKS_LIKE.search(o_txt) and not re.search(r"YSMS[0O]H9", o_txt, re.IGNORECASE):
                            g = warehouse_grid_text(tmp_png)
                            if g:
                                o_txt = o_txt + "\n" + g
                        if o_txt and ml_page_fits(page):
                            m = matlist_grid_text(tmp_png)
                            if m:
                                o_txt = o_txt + "\n" + m
                        if o_txt:
                            ab = asbuilt_table_block(tmp_png, page)
                            if ab:
                                o_txt = o_txt + "\n" + ab
                        if o_txt:
                            ocr_pages += 1
                            used_ocr_engine = o_eng
                            pages_text.append(f"--- PAGE {idx + 1} (OCR:{o_eng}) ---\n{o_txt}")
                    except Exception:
                        pass
                    finally:
                        if tmp_png and os.path.isfile(tmp_png):
                            try:
                                os.remove(tmp_png)
                            except Exception:
                                pass

        title = (meta.get("title") or "").strip()
        full_text = "\n\n".join(pages_text)
        # the file's page count beside an office material list (PackageMaterialList::isOfficeListOnly): a page with no
        # text has no «--- PAGE n ---» block, so the blocks alone do not say that every page is the list
        if any(ML_ROWS_HEADER in p for p in pages_text):
            full_text = f"PDF_PAGES: {len(doc)}\n" + full_text
        if title:
            full_text = f"PDF_TITLE: {title}\n" + full_text

        print(
            json.dumps(
                {
                    "ok": True,
                    "pages": len(doc),
                    "vector_pages": vector_pages,
                    "scanned_pages": scanned_pages,
                    "ocr_pages": ocr_pages,
                    "ocr_engine": used_ocr_engine or ("pymupdf" if vector_pages > 0 else "none"),
                    "title": title,
                    "text": full_text,
                },
                ensure_ascii=False,
            )
        )
    except Exception as exc:
        print(json.dumps({"ok": False, "error": str(exc)}, ensure_ascii=False))


if __name__ == "__main__":
    main()
