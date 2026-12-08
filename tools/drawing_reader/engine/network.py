"""Read a printed As-Built page's cable network, not only its length labels (ADR-063).

On a printed (AutoCAD) As-Built each MV cable is its own red line, so:
  - the cables in a trench at a length label = the parallel red lines crossing there, a bundle followed cable by cable
    away from its label (ADR-093: 160/174 = 92% against the engineers' confirmed counts on 252065378, 252042997 and
    252017451; a label between two routes is marked doubt, so 7 wrong counts remain unflagged, from 13);
  - a cable's run = its red lines joined end to end; each end is the equipment labelled within reach (S-12345 substation,
    SP-1 switching point, RMU, MP mini-pillar) or «منتهٍ بلا معدة» (a joint, a termination or a route end).
Size is never written per run on these drawings: it comes from the order's materials (asbuilt_rules.order_defaults).
A scanned page has no vector lines (printed=False): its cable count is read from the page image (ADR-065, source
"scan"); runs, ends and size are not. Everything returned is a proposal.
Points are in the page's display frame, normalised 0..1 like a reading's points; rotated pages are handled.
"""
import math
import re
from collections import Counter, defaultdict

import numpy as np
import pymupdf

from engine import knowledge

EQUIPMENT = re.compile(r"^(S-?\d{2,6}|S/\d{3,6}|SP-?\d{1,3}|RMU[-\d]*|M\.?P-?\d*|S/S-?\d*|\d{4,6}/S)$", re.I)
LENGTH = re.compile(r"^\d+(?:\.\d+)?(?:AS|NG|T|CONC|CP)$", re.I)
NO_EQUIPMENT = "منتهٍ بلا معدة"
SPLICE = re.compile(r"^(?:(\d+)-?)?SP(?:-?(\d+))?$", re.I)  # «SP», «SP-2», «2-sp»: a splice point and its joint count (ADR-052)
ARM, MAX_ARMS = 6.0, 4  # points; each red line crossing the circle around a station's cable point = one cable entering
JOIN, REACH, WINDOW, SPACING, EQUIP_REACH = 0.8, 25.0, 10.0, 0.6, 40.0  # points (1/72 in)
FAN_REACH, FAN_ENDS = 30.0, 5  # points; cable ends of other directions around a label: a station's fan of outlets
CHAIN = 3.5  # points: the widest gap between neighbouring cables of one bundle on the measured drawings is 3.2
# A page drawn from a DXF/DWG by engine/cad (ADR-066) says so in its producer: there a cable drawn twice lies exactly on
# itself, and two cables can be drawn 0.4 pt apart (262089911), so only lines that coincide are one cable.
CAD_PRODUCER, CAD_SPACING = "MAQAWELONA engine/cad", 0.05


RED = (1.0, 0.0, 0.0)
SIZE_OF = {"500": ("MV", "3x500"), "300": ("LV", "4x300"), "185": ("LV", "4x185"), "70": ("LV", "4x70")}  # catalogue cables


def _col(c) -> tuple | None:
    return tuple(round(x, 1) for x in c) if c and len(c) == 3 else None


_KEY = knowledge.read("drawing_key")
COMPANY_KEY = {tuple(float(x) for x in k.split(",")): v for k, v in _KEY["cable_colours"].items()}  # ADR-135


def legend(page, drawings) -> dict:
    """The drawing's cable legend: «500 SQMM» with a red stroke beside it -> {colour: "500"}. Empty when the page has none."""
    words = page.get_text("words")
    nums = [w for w in words if w[4].isdigit() and w[4] in SIZE_OF]
    out = {}
    # only a legend written across: a turned one (262089911, read along its column) pairs strokes of the wrong rows
    for s in (w for w in words if w[4].upper() == "SQMM" and w[2] - w[0] > w[3] - w[1] >= 2):
        n = min((w for w in nums if abs(w[1] - s[1]) < 3 and w[2] <= s[0] + 1), key=lambda w: s[0] - w[2], default=None)
        best = None
        for d in drawings:
            c, r = _col(d.get("color")), d["rect"]
            if c and c != (0.0, 0.0, 0.0) and abs((r.y0 + r.y1) / 2 - (s[1] + s[3]) / 2) < 4 and r.x1 <= s[0] + 2                     and s[0] - r.x1 < 120 and r.width > 10 and (best is None or r.x1 > best[1].x1):
                best = (c, r)
        if n and best:
            out[best[0]] = n[4]
    return out


