#!/usr/bin/env python3
"""
MI PRO — page sorter of a bundle PDF (batch 30, approved design of the coordinator 2026-12-11).

Ported from the owner's sorter D:\\Deskt\\mq-whsource\\engine\\package.py (classify_page / continuations, ADR-047), with
two differences: the page text is the reading MI PRO already stored (the «--- PAGE n» blocks of scripts/extract_pdf.py,
passed with --texts; no second OCR here), and a page below the ACCEPT confidence is kind «other» (its suggested kind is
kept) so that a low-confidence page never reaches a reader by a guess.

Per page, first signal wins:
  vector text >= 200 chars and >= 100 vector drawings   -> drawing   0.95 (an AutoCAD print; doc_type sketch)
  colourful, little white (60 dpi: white < 0.65, sat > 10) -> photos  0.85
  a keyword on the page head (first ~40% of its text lines) -> its kind 0.90
  >= 3 sketch segment labels («25.5AS», «3.0NG», «2.0CP», «1.0T»)   -> sketch 0.90
  a keyword anywhere in the page text                     -> its kind 0.90
  white / grey, no keyword (white > 0.85, sat < 6)        -> sketch    0.60
  still unknown, same size as a classified neighbour      -> that kind 0.60 (a continuation page)
  else                                                    -> other     0.30
Then confidence < ACCEPT (0.7) -> kind «other», doc_type other, suggested_kind = the kind found. Contiguous pages of the
same final kind form one section.

Usage: page_kinds.py PDF [--texts PAGES.json] [--cut OUTDIR] [--accept 0.7] [--label-re REGEX]
  PAGES.json = {"1": "text of page 1", ...} (missing page = its text layer). Without --texts the text layer is read.
  --cut OUTDIR writes one PDF per section (the original is never touched).
Output: UTF-8 JSON on stdout {ok, page_count, pages:[...], sections:[...], page_range_summary}.
"""
import argparse
import io
import json
import math
import os
import re
import unicodedata
import sys

try:
    import pymupdf as fitz
except Exception:  # older PyMuPDF
    try:
        import fitz
    except Exception as e:  # pragma: no cover - reported as JSON, never a traceback
        print(json.dumps({"ok": False, "error": f"PyMuPDF unavailable: {e}", "page_count": 0, "pages": [], "sections": []}))
        sys.exit(0)

try:
    import numpy as np
    from PIL import Image
except Exception:  # image statistics unavailable: the drawing / text signals still run
    np = None
    Image = None

ACCEPT = 0.7
HEAD_MAX_LINES = 12

# kind -> doc_type of wo_documents (migration 087)
DOC_TYPE = {
    "sketch": "sketch", "drawing": "sketch", "uds_list": "materials_list", "warehouse": "warehouse", "lab": "lab_cert",
    "permit": "permit", "photos": "photos", "form155": "form155", "checklist": "checklist", "form": "other", "other": "other",
}

# Arabic names (page range summary; the screens use DocumentRepository's labels)
KIND_LABELS = {
    "sketch": "كروكي", "drawing": "كروكي", "uds_list": "قائمة المواد", "warehouse": "بيان المستودع", "lab": "شهادة مختبر",
    "permit": "تصريح", "photos": "صور الموقع", "form155": "نموذج 155", "checklist": "قائمة فحص", "form": "نموذج / استمارة",
    "other": "غير محدد",
}

