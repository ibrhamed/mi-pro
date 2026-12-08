#!/usr/bin/env python3
"""Smoke & acceptance test for tools/drawing_reader (RN-042 / RN-046 / RN-047).

Verifies:
  1. Vendored files SHA-256 integrity (RN-046 §5 — fails if pinned @b638a636 files change).
  2. Unit checks on from_label / suggest_label / classify_end_kind.
  3. RN-047 acceptance on WO 172 (if PDF present):
     - 9 substations, 32 cabinets
     - LV RN-038 terminations: 4x70=11, 4x185=20, 4x300=62 (+2 open B)
     - 500 joints=19, 500 terminations=18, sp_dots=40 (informational C)
     - total trench length 7,953 m (±1%), zero segments without evidence.
"""
from __future__ import annotations

import hashlib
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

import read_drawing as rd  # noqa: E402

PINNED_SHA256 = {
    "engine/network.py": "4C8141735F703783BEC1684E5A8534371DB4CF1CC68ED2E0F9943228DA430F9E",
    "engine/knowledge.py": "3302FB75164C802135324D1E682F9DA0107DDEBA13F46448F1E534006215845D",
    "data/drawing_key.json": "7DEF10C426C023AC93842812A6C549BE07CCCC2A331B27CBA3BD9E12C1142164",
}


def test_vendored_sha256() -> None:
    for rel, expected in PINNED_SHA256.items():
        p = ROOT / rel
        assert p.is_file(), f"Missing vendored file: {rel}"
        actual = hashlib.sha256(p.read_bytes()).hexdigest().upper()
        assert actual == expected, f"SHA-256 mismatch on {rel}: expected {expected}, got {actual}"


def test_unit() -> None:
    assert rd.from_label("42.5AS") == (42.5, "AS")
    assert rd.from_label("1\\13.5AS") == (13.5, "AS")
    assert rd.from_label("110.0NG") == (110.0, "NG")
    assert rd.from_label("bad") is None
    assert rd.suggest_label("4.0A:") == "4.0AS"

    assert rd.classify_end_kind("S/45144") == "substation"
    assert rd.classify_end_kind("S-6802") == "substation"
    assert rd.classify_end_kind("RMU-12") == "rmu"
    assert rd.classify_end_kind("MP-04") == "cabinet"
    assert rd.classify_end_kind("M.P-04") == "cabinet"
    assert rd.classify_end_kind("SP-2") == "joint"
    assert rd.classify_end_kind("منتهٍ بلا معدة") == "unknown"
    assert rd.classify_end_kind("") is None

    # RN-046 §4: general service cable label matching (Nml / Nmm / N mm)
    assert rd.SERVICE_LABEL.match("70ml") and rd.SERVICE_LABEL.match("185ML") and rd.SERVICE_LABEL.match("70mm")
    assert rd.SERVICE_LABEL.match("35ml") and rd.SERVICE_LABEL.match("25mm")
    assert not rd.SERVICE_LABEL.match("70LT") and not rd.SERVICE_LABEL.match("SQMM")

    # RN-059 §2 (C1): general protected-asphalt / Class-A milling width note parsing
    n1 = rd.parse_protected_asphalt_note(" إﺷـــﺘﺮاط ﻓﺌـــﺔ أ ﺑﻌـــﺮض4 ﻣــﺘﺮ")
    assert n1 is not None and n1["street_class"] == "A" and n1["protected_width_m"] == 4.0
    n2 = rd.parse_protected_asphalt_note("شارع مصان بعرض 3.5 م")
    assert n2 is not None and n2["protected_width_m"] == 3.5
    assert rd.parse_protected_asphalt_note("حفر عادي 12 م") is None


def test_wo172(pdf_path: Path) -> None:
    res = rd.read_drawing(pdf_path, pages_arg="all", wo_override="262089911")
    assert res["schema"] == "horus-asbuilt-review/1"
    assert res["identity"]["work_order"] == "262089911"
    assert res["revision"] == 1
    ents = res["entities"]
    assert len(ents) >= 190, f"expected >=190 segments, got {len(ents)}"
    assert all(e["payload"].get("evidence") for e in ents), "found segment without evidence"

    s = res["network_summary"]
    assert 7874.0 <= s["total_length_m"] <= 8033.0, f"unexpected total_length_m: {s['total_length_m']}"

    nodes = s["nodes"]
    assert nodes["substations_count"] == 9, f"expected 9 substations, got {nodes['substations_count']}"
    assert nodes["cabinets_count"] == 32, f"expected 32 cabinets, got {nodes['cabinets_count']}"
    assert nodes["joints_500"] == 19, f"expected 19 joints_500, got {nodes['joints_500']}"
    assert nodes["terminations_500"] == 18, f"expected 18 terminations_500, got {nodes['terminations_500']}"
    assert nodes["sp_dots"] == 40, f"expected 40 sp_dots (info), got {nodes['sp_dots']}"

    lv = s["lv_ends_by_size"]
    assert lv["4x70"]["terminations_rn038"] == 11, f"4x70 mismatch: {lv.get('4x70')}"
    assert lv["4x185"]["runs"] == 20 and lv["4x185"]["terminations_rn038"] == 20, f"4x185 mismatch: {lv.get('4x185')}"
    assert lv["4x300"]["runs"] == 32 and lv["4x300"]["terminations_rn038"] == 62 and lv["4x300"]["unconnected_customer_ends"] == 2, f"4x300 mismatch: {lv.get('4x300')}"


def main() -> int:
    test_vendored_sha256()
    print("SHA256_OK (3/3 vendored @b638a636 files intact)")
    test_unit()
    print("UNIT_OK")
    wo172 = Path(r"D:\mi-pro\storage\uploads\wo_172\20261206_054549_7d0f2b72.pdf")
    if wo172.is_file():
        test_wo172(wo172)
        print("WO172_RN047_OK (9 subs, 32 cabinets, 70=11, 185=20, 300=62+2B, J500=19, T500=18, 7953.0m)")
    else:
        print("WO172_SKIP (PDF not present)")

    wo252 = Path(r"D:\mi-pro\storage\uploads\wo_16\20261206_054646_a55b30c5.pdf")
    if wo252.is_file():
        r252 = rd.read_drawing(wo252, pages_arg="all", wo_override="252113059")
        s252 = r252["network_summary"]
        assert abs(s252["total_length_m"] - 1531.0) <= 0.5, f"252113059N length mismatch: {s252['total_length_m']}"
        pnotes = s252.get("protected_asphalt_notes") or []
        assert len(pnotes) >= 1 and pnotes[0]["street_class"] == "A" and pnotes[0]["protected_width_m"] == 4.0, f"Class-A note missing: {pnotes}"
        print(f"WO252113059N_RN059_OK (len={s252['total_length_m']}m, Class-A width={pnotes[0]['protected_width_m']}m, linked_AS={pnotes[0]['linked_asphalt_length_m']}m)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