def _join_split(words: list) -> list:
    """A station label printed as two words («S» «202» on 252065378-FINAL) becomes one («S-202»): a word that is only
    «S» or «S-», then a 2-6 digit number on the same baseline, starting within half the text height after it."""
    joined = {}
    for i, w in enumerate(words):
        if re.fullmatch(r"(?i)S-?", w[4]):
            h = w[3] - w[1]
            j = next((j for j, v in enumerate(words) if j not in joined.values() and re.fullmatch(r"\d{2,6}", v[4])
                      and abs(v[3] - w[3]) < 0.25 * h and -0.1 * h <= v[0] - w[2] <= 0.5 * h), None)
            if j is not None:
                joined[i] = j
    out = []
    for i, w in enumerate(words):
        if i in joined:
            v = words[joined[i]]
            out.append((w[0], min(w[1], v[1]), v[2], max(w[3], v[3]), f"S-{v[4]}", *w[5:]))
        elif i not in joined.values():
            out.append(w)
    return out


def _segments(drawings, colours: set) -> list[tuple]:
    out = []
    for d in drawings:
        if (c := _col(d.get("color"))) in colours:
            out += [(it[1], it[2], c) for it in d["items"] if it[0] == "l"]
    return out


def _chains(segs: list[tuple]) -> tuple[list[int], dict]:
    """Union the red lines whose ends meet -> chain id per segment, and each chain's free ends (degree 1)."""
    parent = list(range(len(segs)))

    def root(i):
        while parent[i] != i:
            parent[i] = parent[parent[i]]
            i = parent[i]
        return i
    grid = defaultdict(list)
    for i, (a, b, _) in enumerate(segs):
        for p in (a, b):
            grid[(round(p.x / 2), round(p.y / 2))].append((i, p))
    for (gx, gy), members in list(grid.items()):
        near = [m for dx in (-1, 0, 1) for dy in (-1, 0, 1) for m in grid.get((gx + dx, gy + dy), ())]
        for i, p in members:
            for j, q in near:
                if j != i and abs(p.x - q.x) < JOIN and abs(p.y - q.y) < JOIN:
                    parent[root(j)] = root(i)
    ids = [root(i) for i in range(len(segs))]
    degree = Counter((round(p.x, 1), round(p.y, 1)) for a, b, _ in segs for p in (a, b))
    ends = defaultdict(list)
    for i, (a, b, _) in enumerate(segs):
        for p in (a, b):
            if degree[(round(p.x, 1), round(p.y, 1))] == 1:
                ends[ids[i]].append(p)
    return ids, ends


def _dist(p, a, b):
    dx, dy = b.x - a.x, b.y - a.y
    t = max(0.0, min(1.0, ((p.x - a.x) * dx + (p.y - a.y) * dy) / ((dx * dx + dy * dy) or 1e-9)))
    return math.hypot(p.x - a.x - t * dx, p.y - a.y - t * dy), t


