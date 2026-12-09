"""P5 review M1 check: an unnamed cabinet-or-panel frame with a substation name right beside it is that substation's symbol.

wo_56 / wo_57 sketches: the 4x300 cable starts at a small frame with «S/24166» / «S/25355» (the title block's station
number) beside it; the end is a substation, never a cabinet. Order 172 keeps 300 = 62 (33 substation + 29 cabinet).
Prints {"ok": true} or the failures; exit 0 / 1. A sketch not on this machine is reported as skipped, not passed silently.
"""
import json
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from read_drawing import read_drawing  # noqa: E402

UPLOADS = Path(__file__).resolve().parents[2] / "storage" / "uploads"
CASES = [("wo_56/20261205_231150_a16b6391cc5fe319.pdf", "S/24166"), ("wo_57/20261205_231151_0f01b260a8c58025.pdf", "S/25355")]
fails, skipped = [], []
for rel, name in CASES:
    p = UPLOADS / rel
    if not p.is_file():
        skipped.append(rel)
        continue
    runs = read_drawing(p)["network_summary"]["runs"]
    ends = [(r[s + "_kind"], r[s]) for r in runs if r.get("size") == "4x300" for s in ("from", "to") if r[s + "_source"] == "xc_inventory"]
    if ends != [("substation", name)]:
        fails.append({"case": rel, "got": ends, "want": [("substation", name)]})
p = UPLOADS / "wo_172/20261206_054549_7d0f2b72.pdf"
if p.is_file():
    lv = read_drawing(p)["network_summary"]["lv_ends_by_size"]["4x300"]
    got = [lv["terminations_rn038"], lv["substation_ends"], lv["cabinet_ends"], lv["unconnected_customer_ends"]]
    if got != [62, 33, 29, 2]:
        fails.append({"case": "172 4x300", "got": got, "want": [62, 33, 29, 2]})
else:
    skipped.append("wo_172")
print(json.dumps({"ok": not fails and not skipped, "fails": fails, "skipped": skipped}, ensure_ascii=False))
sys.exit(1 if fails or skipped else 0)