# (kind, pattern, why). First hit wins, so the specific screens and sheets come before the generic words (package.py).
# The Windows Arabic OCR («winrt-ar») writes a line's words right to left in the stored text («تصريح أعمال الحفر» ->
# «الحفر أعمال تصريح»), so a phrase of two words is matched both ways. OCR reads the zero of the screen code as O.
_A = re.I
KEYWORDS = [
    # the warehouse's «تقرير موازنة مواد أمر عمل» (no «ال») is not SEC's «موازنة المواد» screen: it comes first
    ("warehouse", re.compile(r"تقرير\s*موازت?ن?ة\s*مواد|مواد\s*موازت?ن?ة\s*تقرير"), "تقرير موازنة مواد أمر عمل (المستودع)"),
    ("uds_list", re.compile(r"YSMS[O0]H9|MAT\s*GROUP|موازت?ن?ة\s*المواد|المواد\s*موازت?ن?ة|Material\s*List|Planned\s*Quantity|Actual\s*Quantity", _A),
     "قائمة المواد / موازنة المواد (YSMS0H9)"),
    # package.py: «المستلم» (and its OCR misreading «المسقلم») is the warehouse statement's receiver column
    ("warehouse", re.compile(r"سلفة|مرتجع|المستلم|المسقلم"), "كشف المستودع (صرف / سلفة / مرتجع)"),
    # the same report when OCR loses its blue title band: one «TOTAL» row per material code
    ("warehouse", re.compile(r"(?:\bTOTAL\b.*?){3}", re.S), "تقرير موازنة مواد أمر عمل (صفوف TOTAL لكل مادة)"),
    ("form155", re.compile(r"إجراء\s*\(?\s*155|155\s*\)?\s*\(?\s*إجراء|نموذج\s*\(?\s*155|155\s*\)?\s*نموذج"), "نموذج / إجراء 155"),
    ("checklist", re.compile(r"Check\s*-?\s*List|Pre\s*-?\s*commissioning|قائمة\s*تدقيق|تدقيق\s*قائمة", _A), "قائمة فحص / تدقيق"),
    ("lab", re.compile(r"Laboratory|لمواد\s*البناء|البناء\s*لمواد|مختبر\b|Proctor|Marshall", _A), "تقرير / شهادة مختبر"),
    # a permit by its title (excavation / lifting / limitation of access / Balady), never a «رقم تصريح العمل» field
    ("permit", re.compile(r"(?:WORK|OPERATING|EXCAVATION)\s*PERMIT|LIMITATION\s*OF\s*ACCESS|balady|بلدي\b|رخصة\s*حفر|حفر\s*رخصة"
                          r"|تصريح\s*(?:أعمال|اعمال|الحفر|حفر|عمليات|تحديد)|(?:أعمال|اعمال|حفر|عمليات|تحديد)\s*تصريح", _A),
     "تصريح (حفر / رفع أحمال / تحديد مسلك / بلدي)"),
    ("form", re.compile(r"استمارة|نموذج|شهادة"), "نموذج / استمارة / شهادة"),
]

# A sketch segment label: a decimal length glued to an as-built surface code (OcrService::SKETCH_LABEL_RE, the rule of
# OcrService::sketchPages — the PHP caller passes it with --label-re; this default is the same text).
SKETCH_LABEL_RE = r"(?<![\d.,])\d{1,4}[.,]\d{1,2} ?(?:CONC|AS|NG|CP|T|I|A5|N6|NQ)(?![A-Za-z])"


# The reading's own signals (scripts/extract_pdf.py writes them into the stored text): its grid rows of the warehouse
# report («WHGRID|…») and of the SEC material list («MLGRID|…») say what the page is, before any keyword.
WHGRID_RE = re.compile(r"^WHGRID\|", re.M)
MLGRID_RE = re.compile(r"^MLGRID\|", re.M)
# extract_pdf.py's own WH_LOOKS_LIKE (imported, one copy): a warehouse-report page by its words or a «TOTAL <material code>»
# row; never the SEC «YSMS0H9» material screen. Its strong part (TOTAL + code) is the warehouse; its words alone a hint.
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))  # -I drops the script folder from sys.path
from extract_pdf import WH_LOOKS_LIKE  # noqa: E402  (module import has no side effects: its main() is behind __main__)
WH_TOTAL_CODE = re.compile(r"TOTAL\s*\)?\s*[89S]\S{5,7}", re.I)
YSMS_RE = re.compile(r"YSMS[0O]H9", re.I)
# a material row: an SEC material code (8 digits with its leading 0, or the 18-digit form padded with zeros)
MAT_CODE_ROW = re.compile(r"(?<![\d.])(?:0{10})?0\d{7}(?![\d.])")


def reader_signals(text: str, label_rx) -> dict:
    """What on the page a reader would read: sketch labels, grid rows, warehouse words, material-code rows."""
    wh = not YSMS_RE.search(text)
    return {
        "labels": len(label_rx.findall(text)),
        "whgrid": bool(WHGRID_RE.search(text)),
        "mlgrid": bool(MLGRID_RE.search(text)),
        "wh_total": wh and bool(WH_TOTAL_CODE.search(text)),
        "wh_words": wh and bool(WH_LOOKS_LIKE.search(text)),
        "mat_rows": sum(1 for ln in text.splitlines() if MAT_CODE_ROW.search(ln)),
    }


def _reader_hint(sig: dict):
    """The reader kind a page's signals point to (or None): the generic «form» is never accepted over one of them."""
    if sig["mlgrid"]:
        return "uds_list"
    if sig["whgrid"] or sig["wh_total"] or sig["wh_words"]:
        return "warehouse"
    if sig["labels"] > 0:
        return "sketch"
    if sig["mat_rows"] >= 2:
        return "uds_list"
    return None