def _crossing(segs: list[tuple], p, near: list | None = None, spacing: float = SPACING) -> list[int]:
    """The cable lines parallel to the nearest one that cross the label's foot point: one index per cable. `near` (a
    list) receives the parallel lines just beyond the window: a bundle next to the label that may belong to it."""
    if not segs:
        return []
    best = min(range(len(segs)), key=lambda i: _dist(p, *segs[i][:2])[0])
    d, t = _dist(p, *segs[best][:2])
    if d > REACH:
        return []
    a, b, _ = segs[best]
    L = math.hypot(b.x - a.x, b.y - a.y) or 1
    ux, uy = (b.x - a.x) / L, (b.y - a.y) / L
    fx, fy = a.x + t * (b.x - a.x), a.y + t * (b.y - a.y)
    cand = []
    for i, (s, e, _) in enumerate(segs):
        l = math.hypot(e.x - s.x, e.y - s.y)
        if l < 1 or abs((e.x - s.x) / l * ux + (e.y - s.y) / l * uy) < 0.98:
            continue
        ps, pe = (s.x - fx) * ux + (s.y - fy) * uy, (e.x - fx) * ux + (e.y - fy) * uy
        if min(ps, pe) > 0.5 or max(ps, pe) < -0.5:
            continue
        cand.append(((s.x - fx) * -uy + (s.y - fy) * ux, i))
    cand.sort()
    # the bundle: the window, grown away from the label while the next parallel line is within CHAIN (84.5AS: 8 cables
    # over 11.3 pt below their label). A label sits beside its bundle, so nothing is added on the label's own side.
    inner = [off for off, _ in cand if abs(off) <= WINDOW]
    lo, hi = min(inner, default=0.0), max(inner, default=0.0)  # chained from the last cable, not from the window's edge
    if (p.x - fx) * -uy + (p.y - fy) * ux <= 0:
        for off, _ in cand:
            if hi < off <= hi + CHAIN:
                hi = off
    else:
        for off, _ in reversed(cand):
            if lo - CHAIN <= off < lo:
                lo = off
    lo, hi = min(lo, -WINDOW), max(hi, WINDOW)
    hits = [(off, i) for off, i in cand if lo <= off <= hi]
    if near is not None:
        near += [i for off, i in cand if hi < off <= hi + WINDOW or lo - WINDOW <= off < lo]
    out, last = [], None
    for off, i in hits:  # lines closer than `spacing` are one cable drawn twice
        if last is None or off - last > spacing:
            out.append(i)
        last = off
    return out


def _rival(segs: list[tuple], p, hit: list[int]) -> int | None:
    """Another cable route the label could belong to: the nearest line of another direction, within 1.6 × the counted
    line's distance + 3 pt, that is not the same cables turning a corner (it would share an end with a counted line),
    and whose own count differs. Its count, or None. Measured: flags 6 of the 14 remaining misses (a short spur beside
    a trunk, a bundle beside a branch) and 3 of the 160 right counts."""
    order = sorted(range(len(segs)), key=lambda i: _dist(p, *segs[i][:2])[0])
    a, b, _ = segs[order[0]]
    d1, L = _dist(p, a, b)[0], math.hypot(b.x - a.x, b.y - a.y) or 1
    ends = [q for i in hit for q in segs[i][:2]]
    for i in order[1:]:
        s, e, _ = segs[i]
        l = math.hypot(e.x - s.x, e.y - s.y)
        if l < 1 or abs((e.x - s.x) / l * (b.x - a.x) / L + (e.y - s.y) / l * (b.y - a.y) / L) >= 0.98:
            continue
        d2, t = _dist(p, s, e)
        if d2 > 1.6 * d1 + 3 or any(math.hypot(q.x - z.x, q.y - z.y) < 1.5 for q in (s, e) for z in ends):
            return None
        n = len(_crossing(segs, pymupdf.Point(s.x + t * (e.x - s.x), s.y + t * (e.y - s.y))))
        return n if n != len(hit) else None
    return None


def _display(page, x: float, y: float) -> list[float]:  # the page's drawing frame -> display point 0..1
    q = pymupdf.Point(x, y) * page.rotation_matrix
    return [round(q.x / page.rect.width, 6), round(q.y / page.rect.height, 6)]


SLIP = re.compile(r"^\d+\.\d+[ANCT]\W?$", re.I)  # one surface letter lost by the OCR («4.0A:»): kept, the review asks it
SCAN_PAGES = 3  # a scanned drawing is a short file; a long one is a package (statements, forms): its pages are not OCR'd


def _ocr():
    from . import winocr
    return winocr.page_words if winocr.available() else None


