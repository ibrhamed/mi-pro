import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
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
                        return (ar_txt + "\n" + txt).strip(), "winrt-ar+tesseract"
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


def _wh_tsv(tess, img, psm, whitelist=None):
    fd, p = tempfile.mkstemp(suffix=".png", prefix="mipro_wh_")
    os.close(fd)
    try:
        img.save(p)
        args = [tess, p, "stdout", "-l", "eng", "--psm", str(psm)]
        if whitelist:
            args += ["-c", "tessedit_char_whitelist=" + whitelist]
        args.append("tsv")
        r = subprocess.run(args, capture_output=True, text=True, timeout=60, encoding="utf-8", errors="ignore")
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