def _keyword(text: str):
    return next(((k, why) for k, rx, why in KEYWORDS if rx.search(text)), None)


def _head(text: str) -> str:
    """The first ~40% of the page's non-empty text lines, at most HEAD_MAX_LINES: titles and screen codes sit at the top
    (package.py crops the top 40% of the image). The OCR of a scanned form gives many short lines, so 40% of them can
    reach the body («رقم تصريح العمل», «المختبر:» of a quality form): the head stops at HEAD_MAX_LINES."""
    lines = [ln for ln in text.splitlines() if ln.strip()]
    return "\n".join(lines[: min(HEAD_MAX_LINES, max(1, math.ceil(len(lines) * 0.4)))]) if lines else ""


def _image_stats(page):
    if np is None or Image is None:
        return None
    im = Image.open(io.BytesIO(page.get_pixmap(dpi=60).tobytes("png"))).convert("RGB")
    a = np.asarray(im).astype(int)
    return float((a.max(2) - a.min(2)).mean()), float((a.mean(2) > 200).mean())


def classify_page(page, text: str, label_rx) -> dict:
    layer = (page.get_text("text") or "").strip()
    lines = len(page.get_drawings())
    if len(layer) >= 200 and lines >= 100:
        return {"kind": "drawing", "confidence": 0.95, "why": f"نص ورسم متجهي ({lines} خط) — مخطط مطبوع من أوتوكاد"}
    stats = _image_stats(page)
    if stats is not None:
        sat, white = stats
        if white < 0.65 and sat > 10:
            return {"kind": "photos", "confidence": 0.85, "why": f"صورة ملونة ({white:.0%} أبيض)"}
    sig = reader_signals(text, label_rx)
    # the reading's own grid rows win over every keyword (review M2)
    if sig["mlgrid"]:
        return {"kind": "uds_list", "confidence": 0.9, "why": "صفوف جدول قائمة المواد في القراءة (MLGRID)"}
    if sig["whgrid"] or sig["wh_total"]:
        return {"kind": "warehouse", "confidence": 0.9, "why": "صفوف تقرير موازنة المستودع في القراءة (WHGRID / TOTAL + كود)"}
    labels = sig["labels"]
    hit = _keyword(_head(text))
    where = " (عنوان الصفحة)"
    if not hit and labels >= 3:
        return {"kind": "sketch", "confidence": 0.9, "why": f"{labels} علامة مقطع كروكي (طول + سطح)"}
    if not hit:
        hit, where = _keyword(text), ""
    if hit and hit[0] == "form":
        # the generic «form» is accepted (0.9, no reader) ONLY on a page with nothing a reader reads; else the employee
        # decides (0.6 = «غير محدد»), the reader kind kept as the suggestion (review M2)
        hint = _reader_hint(sig)
        if hint is not None:
            return {"kind": hint, "confidence": 0.6, "why": hit[1] + where + f" فيها ما يُقرأ ({KIND_LABELS[hint]}) — حدّد النوع"}
    if hit:
        return {"kind": hit[0], "confidence": 0.9, "why": hit[1] + where}
    if stats is not None and stats[1] > 0.85 and stats[0] < 6:
        return {"kind": "sketch", "confidence": 0.6, "why": "صفحة ممسوحة بلا عناوين مطبوعة — كروكي أو رسم يدوي"}
    return {"kind": "other", "confidence": 0.3, "why": "لا علامة واضحة؛ حدد نوع الصفحة"}


def _same_size(a, b) -> bool:
    return abs(a.width - b.width) <= 0.08 * b.width and abs(a.height - b.height) <= 0.08 * b.height


def continuations(out: list, rects: list) -> list:
    """package.py: a page with no title of its own, the same size as a classified neighbour, continues it (0.6)."""
    for i, r in enumerate(out):
        if r["kind"] != "other":
            continue
        for j in (i - 1, i + 1):
            if 0 <= j < len(out) and out[j]["kind"] not in ("other", "photos") and _same_size(rects[i], rects[j]):
                out[i] = {**r, "kind": out[j]["kind"], "confidence": 0.6, "why": f"بلا عنوان، بنفس مقاس الصفحة {j + 1} — تكملة لها"}
                break
    return out