def length_labels(pdf: bytes, ocr=_ocr) -> list[dict]:
    """Every page's length labels («42.5AS») with their display point: the quick estimate's readings for a drawing with
    none stored yet (ADR-082). A printed page gives its text (the same text the page's pdf.js reader takes); a scanned
    page of a short file is read by Windows OCR (ADR-086), upright and turned 90°, source "ocr", raw text kept as the evidence.
    ocr: () -> (pdf, pages) -> {page: [(x0, y0, x1, y1, text)]} in display points, or None when there is no OCR."""
    out, scanned = [], []
    with pymupdf.open(stream=pdf, filetype="pdf") as d:
        for n, page in enumerate(d, 1):
            words = page.get_text("words")
            out += [{"page": n, "label": w[4], "point": _display(page, (w[0] + w[2]) / 2, (w[1] + w[3]) / 2), "source": "text"}
                    for w in words if LENGTH.match(w[4])]
            if not words and d.page_count <= SCAN_PAGES:
                scanned.append(n)
        read = ocr() if scanned else None
        if not read:
            return out
        turned = pymupdf.open(stream=pdf, filetype="pdf")
        for n in scanned:  # labels along a vertical street are written bottom-to-top: read once more turned 90° clockwise
            turned[n - 1].set_rotation((turned[n - 1].rotation + 90) % 360)
        # shortcut: top-to-bottom text (270°) is not read; none on the measured drawings — add a pass if one turns up
        for src, quarter in ((pdf, False), (turned.tobytes(), True)):
            for n, words in read(src, scanned).items():
                W, H = d[n - 1].rect.width, d[n - 1].rect.height
                for w in words:
                    raw = re.sub(r"\s", "", w[4])
                    label = re.sub(r"(?<=[\d.])O", "0", raw.upper())  # «53.OAS» -> 53.0AS
                    if not (LENGTH.match(label) or SLIP.match(label)):
                        continue
                    u, v = (w[0] + w[2]) / 2, (w[1] + w[3]) / 2
                    x, y = (v, H - u) if quarter else (u, v)  # the turned page's display point back to the page's
                    pt = [round(x / W, 6), round(y / H, 6)]
                    if not any(o["page"] == n and o["label"] == label and math.dist(o["point"], pt) < 0.01 for o in out):
                        out.append({"page": n, "label": label, "point": pt, "source": "ocr", "raw": w[4]})
    return out


