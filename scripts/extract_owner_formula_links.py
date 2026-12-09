"""ROADMAP 3.0B — material -> contract item links from the FORMULAS of the owner's certificate workbooks (read only).

Reads every sibling workbook of «شهادة المقايسة السهلي تلقائي.xlsx» that has a «بنود الحساب» sheet (the تلقائي family and
«السهلي القيادة النهائية.xlsm»), never writes to them, and writes one evidence row per (material, price year, workbook):

  item chain   بنود الحساب!A<r> (item code) / B<r> (formula) -> the calc cell it sums ('2026'!F76, 'كميات 2021'!F76 ...)
               -> the calc cell's formula -> its INPUT cells of the same section (B for the LV block, K for the MV block)
               -> the labels of those input rows (size 300 / 185 / 70, voltage «13.8ك.ف» / «33ك.ف», or the
               «كيبلين مختلفين» transition row).
  material     «المواد المجمعة» (identical in every workbook — checked): a material of the cable / joint / termination
               groups 1010101..1010304 is placed on a calc row ONLY when its group description's kind, voltage, core count
               and every size equal that row's labels (LV rows = 4-core, MV rows = 3-core; a C/R joint of two metals and a
               plug-in termination are never placed: two possible items). Anything else = no owner source (a question).
  direct       a formula of the «المواد» sheet that reads a calc cell (e.g. المواد!L10 = '2026'!F75) is written as its own
               evidence row (kind=direct) — it is compared, never trusted over the item chain.

Usage: python -I scripts/extract_owner_formula_links.py <owner dir> <out csv>
"""
from __future__ import annotations

import csv
import hashlib
import os
import re
import sys

import openpyxl
from openpyxl.utils import column_index_from_string, get_column_letter

ITEM_SHEET = "بنود الحساب"
GROUPS_SHEET = "المواد المجمعة"
DIRECT_SHEET = "المواد"
CALC_YEARS = {"2026": 2026, "كميات 2026": 2026, "كميات 2027": 2026, "كميات 2021": 2021}
REF_RE = re.compile(r"(?:'([^']+)'|([A-Za-z0-9_؀-ۿ]+))!\$?([A-Z]{1,3})\$?(\d+)")
SECTION_HEADERS = {
    "كابلات": "cable",
    "لحامات": "joint",
    "نهايات": "term",
}
RELATION = {"cable": "تمديد", "joint": "وصلة", "term": "نهاية"}
GROUP_PREFIXES = ("1010101", "1010102", "1010103", "1010201", "1010202", "1010203", "1010301", "1010302", "1010303", "1010304")


