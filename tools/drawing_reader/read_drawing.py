#!/usr/bin/env python3
"""MI PRO Sidecar As-Built Drawing Reader (RN-042).

CLI:
    read_drawing.py <pdf> [--pages all|1,2,...] [--wo <wo_number>] [--out json]

Outputs JSON conforming to schema `horus-asbuilt-review/1` (compatible with
MI PRO's `HorusReviewImporter`), using the vendored `engine/network.py` +
`data/drawing_key.json` + `from_label`/`suggest_label` pinned at
`ibrhamed/horus-maqawelona @b638a636`.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import math
import re
import sys
import unicodedata
from pathlib import Path

ROOT = Path(__file__).resolve().parent
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

import pymupdf  # noqa: E402
from engine import network  # noqa: E402

# Verbatim from ibrhamed/horus-maqawelona @b638a636: app/asbuilt_rules.py (lines 1161, 1218-1233)
LABEL = re.compile(r"^(?:\d+[\\/])?(\d+(?:\.\d+)?)(AS|NG|CP|T|CONC)$")
SUGGEST = re.compile(r"^(?:\d+[\\/])?(\d+(?:\.\d+)?)([ANCT])\W?$")
SURFACE_OF = {"A": "AS", "N": "NG", "C": "CP", "T": "T"}
# General service cable note per data/drawing_key.json ("185ml" / "70ml" / "70 mm" beside a line)
SERVICE_LABEL = re.compile(r"^(70|185|300|35|25)(?:ML|MM)$", re.IGNORECASE)
SERVICE_NUM_ONLY = re.compile(r"^(70|185|300|35|25)$")
SERVICE_UNIT_ONLY = re.compile(r"^(?:ML|MM)$", re.IGNORECASE)

# RN-059 §2 (C1): General protected-asphalt / Class-A milling note ("إشتراط فئة أ بعرض 4 متر", "مصان بعرض 3.5 م", etc.)
PROTECTED_ASPHALT_NOTE = re.compile(
    r"(?:(?:إ?شتراط|شرط|شارع|أسفلت|اسفلت)\s*)?"
    r"(?:(فئة\s*[أاaA]|مصان(?:ة)?))"
    r"[^\d]{0,24}"
    r"(?:بعرض|عرض|width)?\s*(\d+(?:\.\d+)?)\s*(?:متر|م\b|m\b)",
    re.IGNORECASE,
)


def normalize_arabic_pdf_text(raw: str) -> str:
    """Normalize PDF presentation forms and strip Arabic tatweel/kashida (U+0640)."""
    t = unicodedata.normalize("NFKC", raw or "")
    t = re.sub(r"\u0640+", "", t)
    t = re.sub(r"\s+", " ", t).strip()
    return t


def parse_protected_asphalt_note(raw: str) -> dict | None:
    """Parse Class-A / protected asphalt width note from normalized Arabic/English PDF line."""
    norm = normalize_arabic_pdf_text(raw)
    m = PROTECTED_ASPHALT_NOTE.search(norm)
    if not m:
        return None
    kind_tok = m.group(1)
    width_m = float(m.group(2))
    if width_m <= 0 or width_m > 30:
        return None
    street_class = "A" if ("فئة" in kind_tok or kind_tok.upper().endswith("A")) else "protected"
    return {
        "text": norm,
        "street_class": street_class,
        "protected_width_m": width_m,
    }


def _extract_protected_asphalt_notes(pdf_page, pg, page_no: int) -> list[dict]:
    """Scan printed PDF text lines for Class-A / protected-asphalt width conditions (RN-059 §2 C1)."""
    out: list[dict] = []
    seen: set[tuple[str, float]] = set()
    for blk in (pdf_page.get_text("dict") or {}).get("blocks", []):
        for ln in blk.get("lines", []):
            raw = "".join(sp.get("text", "") for sp in ln.get("spans", []))
            parsed = parse_protected_asphalt_note(raw)
            if not parsed:
                continue
            key = (parsed["text"], parsed["protected_width_m"])
            if key in seen:
                continue
            seen.add(key)
            x0, y0, x1, y1 = ln["bbox"]
            pt = pg.to_display((x0 + x1) / 2, (y0 + y1) / 2)
            out.append({
                "page": page_no,
                "text": parsed["text"],
                "street_class": parsed["street_class"],
                "protected_width_m": parsed["protected_width_m"],
                "text_confidence": "A",
                "spatial_link_confidence": "B",
                "point": pt,
                "linked_segment_ids": [],
                "linked_asphalt_length_m": 0.0,
                "evidence": f"نص PDF الأصلي · صفحة {page_no} · ملاحظة كشط مصان «{parsed['text']}» (عرض {parsed['protected_width_m']} م — النص A، الربط المكاني B)",
            })
    return out


def _is_black(col) -> bool:
    return col is not None and tuple(round(float(x), 3) for x in col) == (0.0, 0.0, 0.0)


def _rect_dist(px: float, py: float, rect) -> float:
    dx = max(rect.x0 - px, 0.0, px - rect.x1)
    dy = max(rect.y0 - py, 0.0, py - rect.y1)
    return math.hypot(dx, dy)


# P5 (docs/horus_asbuilt_port_spec_2026-12-09.md §2.3, §4 P5): the copied HORUS symbol inventory decides an unknown end
# first. Its types -> the end kinds of classify_end_kind; an unclassified symbol is no type, so the end stays unknown.
INVENTORY_KIND = {"station": "substation", "pole_mounted_transformer": "substation", "rmu": "rmu", "cabinet": "cabinet",
                  "service_panel": "cabinet", "cabinet_or_service_panel": "cabinet"}
INVENTORY_REACH = 1.0  # pt, as the pillar check (RN-047: < 1.0)
# P5 review M1 (wo_56 / wo_57): an UNNAMED cabinet-or-panel frame with a substation name right beside it («S/24166», the
# station number of the title block) is that substation's symbol, not a cabinet. As xc.equipment_inventory names a symbol
# (nearest name, none when the second is within 2 pt), but measured edge to edge: the frame is small and the name sits next
# to it. The name must classify as a substation by this reader's own rule (classify_end_kind).
# Measured on the 31 sketches on this machine: the six frames named this way sit 2.4..9.96 pt from their station name,
# and no unnamed frame has a substation word between 10 and 238 pt; 15 pt keeps a margin on both sides.
INVENTORY_NAME_REACH = 15.0  # pt, edge of the word to edge of the box (the name sits beside a small frame)


def _rect_gap(a, b) -> float:
    return math.hypot(max(a.x0 - b.x1, 0.0, b.x0 - a.x1), max(a.y0 - b.y1, 0.0, b.y0 - a.y1))


def _xc_inventory(pdf_bytes: bytes, sha: str, page_no: int, pdf_page, cache: dict) -> list[dict]:
    """xc.equipment_inventory.detect on the page, its boxes turned back from xc's display coordinates (xc.asbuilt.page_document
    removes the rotation) to this page's own coordinates (pdf_page.derotation_matrix), where pg.to_page puts the run ends.
    Any failure gives [] (the line-width detector then decides alone) and is noted in cache['error']."""
    try:
        if "doc" not in cache:
            here = str(Path(__file__).resolve().parent)
            if here not in sys.path:
                sys.path.insert(0, here)
            import xc
            xc.DATA.update({"cable_palette.json": str(Path(here) / "data" / "cable_palette.json"),
                            "drawing_symbol_rules.json": str(Path(here) / "data" / "drawing_symbol_rules.json")})
            from xc.asbuilt import page_document
            cache["doc"] = page_document(pdf_bytes)
        from xc.equipment_inventory import detect
        rows = detect(cache["doc"][page_no - 1], sha, page_no)
    except Exception as e:  # noqa: BLE001 - the inventory is an aid; the reader must not fail on it
        cache["error"] = type(e).__name__ + ": " + str(e)[:200]
        return []
    m = pdf_page.derotation_matrix
    out = []
    words = None
    for r in rows:
        try:
            item = {"type": str(r.get("type") or ""), "name": str(r.get("name") or "") if r.get("type_confirmed") else "",
                    "boxes": [pymupdf.Rect(b) * m for b in (r.get("symbol_boxes") or [r["bbox"]])]}
        except Exception as e:  # noqa: BLE001 - one odd box never fails the reader
            cache["error"] = type(e).__name__ + ": " + str(e)[:200]
            continue
        if item["type"] == "cabinet_or_service_panel" and not item["name"]:
            if words is None:
                words = [(pymupdf.Rect(w[:4]), str(w[4])) for w in pdf_page.get_text("words")]
            near = sorted((min(_rect_gap(wr, b) for b in item["boxes"]), text)
                          for wr, text in words if classify_end_kind(text) == "substation")
            if near and near[0][0] <= INVENTORY_NAME_REACH and (len(near) == 1 or near[1][0] - near[0][0] >= 2.0):
                item["type"], item["name"] = "station", near[0][1]
        out.append(item)
    return out


def _detect_vector_symbols(pdf_page, pg) -> dict:
    """Post-engine vector symbol detector (RN-047, adapted from prototype_172).

    Detects:
      - pillars (cabinets): black stroked quad width=0.48, 1.5<=max<=8, min>0.3, aspect>=1.8
      - substation_boxes: black stroked quad width=0.72, max<12, matched to nearest S/... label
      - sp_dots: stroked 8-line circle max<2.5 (informational only; NOT counted as 500 joints)
    """
    drawings = pdf_page.get_drawings()
    pillars = []
    sub_boxes = []
    sp_dots = []
    sub_labels = [e for e in pg.equipment if classify_end_kind(e["label"]) == "substation"]

    for d in drawings:
        if d.get("type") != "s":
            continue
        kinds = "".join(it[0][0] for it in d.get("items", []))
        rect = d["rect"]
        w = round(d.get("width") or 0.0, 2)
        col = d.get("color")

        if _is_black(col) and w == 0.48:
            qs = [it[1] for it in d.get("items", []) if it[0] == "qu"]
            if len(qs) == 1:
                q = qs[0]
                a = math.hypot(q.ur.x - q.ul.x, q.ur.y - q.ul.y)
                b = math.hypot(q.ll.x - q.ul.x, q.ll.y - q.ul.y)
                if 1.5 <= max(a, b) <= 8.0 and min(a, b) > 0.3 and (max(a, b) / min(a, b)) >= 1.8:
                    pillars.append({"rect": rect, "point": pg.to_display((rect.x0 + rect.x1) / 2, (rect.y0 + rect.y1) / 2)})
                    continue

        if _is_black(col) and w == 0.72 and kinds == "q" and max(rect.width, rect.height) < 12.0:
            cx, cy = (rect.x0 + rect.x1) / 2, (rect.y0 + rect.y1) / 2
            nearest = min(sub_labels, key=lambda e: math.hypot(e["x"] - cx, e["y"] - cy), default=None)
            sub_boxes.append({"rect": rect, "label": nearest["label"] if nearest else "SUBSTATION"})
            continue

        if kinds == "llllllll" and max(rect.width, rect.height) < 2.5:
            sp_dots.append({"rect": rect, "point": pg.to_display((rect.x0 + rect.x1) / 2, (rect.y0 + rect.y1) / 2)})

    return {"pillars": pillars, "sub_boxes": sub_boxes, "sp_dots": sp_dots}


def _extract_service_labels(pdf_page, pg, page_no: int) -> list[dict]:
    """Extract general service cable notes ('70ml', '185ml', '70 mm', etc.) from printed PDF text."""
    words = pdf_page.get_text("words")
    out: list[dict] = []
    used: set[int] = set()
    for idx, w in enumerate(words):
        if idx in used:
            continue
        txt = w[4].strip()
        sz_code = None
        label_str = txt
        sm = SERVICE_LABEL.match(txt)
        if sm:
            sz_code = sm.group(1)
        elif SERVICE_NUM_ONLY.match(txt) and idx + 1 < len(words):
            nxt = words[idx + 1]
            # Adjacent unit word on same line (e.g. "70" + "mm" or "70" + "ml")
            if SERVICE_UNIT_ONLY.match(nxt[4].strip()) and nxt[5] == w[5] and nxt[6] == w[6] and abs(nxt[0] - w[2]) <= 12.0:
                sz_code = txt
                label_str = f"{txt} {nxt[4].strip()}"
                used.add(idx + 1)
        if sz_code:
            _, sz_label = network.SIZE_OF.get(sz_code, ("LV", f"4x{sz_code}"))
            pt = pg.to_display((w[0] + w[2]) / 2, (w[1] + w[3]) / 2)
            out.append({
                "page": page_no,
                "label": label_str,
                "size_code": sz_code,
                "size": sz_label,
                "point": pt,
                "from_kind": "cabinet",
                "to_kind": "unknown",
                "evidence": f"نص PDF الأصلي · صفحة {page_no} · ملاحظة كابل خدمة «{label_str}» (مفتاح المخطط drawing_key.json)",
            })
    return out


# MI PRO (owner 2026-12-08): the company's summary table printed on the as-built — row «تمديد» (cable lengths per
# size) and row «حفرية» (excavation length per surface). Read from the PDF text and the table's own vertical rules;
# a blank cell is «blank», several figures that are not parts + their total are «unclear» — never guessed.
CABLE_HEADER = re.compile(r"^(70|185|300|500)(?:LT|HT|MV)?$", re.IGNORECASE)
CELL_NUMBER = re.compile(r"^(\d{1,3}(?:,\d{3})+|\d+)(\.\d+)?(?:م)?$")
# header text (Arabic pieces joined right to left) -> surface key; CP = pulled through a duct and curbs = not dug
SURFACE_HEADERS = (("فلت", "AS"), ("رابي", "NG"), ("بلاط", "T"), ("ميك", "CER"), ("صبه", "CONC"), ("صبة", "CONC"),
                   ("سحب", "CP"), ("تركي", "CURB"))
DUG_SURFACES = ("AS", "NG", "T", "CER", "CONC")


def _table_text(raw: str) -> str:
    # tatweel and the glyph some CAD fonts draw for it
    return re.sub("[ـѧ]+", "", unicodedata.normalize("NFKC", raw or "")).strip()


def _display_words(page) -> list[tuple]:
    out = []
    for w in page.get_text("words"):
        r = pymupdf.Rect(w[:4]) * page.rotation_matrix
        r.normalize()
        txt = _table_text(w[4])
        if txt:
            out.append((r.x0, r.y0, r.x1, r.y1, txt))
    return out


def _vertical_rules(page) -> list[tuple[float, float, float]]:
    """(x, top, bottom) of every vertical line / rectangle side, in display coordinates."""
    out: list[tuple[float, float, float]] = []

    def add(a, b):
        a, b = a * page.rotation_matrix, b * page.rotation_matrix
        if abs(a.x - b.x) < 0.6 and abs(a.y - b.y) > 4:
            out.append(((a.x + b.x) / 2, min(a.y, b.y), max(a.y, b.y)))

    for d in page.get_drawings():
        for it in d.get("items", []):
            if it[0] == "l":
                add(it[1], it[2])
            elif it[0] in ("re", "qu"):
                q = it[1].quad if it[0] == "re" else it[1]
                for a, b in ((q.ul, q.ur), (q.ur, q.lr), (q.lr, q.ll), (q.ll, q.ul)):
                    add(a, b)
    return out


def _cell_bounds(rules, x: float, y: float) -> tuple[float, float] | None:
    xs = [rx for rx, top, bottom in rules if top - 1 <= y <= bottom + 1]
    left = max((v for v in xs if v < x), default=None)
    right = min((v for v in xs if v > x), default=None)
    return (left, right) if left is not None and right is not None else None


def _cell_figures(words, bounds, head) -> list[float]:
    h = head[3] - head[1]
    out = []
    for w in words:
        cx = (w[0] + w[2]) / 2
        if bounds[0] < cx < bounds[1] and head[3] - 0.4 * h <= w[1] <= head[3] + 0.8 * h:
            m = CELL_NUMBER.match(w[4])
            if m:
                out.append(float(m[1].replace(",", "") + (m[2] or "")))
    return out


def _cell_value(figures: list[float]) -> tuple[float | None, str]:
    if not figures:
        return None, "blank"
    if len(figures) == 1:
        return figures[0], "ok"
    top = max(figures)
    if len(figures) >= 3 and abs(sum(figures) - 2 * top) <= 0.5:  # parts and their total
        return top, "ok"
    return None, "unclear"


def parse_length_table(page) -> dict | None:
    """The «تمديد» / «حفرية» table of one page, or None when the page has no such table."""
    words = _display_words(page)
    anchors = [w for w in words if w[4].startswith("تمدي")]
    if not anchors:
        return None
    rules = _vertical_rules(page)
    for a in anchors:
        mid = (a[1] + a[3]) / 2
        heads = [w for w in words if abs((w[1] + w[3]) / 2 - mid) <= 9 and w[0] < a[0] and a[0] - w[0] <= 420
                 and CABLE_HEADER.match(w[4])]
        if not any(w[4].upper().endswith("LT") for w in heads):
            continue
        cables: dict[str, dict] = {}
        for w in heads:
            size = CABLE_HEADER.match(w[4])[1]
            bounds = _cell_bounds(rules, (w[0] + w[2]) / 2, (w[1] + w[3]) / 2)
            if bounds is None or size in cables:
                continue
            figures = _cell_figures(words, bounds, w)
            value, status = _cell_value(figures)
            cables[size] = {"value": value, "status": status, "figures": figures}
        excavation: list[dict] = []
        digs = [w for w in words if w[4].startswith("حفري") and abs(w[0] - a[0]) <= 60 and 0 < a[1] - w[1] <= 90]
        if digs:
            dig = min(digs, key=lambda w: a[1] - w[1])
            y = (dig[1] + dig[3]) / 2
            edges = sorted({round(rx, 1) for rx, top, bottom in rules
                            if top - 1 <= y <= bottom + 1 and rx < dig[0] and dig[0] - rx <= 420})
            for left, right in zip(edges, edges[1:]):
                inside = [w for w in words if left < (w[0] + w[2]) / 2 < right and abs((w[1] + w[3]) / 2 - y) <= 9
                          and w[4] != "م" and any(ch.isalpha() for ch in w[4])
                          # joint notes such as «8X500-500» are content, not a column header
                          and not any(ch.isdigit() for ch in w[4])]
                label = "".join(w[4] for w in sorted(inside, key=lambda w: -(w[0] + w[2])))
                surface = next((key for token, key in SURFACE_HEADERS if token in label), None)
                head = (left, min(w[1] for w in inside), right, max(w[3] for w in inside)) if inside \
                    else (left, dig[1] - 6, right, dig[3] - 4)
                value, status = _cell_value(_cell_figures(words, (left, right), head))
                if surface is None:
                    if status == "blank":
                        continue
                    surface = "UNKNOWN"
                excavation.append({"surface": surface, "label": label, "value": value, "status": status})
        if cables:
            dug = [c["value"] for c in excavation if c["surface"] in DUG_SURFACES and c["value"] is not None]
            unclear = any(c["surface"] == "UNKNOWN" or (c["status"] == "unclear" and c["surface"] in DUG_SURFACES)
                          for c in excavation)
            return {
                "cables": cables,
                "excavation": excavation,
                "excavation_dug_m": round(sum(dug), 3) if dug and not unclear else None,
            }
    return None


def from_label(label: str):
    """'42.5AS' -> (42.5, 'AS'); '1\\13.5AS' -> (13.5, 'AS'); anything else -> None."""
    m = LABEL.match(re.sub(r"\s", "", label or "").upper())
    return (float(m[1]), m[2]) if m else None


def suggest_label(label: str) -> str | None:
    """Suggests surface correction for OCR slips like '4.0A:' -> '4.0AS'."""
    m = SUGGEST.match(re.sub(r"\s", "", label or "").upper())
    return f"{m[1]}{SURFACE_OF[m[2]]}" if m and not from_label(label) else None


def classify_end_kind(ref: str | None) -> str | None:
    """RN-042 §2 endpoint classification:
    S-… / S/… / S/S… / …/S = substation, RMU… = rmu, MP/M.P… = cabinet,
    SP… = joint, «منتهٍ بلا معدة» = unknown, empty = None.
    """
    t = (ref or "").strip()
    if not t:
        return None
    if t == network.NO_EQUIPMENT:
        return "unknown"
    tu = t.upper()
    if re.match(r"^(?:S[-/]|S/S|\d{4,6}/S$)", tu):
        return "substation"
    if tu.startswith("RMU"):
        return "rmu"
    if re.match(r"^M\.?P", tu):
        return "cabinet"
    if re.match(r"^(?:\d+-?)?SP", tu):
        return "joint"
    return "unknown"


def detect_wo_from_name_or_pdf(pdf_path: Path, pdf_bytes: bytes) -> str:
    m = re.search(r"(?<!\d)(\d{9})(?!\d)", pdf_path.name)
    if m:
        return m.group(1)
    try:
        with pymupdf.open(stream=pdf_bytes, filetype="pdf") as doc:
            for pg in doc:
                txt = pg.get_text("text") or ""
                m2 = re.search(r"(?<!\d)(2[4-7]\d{7})(?!\d)", txt)
                if m2:
                    return m2.group(1)
    except Exception:
        pass
    return "000000000"


def parse_pages_arg(pages_arg: str, total_pages: int) -> list[int]:
    if not pages_arg or pages_arg.strip().lower() == "all":
        return list(range(1, total_pages + 1))
    out: list[int] = []
    for part in pages_arg.split(","):
        part = part.strip()
        if "-" in part:
            a, b = part.split("-", 1)
            out.extend(range(max(1, int(a)), min(total_pages, int(b)) + 1))
        elif part.isdigit():
            p = int(part)
            if 1 <= p <= total_pages:
                out.append(p)
    return sorted(set(out))


def read_drawing(pdf_path: Path, pages_arg: str = "all", wo_override: str | None = None) -> dict:
    pdf_bytes = pdf_path.read_bytes()
    doc_hash = hashlib.sha256(pdf_bytes).hexdigest()
    doc_id = f"doc-{doc_hash[:16]}"

    with pymupdf.open(stream=pdf_bytes, filetype="pdf") as doc:
        total_pages = len(doc)

        selected_pages = set(parse_pages_arg(pages_arg, total_pages))
        wo_no = (wo_override or "").strip() or detect_wo_from_name_or_pdf(pdf_path, pdf_bytes)

        all_labels = network.length_labels(pdf_bytes, ocr=lambda: None)  # no OCR module is vendored
        labels_by_page: dict[int, list[dict]] = {}
        for item in all_labels:
            if item["page"] in selected_pages:
                labels_by_page.setdefault(item["page"], []).append(item)

        entities: list[dict] = []
        needs: list[str] = []
        pages_meta: list[dict] = []
        all_runs: list[dict] = []
        all_kits_by_page: list[dict] = []
        service_labels: list[dict] = []
        protected_asphalt_notes: list[dict] = []
        length_table: dict | None = None
        lv_ends_summary: dict[str, dict] = {}
        substations_set: set[str] = set()
        total_cabinets_vector = 0
        total_cabinets_text = 0
        total_sp_dots = 0
        total_length_m = 0.0
        surface_totals: dict[str, float] = {}
        xc_cache: dict = {}
        inventory_rows: list[dict] = []

        for page_no in sorted(selected_pages):
            if length_table is None:
                found = parse_length_table(doc[page_no - 1])
                if found is not None:
                    length_table = {"page": page_no, **found}
            mine = labels_by_page.get(page_no, [])
            readings_in = [{"id": str(i), "points": [x["point"]]} for i, x in enumerate(mine)]
            net = network.network(pdf_bytes, page_no, readings_in)

            # Post-engine printed-page enrichment (RN-047): per-chain size, vector pillar/substation symbols, general service labels
            run_size_map: dict[str, tuple[str, str]] = {}
            chain_pts_map: dict[int, list[tuple[float, float]]] = {}
            symbols = {"pillars": [], "sub_boxes": [], "sp_dots": []}
            pg = None
            inventory: list[dict] = []
            if net.get("printed"):
                pdf_page = doc[page_no - 1]
                pg = network.Page(pdf_page)
                colors_by_chain: dict[int, set[tuple]] = {}
                for idx, (a, b, col) in enumerate(pg.segs):
                    cid = pg.chain[idx] if idx < len(pg.chain) else None
                    if cid is not None:
                        colors_by_chain.setdefault(cid, set()).add(col)
                        chain_pts_map.setdefault(cid, []).extend([(a.x, a.y), (b.x, b.y)])
                for cid, cols in colors_by_chain.items():
                    sz_codes = {pg.legend.get(c) for c in cols if pg.legend.get(c)}
                    if len(sz_codes) == 1:
                        code = next(iter(sz_codes))
                        if code in network.SIZE_OF:
                            run_size_map[f"r{cid}"] = network.SIZE_OF[code]

                for eq in pg.equipment:
                    ek = classify_end_kind(eq["label"])
                    if ek == "substation":
                        substations_set.add(eq["label"])
                    elif ek == "cabinet":
                        total_cabinets_text += 1

                symbols = _detect_vector_symbols(pdf_page, pg)
                inventory = _xc_inventory(pdf_bytes, doc_hash, page_no, pdf_page, xc_cache)
                inventory_rows.extend({"page": page_no, "type": r["type"], "name": r["name"]} for r in inventory)
                total_cabinets_vector += len(symbols["pillars"])
                total_sp_dots += len(symbols["sp_dots"])

                page_srv = _extract_service_labels(pdf_page, pg, page_no)
                service_labels.extend(page_srv)
                page_prot_notes = _extract_protected_asphalt_notes(pdf_page, pg, page_no)
                protected_asphalt_notes.extend(page_prot_notes)
                for srv in page_srv:
                    if srv["size_code"] == "70":
                        # 70 SQMM is black (not_counted in drawing_key.json): each 70ml/70mm = 1 service cable -> 1 RN-038 termination at cabinet + 1 open customer end
                        b70 = lv_ends_summary.setdefault(srv["size"], {
                            "runs": 0,
                            "service_labels": 0,
                            "total_ends": 0,
                            "connected_equipment_ends": 0,
                            "terminations_rn038": 0,
                            "unconnected_customer_ends": 0,
                            "source": "drawing_key:service_label(70)",
                        })
                        b70["runs"] += 1
                        b70["service_labels"] += 1
                        b70["total_ends"] += 2
                        b70["connected_equipment_ends"] += 1
                        b70["terminations_rn038"] += 1
                        b70["unconnected_customer_ends"] += 1

            pages_meta.append({
                "page": page_no,
                "printed": bool(net.get("printed")),
                "voltage": net.get("voltage"),
                "legend": net.get("legend", {}),
                "equipment_count": len(net.get("equipment", [])),
                "cabinets_vector_count": len(symbols["pillars"]),
                "sp_dots_count": len(symbols["sp_dots"]),
                "runs_count": len(net.get("runs", [])),
                "labels_count": len(mine),
                "note": net.get("note"),
            })

            def _resolve_end_with_symbols(end_obj) -> tuple[str, str | None, str]:
                ref = (end_obj.get("equipment") if isinstance(end_obj, dict) else str(end_obj or "")) or ""
                kind = classify_end_kind(ref)
                src = "pdf_text"
                if kind == "unknown" and pg is not None and isinstance(end_obj, dict) and end_obj.get("point"):
                    pt_disp = end_obj["point"]
                    pt_pg = pg.to_page(pt_disp[0], pt_disp[1])
                    # P5 (horus_asbuilt_port_spec §2.3, §4 P5): the end touching a symbol of the copied HORUS inventory first
                    # (xc.equipment_inventory.detect: cabinet / panel frames, stations, PMT); the line-width detector below
                    # stays the fallback. An unclassified symbol or no symbol keeps the end unknown (owner rule).
                    # the NEAREST typed symbol within reach (review L1: not the first row that touches)
                    near = [(_rect_dist(pt_pg.x, pt_pg.y, b), i) for i, row in enumerate(inventory) if INVENTORY_KIND.get(row["type"])
                            for b in row["boxes"]]
                    near = [x for x in near if x[0] < INVENTORY_REACH]
                    hit = inventory[min(near)[1]] if near else None
                    if hit is not None:
                        return hit["name"] or INVENTORY_KIND[hit["type"]].upper(), INVENTORY_KIND[hit["type"]], "xc_inventory"
                    # Check substation vector boxes first (RN-047 / prototype_172)
                    best_sub = min(
                        symbols["sub_boxes"],
                        key=lambda sb: _rect_dist(pt_pg.x, pt_pg.y, sb["rect"]),
                        default=None,
                    )
                    if best_sub is not None and _rect_dist(pt_pg.x, pt_pg.y, best_sub["rect"]) < 1.5:
                        return best_sub["label"], "substation", "vector_symbol"
                    # Check pillar (cabinet) vector boxes (RN-047 / prototype_172: < 1.0 pt)
                    best_pil = min(
                        symbols["pillars"],
                        key=lambda pl: _rect_dist(pt_pg.x, pt_pg.y, pl["rect"]),
                        default=None,
                    )
                    if best_pil is not None and _rect_dist(pt_pg.x, pt_pg.y, best_pil["rect"]) < 1.0:
                        return "PILLAR", "cabinet", "vector_symbol"
                return ref, kind, src

            for run in net.get("runs", []):
                rid = str(run.get("id") or "")
                cid_num = int(rid[1:]) if rid.startswith("r") and rid[1:].isdigit() else None
                r_ends = run.get("ends") or []
                f_ref, f_kind, f_src = _resolve_end_with_symbols(r_ends[0] if len(r_ends) > 0 else "")
                t_ref, t_kind, t_src = _resolve_end_with_symbols(r_ends[1] if len(r_ends) > 1 else "")
                r_volt, r_size = run_size_map.get(rid, (str(net.get("voltage") or ""), ""))

                # RN-047 / prototype_172: when snapping or >2 chain stubs hide an equipment end, check all chain vertices against vector boxes
                if r_volt == "LV" and cid_num is not None and ("unknown" in (f_kind, t_kind)):
                    pts = chain_pts_map.get(cid_num, [])
                    if f_kind != "substation" and t_kind != "substation" and symbols["sub_boxes"]:
                        hit_sb = next((sb for sb in symbols["sub_boxes"] if any(_rect_dist(x, y, sb["rect"]) < 1.5 for x, y in pts)), None)
                        if hit_sb is not None:
                            if f_kind == "unknown":
                                f_ref, f_kind, f_src = hit_sb["label"], "substation", "vector_symbol"
                            elif t_kind == "unknown":
                                t_ref, t_kind, t_src = hit_sb["label"], "substation", "vector_symbol"
                    if f_kind != "cabinet" and t_kind != "cabinet" and symbols["pillars"]:
                        if any(_rect_dist(x, y, pl["rect"]) < 1.0 for x, y in pts for pl in symbols["pillars"]):
                            if f_kind == "unknown":
                                f_ref, f_kind, f_src = "PILLAR", "cabinet", "vector_symbol"
                            elif t_kind == "unknown":
                                t_ref, t_kind, t_src = "PILLAR", "cabinet", "vector_symbol"

                run_copy = {
                    "page": page_no,
                    "id": rid,
                    "size": r_size,
                    "voltage": r_volt,
                    "from": f_ref,
                    "to": t_ref,
                    "from_kind": f_kind,
                    "to_kind": t_kind,
                    "from_source": f_src,
                    "to_source": t_src,
                    "labels": run.get("labels", []),
                }
                all_runs.append(run_copy)

                # RN-038 / RN-047: track LV ends by size (exclude unlabeled blue 4x300 sheet-frame lines; keep all 4x185 magenta runs)
                is_frame_line = (r_size == "4x300" and not run.get("labels"))
                if r_volt == "LV" and r_size and not is_frame_line:
                    bucket = lv_ends_summary.setdefault(r_size, {
                        "runs": 0,
                        "total_ends": 0,
                        "connected_equipment_ends": 0,
                        "terminations_rn038": 0,
                        "unconnected_customer_ends": 0,
                        "substation_ends": 0,
                        "cabinet_ends": 0,
                    })
                    bucket["runs"] += 1
                    bucket["total_ends"] += 2
                    for ek in (f_kind, t_kind):
                        if ek in ("substation", "rmu", "cabinet", "joint"):
                            bucket["connected_equipment_ends"] += 1
                            bucket["terminations_rn038"] += 1
                            if ek == "substation":
                                bucket["substation_ends"] += 1
                            elif ek == "cabinet":
                                bucket["cabinet_ends"] += 1
                        else:
                            bucket["unconnected_customer_ends"] += 1

            kits_obj = net.get("kits") or {}
            if isinstance(kits_obj, dict):
                all_kits_by_page.append({"page": page_no, **kits_obj})

            for i, x in enumerate(mine):
                got = from_label(x["label"])
                if not got:
                    sug = suggest_label(x["label"])
                    needs.append(f"ص{page_no}: الملصق «{x['label']}» غير مقروء" + (f" (مقترح: {sug})" if sug else ""))
                    continue

                length_val, surface_code = got
                prop = net["proposals"].get(str(i)) or {}
                from_ref = str(prop.get("from") or "")
                to_ref = str(prop.get("to") or "")
                from_kind = classify_end_kind(from_ref)
                to_kind = classify_end_kind(to_ref)
                doubt = bool(prop.get("doubt")) or (x.get("source") == "ocr") or not bool(net.get("printed"))
                why = str(prop.get("why") or "")
                src_kind = "pdf_text" if x.get("source") == "text" else "ocr"
                ev_prefix = "نص PDF الأصلي" if src_kind == "pdf_text" else "قراءة ضوئية OCR"
                evidence = f"{ev_prefix} · صفحة {page_no} · {x['label']}" + (f" · {why}" if why else "")

                pt = x["point"]
                ent_key = f"{doc_hash[:12]}:p{page_no}:{i}:{x['label']}:{round(pt[0],4)}:{round(pt[1],4)}"
                ent_id = "seg-" + hashlib.sha1(ent_key.encode("utf-8")).hexdigest()[:20]

                cables_val = prop.get("cables")
                voltage_val = prop.get("voltage") or net.get("voltage") or ""
                size_val = prop.get("size") or ""
                lv_cables_val = prop.get("lv_cables")
                lv_size_val = prop.get("lv_size") or ""

                if not cables_val:
                    doubt = True
                    needs.append(f"ص{page_no} {x['label']}: عدد الكابلات لم يُقرأ تلقائياً")

                total_length_m = round(total_length_m + length_val, 3)
                surface_totals[surface_code] = round(surface_totals.get(surface_code, 0.0) + length_val, 3)

                entities.append({
                    "id": ent_id,
                    "page": page_no,
                    "kind": "segment",
                    "status": "Proposed" if doubt else "Confirmed",
                    "document_id": doc_id,
                    "payload": {
                        "label": x["label"],
                        "length": length_val,
                        "surface": surface_code,
                        "cables": cables_val,
                        "lv_cables": lv_cables_val,
                        "lv_size": lv_size_val,
                        "voltage": voltage_val,
                        "size": size_val,
                        "from": from_ref,
                        "to": to_ref,
                        "from_kind": from_kind,
                        "to_kind": to_kind,
                        "doubt": doubt,
                        "evidence": evidence,
                        "why": why,
                        "extraction": src_kind,
                        "points": [pt],
                    },
                })

    # RN-059 §2 (C1): spatially link each protected-asphalt note to nearby AS segments on the same page (confidence B)
    for note in protected_asphalt_notes:
        n_pg = note["page"]
        n_pt = note["point"]
        as_segs = [e for e in entities if e["page"] == n_pg and (e["payload"].get("surface") or "").upper() == "AS"]
        linked = []
        for e in as_segs:
            ep = (e["payload"].get("points") or [None])[0]
            if ep and math.hypot(ep[0] - n_pt[0], ep[1] - n_pt[1]) <= 0.45:
                linked.append(e)
        if not linked and as_segs:
            linked = as_segs
        note["linked_segment_ids"] = [e["id"] for e in linked]
        note["linked_asphalt_length_m"] = round(sum(float(e["payload"].get("length") or 0.0) for e in linked), 3)
        for e in linked:
            e["payload"]["protected_asphalt_note"] = {
                "street_class": note["street_class"],
                "protected_width_m": note["protected_width_m"],
                "text_confidence": "A",
                "spatial_link_confidence": "B",
                "text": note["text"],
            }

    total_terms_500 = sum((k.get("totals") or {}).get("terminations", 0) for k in all_kits_by_page)
    total_joints_500 = sum((k.get("totals") or {}).get("joints", 0) for k in all_kits_by_page)

    return {
        "schema": "horus-asbuilt-review/1",
        "identity": {
            "work_order": wo_no,
            "type_code": "",
            "contract": "",
        },
        "revision": 1,
        "rule_version": "drawing_reader@b638a636",
        "ready_for_engineering_review": not any(e["payload"]["doubt"] for e in entities) and len(entities) > 0,
        "documents": [
            {
                "id": doc_id,
                "hash": doc_hash,
                "name": pdf_path.name,
                "pages": total_pages,
                "included": 1,
            }
        ],
        "entities": entities,
        "network_summary": {
            "total_segments": len(entities),
            "doubt_segments": sum(1 for e in entities if e["payload"]["doubt"]),
            "total_length_m": total_length_m,
            "surface_totals_m": surface_totals,
            "nodes": {
                "substations": sorted(substations_set),
                "substations_count": len(substations_set),
                "cabinets_count": total_cabinets_vector + total_cabinets_text,
                "cabinets_vector_count": total_cabinets_vector,
                "cabinets_text_count": total_cabinets_text,
                "sp_dots": total_sp_dots,
                "sp_dots_confidence": "C",
                "joints_500": total_joints_500,
                "terminations_500": total_terms_500,
                # P5: the copied HORUS symbol inventory, by type (ends touching one are resolved from it first)
                "inventory_by_type": {t: sum(1 for r in inventory_rows if r["type"] == t)
                                      for t in sorted({r["type"] for r in inventory_rows})},
                "inventory_error": xc_cache.get("error"),
            },
            "pages": pages_meta,
            "runs": all_runs,
            "kits": all_kits_by_page,
            "service_labels": service_labels,
            "protected_asphalt_notes": protected_asphalt_notes,
            "length_table": length_table,
            "lv_ends_by_size": lv_ends_summary,
            "needs": list(dict.fromkeys(needs)),
        },
    }


def main() -> int:
    ap = argparse.ArgumentParser(description="MI PRO As-Built Drawing Reader (horus-asbuilt-review/1)")
    ap.add_argument("pdf", help="Path to As-Built PDF file")
    ap.add_argument("--pages", default="all", help="Page selection: all or comma/range list (e.g. 1,2)")
    ap.add_argument("--wo", default=None, help="Optional work order number override")
    ap.add_argument("--out", default="json", choices=["json"], help="Output format (json)")
    args = ap.parse_args()

    pdf_path = Path(args.pdf)
    if not pdf_path.is_file():
        sys.stderr.write(f"ERROR: PDF not found: {pdf_path}\n")
        return 2

    res = read_drawing(pdf_path, pages_arg=args.pages, wo_override=args.wo)
    sys.stdout.reconfigure(encoding="utf-8")
    sys.stdout.write(json.dumps(res, ensure_ascii=False, indent=2) + "\n")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