class Page:
    def __init__(self, page):
        self.page, self.W, self.H = page, page.rect.width, page.rect.height
        self.spacing = CAD_SPACING if (page.parent.metadata or {}).get("producer", "").startswith(CAD_PRODUCER) else SPACING
        self.printed = len(page.get_text("text").strip()) >= 200 and len(page.get_drawings()) >= 100
        drawings = page.get_drawings() if self.printed else []
        self.legend = legend(page, drawings)  # colour -> size; without one, red lines are the (MV) cables
        if not self.legend and any(w[4].upper() in _KEY["key_words"] for w in page.get_text("words") if w[4].upper() != "500"):
            self.legend = dict(COMPANY_KEY)  # the page carries the template's size key but its layout was not paired (ADR-135)
        self.segs = _segments(drawings, set(self.legend) or {RED})
        self.chain, self.ends = _chains(self.segs)
        degree = Counter((round(p.x, 1), round(p.y, 1)) for a, b, _ in self.segs for p in (a, b))
        self.free = [p for a, b, _ in self.segs for p in (a, b) if degree[(round(p.x, 1), round(p.y, 1))] == 1]  # line ends
        self.free_dir = [(p, (b.x - a.x, b.y - a.y)) for a, b, _ in self.segs for p in (a, b) if degree[(round(p.x, 1), round(p.y, 1))] == 1]
        words = _join_split(page.get_text("words")) if self.printed else []
        self.equipment = [{"label": w[4].upper(), "x": (w[0] + w[2]) / 2, "y": (w[1] + w[3]) / 2} for w in words if EQUIPMENT.match(w[4])]
        self.lengths = [{"label": w[4], "x": (w[0] + w[2]) / 2, "y": (w[1] + w[3]) / 2} for w in words if LENGTH.match(w[4])]
        self.splices = [{"label": w[4], "x": (w[0] + w[2]) / 2, "y": (w[1] + w[3]) / 2, "quantity": int(m[1] or m[2] or 1)}
                        for w in words if (m := SPLICE.match(w[4]))]
        text = page.get_text("text").upper()
        self.voltage = ("LV" if ("0.4KV" in text or "L.T" in text) and "13.8KV" not in text else "MV") if self.segs else None

    def to_page(self, x: float, y: float):  # a reading's display point (0..1) -> the page's drawing frame
        return pymupdf.Point(x * self.W, y * self.H) * self.page.derotation_matrix

    def to_display(self, x: float, y: float) -> list[float]:
        return _display(self.page, x, y)

    def end_of(self, p):
        e = min(self.equipment, key=lambda e: math.hypot(e["x"] - p.x, e["y"] - p.y), default=None)
        return e["label"] if e and math.hypot(e["x"] - p.x, e["y"] - p.y) <= EQUIP_REACH else None

    def runs(self) -> list[dict]:
        by_chain = defaultdict(list)
        for lab in self.lengths:
            hit = _crossing(self.segs, pymupdf.Point(lab["x"], lab["y"]), spacing=self.spacing)
            for i in hit:
                by_chain[self.chain[i]].append(lab["label"])
        out = []
        for cid, ends in self.ends.items():
            out.append({"id": f"r{cid}", "ends": [{"point": self.to_display(p.x, p.y), "equipment": self.end_of(p) or NO_EQUIPMENT} for p in ends[:2]],
                        "labels": sorted(set(by_chain.get(cid, [])))})
        return out

    def _arms(self, p) -> tuple[int, int | None]:
        """(cables entering at p, nearest chain): the red lines crossing a circle ARM around p's cable point.

        The cable point is the nearest red line, unless that line only passes by (p is mid-line) and a cable ends at most
        twice as far away: then the cable ending there is the station's own (S-6802: a street cable runs past its label)."""
        k = min(range(len(self.segs)), key=lambda i: _dist(p, *self.segs[i][:2])[0])
        d, t = _dist(p, *self.segs[k][:2])
        if d > EQUIP_REACH:
            return 0, None
        a, b, _ = self.segs[k]
        o = pymupdf.Point(a.x + t * (b.x - a.x), a.y + t * (b.y - a.y))
        if min(math.hypot(o.x - a.x, o.y - a.y), math.hypot(o.x - b.x, o.y - b.y)) > ARM:
            f = min(self.free, key=lambda q: math.hypot(q.x - p.x, q.y - p.y), default=None)
            if f and math.hypot(f.x - p.x, f.y - p.y) <= min(2 * d, EQUIP_REACH):
                o, k = f, next(i for i, (s, e, _) in enumerate(self.segs) if f in (s, e))
        hits = []
        for s, e, _ in self.segs:
            dx, dy, fx, fy = e.x - s.x, e.y - s.y, s.x - o.x, s.y - o.y
            A, B, C = dx * dx + dy * dy, 2 * (fx * dx + fy * dy), fx * fx + fy * fy - ARM * ARM
            if A and B * B >= 4 * A * C:
                r = math.sqrt(B * B - 4 * A * C)
                hits += [(s.x + u * dx, s.y + u * dy) for u in ((-B - r) / (2 * A), (-B + r) / (2 * A)) if 0 <= u <= 1]
        seen = []
        for h in hits:  # a line drawn twice crosses at the same place; two cables can be drawn 1 pt apart (S-15058)
            if all(math.hypot(h[0] - q[0], h[1] - q[1]) > self.spacing for q in seen):
                seen.append(h)
        return len(seen), self.chain[k]

    def kits(self) -> dict:
        """ADR-084: termination kits per station = cables entering it (a cable passing through = in + out = 2), joint kits
        per splice label = its number; each allocated to the run (route) it sits on. A proposal for the engineer.
        Measured on 252065378 (the confirmed kits): stations 39/40 exact, the 40th marked doubt; joints 16/16."""
        terms, joints = [], []
        for e in self.equipment:
            if SPLICE.match(e["label"]) or not self.segs:
                continue
            n, ch = self._arms(pymupdf.Point(e["x"], e["y"]))
            if n:  # more than MAX_ARMS = other lines crowd the station (S-31365 read 10 for 1): asked, not proposed
                terms.append({"label": e["label"], "point": self.to_display(e["x"], e["y"]), "quantity": n if n <= MAX_ARMS else None,
                              "run": f"r{ch}", "doubt": n > MAX_ARMS})
        for sp in self.splices:
            _, ch = self._arms(pymupdf.Point(sp["x"], sp["y"])) if self.segs else (0, None)
            joints.append({"label": sp["label"], "point": self.to_display(sp["x"], sp["y"]), "quantity": sp["quantity"],
                           "run": f"r{ch}" if ch is not None else None})
        return {"terminations": terms, "joints": joints, "totals": {"terminations": sum(t["quantity"] or 0 for t in terms),
                                                                     "joints": sum(j["quantity"] for j in joints)}}

    def _fan(self, p) -> bool:
        """ADR-096: the label sits in a large station's fan of outlets: FAN_ENDS or more cable lines of other directions
        than the counted one end within FAN_REACH. There the parallel lines are only part of the cables (2.5AS on
        252065378: 3 counted of 10), so the count is asked. Measured: the 3 fan misses flagged, no right count."""
        a, b, _ = min(self.segs, key=lambda sg: _dist(p, *sg[:2])[0])
        L = math.hypot(b.x - a.x, b.y - a.y) or 1
        ends = 0
        for q, (dx, dy) in self.free_dir:
            l = math.hypot(dx, dy)
            if l and math.hypot(q.x - p.x, q.y - p.y) <= FAN_REACH and abs(dx / l * (b.x - a.x) / L + dy / l * (b.y - a.y) / L) < 0.98:
                ends += 1
        return ends >= FAN_ENDS

    def propose(self, x: float, y: float) -> dict | None:
        """Cables, voltage and (when every cable there runs between the same two ends) from/to at a reading's point."""
        beside: list = []
        hit = _crossing(self.segs, self.to_page(x, y), beside, self.spacing)
        if not hit:
            return None
        feeders = []
        for i in hit:
            ends = self.ends.get(self.chain[i], [])
            feeders.append(tuple(sorted((self.end_of(p) or NO_EQUIPMENT) for p in ends[:2])) if len(ends) >= 2 else None)
        out = {"cables": len(hit), "voltage": self.voltage, "feeders": [list(f) for f in feeders if f],
               "why": f"{len(hit)} خط كابل متوازٍ عند الملصق على المخطط المطبوع", "doubt": bool(beside)}
        if beside:  # the measured misses are bundles beside the label: say so instead of guessing
            out["why"] += "؛ قد يكون أكثر — راجع (كابلات أخرى بجوار الملصق)"
        if self._fan(self.to_page(x, y)):
            out["doubt"] = True
            out["why"] += "؛ راجع: الملصق عند مخارج محطة كبيرة والكابلات غير متوازية هناك — العدد لا يُقرأ"
        if (other := _rival(self.segs, self.to_page(x, y), hit)) is not None:  # two routes meet at the label: ask
            out["doubt"] = True
            out["why"] += f"؛ راجع: الملصق بين مسارين ({len(hit)} أو {other} كابل)"
        sizes = {self.legend.get(self.segs[i][2]) for i in hit}
        if len(sizes) == 1 and None not in sizes:  # every cable there has the legend's colour of one size
            out["voltage"], out["size"] = SIZE_OF[sizes.pop()]
            out["why"] += f"؛ اللون حسب مفتاح المخطط = {out['size']}"
        elif None not in sizes and len(sizes) > 1:  # a mixed trench (ADR-130): MV cables + one LV size beside them
            by = Counter(self.legend[self.segs[i][2]] for i in hit)
            lv = [s for s in by if SIZE_OF[s][0] == "LV"]
            if "500" in by and len(lv) == 1:
                out.update({"cables": by["500"], "voltage": "MV", "size": SIZE_OF["500"][1], "lv_cables": by[lv[0]], "lv_size": SIZE_OF[lv[0]][1]})
                out["why"] += f"؛ خندق مختلط حسب مفتاح المخطط: {by['500']} × 3x500 و{by[lv[0]]} × {SIZE_OF[lv[0]][1]}"
            else:
                out["doubt"] = True
                out["why"] += "؛ راجع: مقاسان منخفضان في الخندق نفسه (" + "، ".join(f"{n} × {SIZE_OF[s][1]}" for s, n in by.items()) + ")"
        same = {f for f in feeders}
        ends = next(iter(same)) if len(same) == 1 else None
        if ends and ends[0] != ends[1] and any(e != NO_EQUIPMENT for e in ends):  # two different ends, at least one real
            out["from"], out["to"] = same.pop()
            out["why"] += f"؛ الكابل من {out['from']} إلى {out['to']}"
        return out