def accept(pages: list, threshold: float) -> list:
    """Below the threshold a page is kind «other» (doc_type other) and keeps what was found as suggested_kind; drawing
    pages join the sketch kind (one doc_type)."""
    out = []
    for p in pages:
        found = p["kind"]
        ok = p["confidence"] >= threshold
        kind = ("sketch" if found == "drawing" else found) if ok else "other"
        out.append({**p, "kind": kind, "suggested_kind": None if ok or found == "other" else found, "doc_type": DOC_TYPE[kind],
                    "suggested_doc_type": None if ok or found == "other" else DOC_TYPE[found]})
    return out


def sections_of(pages: list) -> list:
    secs = []
    for p in pages:
        # undecided pages join only when they suggest the same kind (review L7): each section keeps one suggestion
        if (secs and secs[-1]["kind"] == p["kind"] and secs[-1]["to_page"] == p["page"] - 1
                and (p["kind"] != "other" or secs[-1]["_pages"][-1].get("suggested_doc_type") == p.get("suggested_doc_type"))):
            s = secs[-1]
            s["to_page"] = p["page"]
            s["confidence"] = min(s["confidence"], p["confidence"])
            s["_pages"].append(p)
        else:
            secs.append({"kind": p["kind"], "doc_type": p["doc_type"], "from_page": p["page"], "to_page": p["page"],
                         "confidence": p["confidence"], "_pages": [p]})
    for s in secs:
        ps = s.pop("_pages")
        sugg = [p["suggested_doc_type"] for p in ps if p.get("suggested_doc_type")]
        s["suggested_doc_type"] = max(set(sugg), key=sugg.count) if sugg else None
        whys = []
        for p in ps:
            w = p["why"]
            if w not in whys:
                whys.append(w)
        s["why"] = " · ".join(whys)[:200]
        s["label"] = KIND_LABELS[s["kind"]]
        s["pages"] = f"{s['from_page']}" if s["from_page"] == s["to_page"] else f"{s['from_page']}-{s['to_page']}"
    return secs


def summary_of(sections: list) -> str:
    parts = [f"ص{s['pages']} {s['label']}" for s in sections[:6]]
    if len(sections) > 6:
        parts.append(f"+{len(sections) - 6} أقسام")
    return " · ".join(parts)


def classify_pdf(doc, texts: dict | None, threshold: float = ACCEPT, label_re: str = SKETCH_LABEL_RE) -> dict:
    label_rx = re.compile(label_re)
    raw = []
    for n, page in enumerate(doc, 1):
        text = texts.get(str(n), "") if texts is not None else ""
        if not text.strip():
            text = page.get_text("text") or ""
        # a PDF text layer may hold Arabic presentation forms («ﺇﺟﺮﺍﺀ»): NFKC gives the letters the keywords are written in
        text = unicodedata.normalize("NFKC", text)
        raw.append({"page": n, **classify_page(page, text, label_rx)})
    raw = continuations(raw, [p.rect for p in doc])
    pages = accept(raw, threshold)
    sections = sections_of(pages)
    return {"ok": True, "page_count": len(pages), "pages": pages, "sections": sections, "page_range_summary": summary_of(sections)}


def cut(doc, sections: list, outdir: str) -> None:
    os.makedirs(outdir, exist_ok=True)
    for i, s in enumerate(sections, 1):
        part = fitz.open()
        part.insert_pdf(doc, from_page=s["from_page"] - 1, to_page=s["to_page"] - 1)
        path = os.path.join(outdir, f"section_{i:02d}_p{s['from_page']}-{s['to_page']}.pdf")
        part.save(path, garbage=3, deflate=True)
        part.close()
        s["file"] = path


def main() -> None:
    ap = argparse.ArgumentParser(add_help=False)
    ap.add_argument("pdf")
    ap.add_argument("--texts")
    ap.add_argument("--cut")
    ap.add_argument("--accept", type=float, default=ACCEPT)
    ap.add_argument("--label-re", default=SKETCH_LABEL_RE)
    try:
        args = ap.parse_args()
    except SystemExit:
        print(json.dumps({"ok": False, "error": "bad arguments", "page_count": 0, "pages": [], "sections": []}))
        return
    try:
        texts = None
        if args.texts:
            with open(args.texts, encoding="utf-8") as fh:
                texts = {str(k): str(v) for k, v in (json.load(fh) or {}).items()}
        with fitz.open(args.pdf) as doc:
            res = classify_pdf(doc, texts, args.accept, args.label_re)
            if args.cut:
                cut(doc, res["sections"], args.cut)
        print(json.dumps(res, ensure_ascii=False))
    except Exception as exc:
        print(json.dumps({"ok": False, "error": str(exc), "page_count": 0, "pages": [], "sections": []}, ensure_ascii=False))


if __name__ == "__main__":
    main()