def sha256(path: str) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as fh:
        for chunk in iter(lambda: fh.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def text(v) -> str:
    if v is None:
        return ""
    if hasattr(v, "text"):  # ArrayFormula
        return str(v.text or "")
    return str(v).strip()


def grid(ws, max_row: int, max_col: int = 16) -> dict[tuple[int, int], object]:
    out: dict[tuple[int, int], object] = {}
    for r, row in enumerate(ws.iter_rows(min_row=1, max_row=max_row, max_col=max_col, values_only=True), start=1):
        for c, v in enumerate(row, start=1):
            if v is not None:
                out[(r, c)] = v
    return out


def calc_layout(g: dict) -> dict:
    """Sections of the two blocks (LV: label A, input B, item C, calc F — MV: label H, voltage J, input K, item M, calc O)."""
    blocks = {"LV": {"label": 1, "input": 2, "item": 3, "calc": 6, "volt": None, "word": "منخفض"},
              "MV": {"label": 8, "input": 11, "item": 13, "calc": 15, "volt": 10, "word": "متوسط"}}
    rows = sorted({r for (r, _c) in g})
    out = {}
    for name, b in blocks.items():
        sections = []  # (header row, kind)
        for r in rows:
            lab = text(g.get((r, b["label"])))
            for word, kind in SECTION_HEADERS.items():
                if lab.startswith(word) and b["word"] in lab:
                    sections.append((r, kind))
        bounds = []
        for i, (hr, kind) in enumerate(sections):
            end = sections[i + 1][0] - 1 if i + 1 < len(sections) else hr + 8
            # a section ends at the next row whose LV label is a group title (e.g. «اللحامات», «النهايات», signatures)
            for r in range(hr + 1, end + 1):
                t = text(g.get((r, 1)))
                if t and not re.fullmatch(r"\d+", t) and "كيبلين" not in t and r > hr + 1:
                    end = r - 1
                    break
            bounds.append({"header": hr, "kind": kind, "first": hr + 1, "last": end})
        out[name] = {"cols": b, "sections": bounds}
    return out


def row_label(g: dict, block: dict, sec: dict, r: int) -> dict:
    lab = text(g.get((r, block["cols"]["label"])))
    mixed = "مختلف" in lab or "مختف" in lab
    named = re.search(r"(13\.8|33)\s*ك", lab)
    volt = (named.group(1) + "ك.ف") if named else ""  # a row that names its voltage (the transition rows) keeps it
    if not volt and block["cols"]["volt"] is not None:
        for rr in range(r, sec["first"] - 1, -1):
            v = text(g.get((rr, block["cols"]["volt"])))
            if v:
                volt = v
                break
    return {"row": r, "label": lab, "volt": volt, "mixed": mixed}


def volt_class(s: str, block_name: str) -> str:
    if block_name == "LV":
        return "LV"
    s = s.replace(" ", "")
    if s.startswith("33"):
        return "MV33"
    return "MV15"  # the MV rows name 33 kV explicitly; an unnamed MV row (the cables) is the 13.8 kV network


def parse_group(gd: str) -> dict | None:
    d = gd.upper().replace(" ", "")
    if d.startswith("CABLE"):
        kind = "cable"
    elif d.startswith("JOINT") or d.startswith("SPLICE"):
        kind = "joint"
    elif d.startswith("TERM"):
        kind = "term"
    else:
        return None
    if "1KV" in d:
        volt = "LV"
    elif "15KV" in d:
        volt = "MV15"
    elif "36KV" in d or "35KV" in d:
        volt = "MV33"
    else:
        return None
    if kind == "cable":
        m = re.search(r",(\d)C,(\d+)", d)
        if not m:
            return None
        cores, sizes = int(m.group(1)), {int(m.group(2))}
    else:
        m = re.search(r"(\d)X(\d+)(?:-(\d+))?", d)
        if not m:
            return None
        cores = int(m.group(1))
        sizes = {int(m.group(2))} | ({int(m.group(3))} if m.group(3) else set())
    metals = set(re.findall(r"\b(CU|AL)\b", d.replace(",", " ").replace("-", " ")))
    return {"kind": kind, "volt": volt, "cores": cores, "sizes": sizes, "trans": "TRANS" in d, "cr": "C/R" in d,
            "plugin": "PLUGIN" in d, "mixed_metal": len(metals) > 1}


def matches(mat: dict, rows: list[dict], kind: str, block_name: str) -> bool:
    if mat["kind"] != kind or mat["plugin"]:
        return False
    if block_name == "LV" and mat["cores"] != 4:
        return False
    if block_name == "MV" and mat["cores"] != 3:
        return False
    if mat["cr"] and mat["mixed_metal"]:
        return False  # straight or transition: two possible items — a question, never a pick
    vclasses = {volt_class(r["volt"], block_name) for r in rows}
    if vclasses != {mat["volt"]}:
        return False
    if any(r["mixed"] for r in rows):
        return mat["trans"] and all(r["mixed"] for r in rows)
    if mat["trans"]:
        return False
    labels = set()
    for r in rows:
        if not re.fullmatch(r"\d+", r["label"]):
            return False
        labels.add(int(r["label"]))
    return mat["sizes"] <= labels


def main() -> int:
    if len(sys.argv) != 3:
        print(__doc__)
        return 2
    base, out_csv = sys.argv[1], sys.argv[2]
    files = sorted(f for f in os.listdir(base)
                   if f.lower().endswith((".xlsx", ".xlsm")) and not f.startswith("~$")
                   and (f.startswith("شهادة المقايسة السهلي") or f == "السهلي القيادة النهائية.xlsm"))
    evidence = []
    groups_fp = {}
    for f in files:
        path = os.path.join(base, f)
        digest = sha256(path)
        wb = openpyxl.load_workbook(path, read_only=True, data_only=False)
        if ITEM_SHEET not in wb.sheetnames or GROUPS_SHEET not in wb.sheetnames:
            print(f"skip (no {ITEM_SHEET}): {f}", file=sys.stderr)
            continue
        # materials of the cable / joint / termination groups
        mats = {}
        fp = hashlib.sha256()
        for row in wb[GROUPS_SHEET].iter_rows(min_row=2, max_col=5, values_only=True):
            mc, gc, md, gd = (text(x) for x in row[:4])
            fp.update(f"{mc}|{gc}|{md}|{gd}\n".encode("utf-8"))
            if gc[:7] in GROUP_PREFIXES and mc:
                p = parse_group(gd)
                if p is not None:
                    mats[mc] = {"desc": md, "group": gc, "group_desc": gd, **p}
        groups_fp[f] = fp.hexdigest()
        calc_cache = {}

        def calc(sheet: str):
            if sheet not in calc_cache:
                g = grid(wb[sheet], 130)
                calc_cache[sheet] = (g, calc_layout(g))
            return calc_cache[sheet]

        items = grid(wb[ITEM_SHEET], 200, 3)
        for (r, c), v in sorted(items.items()):
            if c != 1:
                continue
            code = text(v)
            if not re.fullmatch(r"30[45]\d{6}", code):
                continue
            formula = text(items.get((r, 2)))
            refs = [(a or b, col, int(row)) for a, b, col, row in REF_RE.findall(formula)]
            gate = "الإنشاءات!$C$11" in formula
            for sheet, col, crow in refs:
                if sheet not in CALC_YEARS or sheet not in wb.sheetnames:
                    continue
                year = CALC_YEARS[sheet]
                g, lay = calc(sheet)
                block_name = "LV" if column_index_from_string(col) == 6 else ("MV" if column_index_from_string(col) == 15 else "")
                if not block_name:
                    continue
                block = lay[block_name]
                sec = next((s for s in block["sections"] if s["first"] <= crow <= s["last"]), None)
                if sec is None:
                    continue
                cf = text(g.get((crow, block["cols"]["calc"])))
                in_col = get_column_letter(block["cols"]["input"])
                # the input cells of the calc cell's own section (an allowance read from another section is not a label)
                in_rows = sorted({int(m) for m in re.findall(rf"(?<![A-Z$]){in_col}\$?(\d+)", cf) if sec["first"] <= int(m) <= sec["last"]})
                if not in_rows:
                    continue
                labels = [row_label(g, block, sec, rr) for rr in in_rows]
                sheet_item = text(g.get((crow, block["cols"]["item"])))
                for mc, m in sorted(mats.items()):
                    if not matches(m, labels, sec["kind"], block_name):
                        continue
                    evidence.append({
                        "material_code": mc, "material_desc": m["desc"], "group_code": m["group"], "group_desc": m["group_desc"],
                        "price_year": year, "relation": RELATION[sec["kind"]], "item_code": code, "kind": "item_chain",
                        "owner_file": f, "owner_sha256": digest, "item_cell": f"{ITEM_SHEET}!B{r}", "item_formula": formula,
                        "calc_cell": f"{sheet}!{col}{crow}", "calc_formula": cf,
                        "input_rows": " + ".join(f"{in_col}{x['row']}={x['label']}{(' ' + x['volt']) if x['volt'] else ''}" for x in labels),
                        "calc_sheet_item": sheet_item, "wo_type_gate": "IF(الإنشاءات!C11=\"لا\",0,…)" if gate else "",
                    })
        # direct formulas of the «المواد» sheet that read a calc cell
        if DIRECT_SHEET in wb.sheetnames:
            for r, row in enumerate(wb[DIRECT_SHEET].iter_rows(min_row=1, max_col=40, values_only=True), start=1):
                vals = [text(x) for x in row]
                mc = next((x.lstrip("0") for x in vals if re.fullmatch(r"0?8\d{6}", x)), "")
                for ci, v in enumerate(vals, start=1):
                    if not v.startswith("="):
                        continue
                    for a, b, col, crow in REF_RE.findall(v):
                        sheet = a or b
                        if sheet not in CALC_YEARS or not mc:
                            continue
                        g, lay = calc(sheet)
                        blk = "LV" if col == "F" else ("MV" if col == "O" else "")
                        item = text(g.get((int(crow), lay[blk]["cols"]["item"]))) if blk else ""
                        m = mats.get(mc, {})
                        evidence.append({
                            "material_code": mc, "material_desc": m.get("desc", ""), "group_code": m.get("group", ""),
                            "group_desc": m.get("group_desc", ""), "price_year": CALC_YEARS[sheet], "relation": "",
                            "item_code": item, "kind": "direct", "owner_file": f, "owner_sha256": digest,
                            "item_cell": f"{DIRECT_SHEET}!{get_column_letter(ci)}{r}", "item_formula": v,
                            "calc_cell": f"{sheet}!{col}{crow}", "calc_formula": text(g.get((int(crow), column_index_from_string(col)))),
                            "input_rows": "", "calc_sheet_item": item, "wo_type_gate": "",
                        })
        wb.close()
    if len(set(groups_fp.values())) > 1:
        print("WARNING: «المواد المجمعة» differs between workbooks: " + repr(groups_fp), file=sys.stderr)
    cols = ["material_code", "material_desc", "group_code", "group_desc", "price_year", "relation", "item_code", "kind",
            "owner_file", "owner_sha256", "item_cell", "item_formula", "calc_cell", "calc_formula", "input_rows",
            "calc_sheet_item", "wo_type_gate"]
    seen = set()
    rows = []
    for e in evidence:
        key = tuple(e[c] for c in cols)
        if key not in seen:
            seen.add(key)
            rows.append(e)
    rows.sort(key=lambda e: (e["material_code"], -e["price_year"], e["kind"], e["owner_file"], e["calc_cell"]))
    with open(out_csv, "w", encoding="utf-8", newline="") as fh:
        w = csv.DictWriter(fh, fieldnames=cols, lineterminator="\n")
        w.writeheader()
        w.writerows(rows)
    chains = [e for e in rows if e["kind"] == "item_chain"]
    print(f"files={len(groups_fp)} evidence={len(rows)} item_chain={len(chains)} direct={len(rows) - len(chains)} "
          f"materials={len({e['material_code'] for e in chains})} pairs={len({(e['material_code'], e['price_year']) for e in chains})}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