# Scanned pages (ADR-065): the same count read from the page image. Measured on the confirmed readings: 8/8 on the
# scanned 252113059; 147/174 = 84% on the printed drawings rendered to images (90% of those not marked doubt), 131/174
# = 75% on them as 200 dpi JPEG scans (86% of those not marked doubt).
ZOOM, LINE, ALONG, GAP, THICK = 6.0, 4.0, 4.0, 0.3, 1.6  # px per point; the rest in points
ANGLES = np.radians(np.arange(0, 180, 3))


def _red(rgb: np.ndarray) -> np.ndarray:
    r, g, b = (rgb[..., i].astype(np.int16) for i in range(3))
    return (r > 120) & (r - g > 60) & (r - b > 25)  # red and pink cable strokes, not black, blue or yellow


def _blue(rgb: np.ndarray) -> np.ndarray:
    r, g, b = (rgb[..., i].astype(np.int16) for i in range(3))
    # 300 SQMM blue (company key, ADR-135). Measured on the scans: ink r 17-64, b-r 110-160; the JPEG fringe beside the red
    # cables is pale cyan (r 120-165, b-r ~77) and must not count
    return (r < 100) & (b - r > 90) & (b - g > 20)


def _at(m: np.ndarray, xs, ys) -> np.ndarray:
    ok = (xs >= 0) & (xs < m.shape[1]) & (ys >= 0) & (ys < m.shape[0])
    out = np.zeros(np.shape(xs), bool)
    out[ok] = m[ys[ok].astype(int), xs[ok].astype(int)]
    return out


def _strokes(prof: np.ndarray) -> list[int]:
    """Widths (px) of the separate strokes along a profile; a gap under GAP is one stroke."""
    w, last = [], -10 ** 6
    for i in np.nonzero(prof)[0]:
        if i - last > GAP * ZOOM + 1:
            w.append(1)
        else:
            w[-1] += i - last
        last = i
    return w


def scan_count(page, X: float, Y: float) -> dict | None:
    """The red cable lines across a label at (X, Y) on a page image (display frame, points): the nearest straight red
    stroke gives the cable direction, then profiles across it count the parallel strokes within WINDOW. Strokes that do
    not run along the cable (red text such as «2 M») are not counted. None when no cable line is within REACH."""
    half = REACH + 2 * WINDOW + ALONG + LINE
    clip = pymupdf.Rect(X - half, Y - half, X + half, Y + half) & page.rect
    if clip.is_empty:
        return None
    pix = page.get_pixmap(matrix=pymupdf.Matrix(ZOOM, ZOOM), clip=clip, colorspace=pymupdf.csRGB, alpha=False)
    rgb = np.frombuffer(pix.samples, np.uint8).reshape(pix.height, pix.width, 3)
    m, mb = _red(rgb), _blue(rgb)
    x, y = (X - clip.x0) * ZOOM, (Y - clip.y0) * ZOOM
    ys, xs = np.nonzero(m)
    d = np.hypot(xs - x, ys - y)
    t = np.arange(-LINE * ZOOM, LINE * ZOOM + 1)
    dirs = np.stack([np.cos(ANGLES), np.sin(ANGLES)], 1)
    q = None
    order = np.argsort(d)
    for k in order[:: max(1, len(order) // 400)][:400]:  # shortcut: ≤400 candidates; enough on every measured page
        if d[k] > REACH * ZOOM:
            break
        score = _at(m, xs[k] + dirs[:, :1] * t, ys[k] + dirs[:, 1:] * t).mean(1)
        if score.max() >= 0.9:  # a straight stroke LINE long each way: a cable, not text or a speck
            q, (ux, uy) = (xs[k], ys[k]), dirs[score.argmax()]
            break
    if q is None:
        return None
    nx, ny = -uy, ux
    s = np.arange(-2 * WINDOW * ZOOM, 2 * WINDOW * ZOOM + 1)
    inner = np.abs(s) <= WINDOW * ZOOM
    counts, beside, widths, blue, sides = [], 0, [], [], set()
    for a in np.arange(-ALONG * ZOOM, ALONG * ZOOM + 1, ZOOM):
        cx, cy = q[0] + a * ux, q[1] + a * uy
        if not _at(m, cx + np.array([-1.0, 0, 1]) * nx, cy + np.array([-1.0, 0, 1]) * ny).any():
            continue  # past the line's end
        px, py = cx + s * nx, cy + s * ny
        prof = _at(m, px[:, None] + ux * t, py[:, None] + uy * t).mean(1) >= 0.6  # strokes running along the cable only
        w = _strokes(prof & inner)
        if max(w, default=0) > 3 * ZOOM:
            continue  # this profile runs along a crossing line
        counts.append(len(w))
        widths += w
        pb = _at(mb, px[:, None] + ux * t, py[:, None] + uy * t).mean(1) >= 0.6
        blue.append(len(_strokes(pb & inner)))
        red_at = np.nonzero(prof & inner)[0]
        for i in np.nonzero(pb & inner)[0] if len(red_at) else []:  # which side of the red bundle each blue stroke lies
            sides.add(int(np.sign(i - red_at.mean())))
        beside += len(_strokes(prof)) > len(w)
    if not counts or not widths:
        return None
    vals, freq = np.unique(counts, return_counts=True)
    bv, bf = np.unique(blue, return_counts=True)
    return {"cables": int(vals[freq.argmax()]), "agree": float(freq.max() / len(counts)), "beside": beside > len(counts) // 2,
            "thick": max(widths) > max(2 * min(widths), THICK * ZOOM),  # strokes blurred into one: maybe more cables
            "blue": int(bv[bf.argmax()]), "duct": sides >= {-1, 1}}


def scan_propose(page, x: float, y: float) -> dict | None:
    """A reading's proposal on a scanned page: cables and voltage (red = MV, as on the printed pages without a legend)."""
    c = scan_count(page, x * page.rect.width, y * page.rect.height)
    if not c or not c["cables"]:
        return None
    out = {"cables": c["cables"], "voltage": "MV", "size": SIZE_OF["500"][1], "feeders": [], "source": "scan", "doubt": False,
           "why": f"{c['cables']} خط كابل أحمر متوازٍ عند الملصق في صورة المخطط الممسوح؛ الأحمر = 3x500 حسب مفتاح الشركة"}
    if c["blue"] and c["duct"]:  # blue on both sides of the red cable: a duct's walls (252076056 «CP»), not 300 cables
        out["why"] += "؛ خطان أزرقان حول الكابل = ماسورة سحب، لا كابل"
    elif c["blue"]:  # a mixed trench (ADR-130) by the key's blue = 300; unmeasured on scans, so always asked
        out.update({"lv_cables": c["blue"], "lv_size": SIZE_OF["300"][1], "doubt": True})
        out["why"] += f"؛ راجع: {c['blue']} خط أزرق بجواره = 4x300 حسب المفتاح (خندق مختلط؟)"
    for bad, why in ((c["beside"], "كابلات أخرى بجوار الملصق"), (c["agree"] < 0.6, "العدد يتغير على طول الخط"),
                     (c["thick"], "خطوط ملتصقة في المسح")):
        if bad:
            out["doubt"] = True
            out["why"] += f"؛ راجع ({why})"
    return out


def network(pdf: bytes, page_no: int, readings: list[dict]) -> dict:
    """readings: [{id, points:[[x, y]]}] of this page -> {printed, voltage, equipment, runs, proposals}."""
    with pymupdf.open(stream=pdf, filetype="pdf") as d:
        pg = Page(d[page_no - 1])
        propose = pg.propose if pg.printed else lambda x, y: scan_propose(pg.page, x, y)
        proposals = {}
        for r in readings:
            if r.get("points"):
                x, y = r["points"][0]
                if (p := propose(x, y)):
                    proposals[r["id"]] = p
        return {"page": page_no, "printed": pg.printed, "voltage": pg.voltage or ("MV" if proposals else None),
                "legend": {"-".join(map(str, k)): v for k, v in pg.legend.items()},
                "equipment": [{"label": e["label"], "point": pg.to_display(e["x"], e["y"])} for e in pg.equipment],
                "runs": pg.runs(), "proposals": proposals, "kits": pg.kits(),
                "note": None if pg.printed else "صفحة ممسوحة: عدد الكابلات والمقاس من ألوان مفتاح الشركة في الصورة (الأحمر 500، الأزرق 300)؛ "
                                                "البنفسجي 185 لا يتميز عن الأحمر في المسح، والأطراف لا تُقرأ"}
