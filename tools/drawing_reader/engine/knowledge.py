"""P0-8: the one place the knowledge files are read from (docs/ARCHITECTURE_AUDIT_2026.md §4 pillar 1, §6). Read-only.

Every file the engine and the app take facts from is listed here once: its data class, the contract editions it speaks for,
the decision that adopted it and its version (the hash of its content). Where it was made from is recorded in the file
itself. Nothing here writes, merges or interprets: every caller gets the parsed file, and must not change it.

Classes are the owner's (§6): the four files the §6 table names are «binding»; on 2026-12-02 the owner classed the five it
did not name (three binding, the drawing key «approved» = advisory, never binding, and the order types «raw»). What has no
class counts as «raw» (§6 rule 1). The wall: what governing code can reach must be binding (tests/test_history_wall.py).
The contract map is the owner's own decision on how contracts are priced (ADR-217), so it is «binding».

Not behind this interface: the constants written in the code (rates, widths and test-code sets in engine/rules.py, the
colour sizes in engine/network.py), and the browser's build-time imports of three of these files
(web/asbuilt/src/lib/contract.ts).
"""
from __future__ import annotations

import hashlib
import json
from dataclasses import dataclass
from functools import lru_cache
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent


@dataclass(frozen=True)
class Source:
    key: str
    file: str                  # from the project root
    data_class: str | None     # None: the owner has not classified it
    editions: tuple[str, ...]  # contract editions it speaks for; () = not tied to one
    reference: str             # the decision (or builder) that adopted it
    origin_field: str | None   # the field in which the file itself says what it was made from
    use: str = "engine"        # «cross-check»: only compared against, nothing is computed from it; «layout»: words a read expects; «proposal»: a draft to confirm; «advisory»: shown, computes nothing

    @property
    def effective_class(self) -> str:
        return self.data_class or "raw"

    @property
    def path(self) -> Path:
        return ROOT / self.file


_CROSS_CHECK = ("consultant_2021", "consultant_2026", "contractor_2021", "contractor_2021_alt", "contractor_2026")

SOURCES: dict[str, Source] = {s.key: s for s in (
    Source("prices", "data/prices/ameen_contract_prices.json", "binding", ("2021", "2026"), "ADR-013", None),
    # which price and rule edition each contract takes (engine/contracts); the older contracts are the owner's decision
    Source("contracts", "data/contracts.json", "binding", ("2021", "2026"), "ADR-217", "decided_by"),
    Source("item_rules", "data/item_rules_2021.json", "binding", ("2021", "2026"), "ADR-003", "_meta"),
    Source("material_item_map", "data/material_item_map.json", "binding", (), "ADR-008", "description"),
    Source("cancelled_items", "data/uds_cancelled_items.json", "binding", ("2026",), "ADR-125", "source"),
    # classed by the owner on 2026-12-02
    Source("material_links", "data/material_links.json", "binding", ("2021", "2026"), "ADR-062", "sources"),  # with its 80% rule
    # with a reservation: a sheet of a workbook, not an SEC document with an edition; replace it with SEC's material master
    Source("materials_catalog", "data/materials_catalog.json", "binding", (), "ADR-004", "source"),
    Source("material_groups", "data/material_group_items.json", "binding", (), "ADR-033", "description"),
    # which SEC-linked item is the equipment itself: it only proposes a draft the engineer confirms; the owner has not classed it
    Source("equipment_rules", "data/equipment_rules.json", None, ("2021", "2026"), "ADR-221", "description", "proposal"),
    Source("drawing_key", "data/drawing_key.json", "approved", (), "ADR-135", "evidence"),  # advisory: may suggest, never binds
    Source("order_types", "data/order_types.json", "raw", (), "ADR-131", "source"),  # shown only
    # the words the cloud page must still find on the master sheet; the owner has not classed it
    Source("cloud_sheet_layout", "data/cloud_sheet.json", None, (), "ADR-195", "note", "layout"),
    # the annex's own sentences, shown as warnings and notes only; the owner has not classed it
    Source("annex_rules", "data/annex_rules.json", None, ("2021", "2026"), "ADR-223", "_meta", "advisory"),
    *(Source(f"crosscheck_{name}", f"data/prices/{name}.json", None, (name.split("_")[1],), "ADR-013", None, "cross-check")
      for name in _CROSS_CHECK),
)}


@lru_cache
def read(key: str):
    """The parsed file, one shared copy per process. A key that is not listed raises KeyError."""
    return json.loads(SOURCES[key].path.read_text(encoding="utf-8"))


def version(key: str) -> str:
    """sha256 of the file's content, the same whatever line endings the checkout gave it."""
    return hashlib.sha256(SOURCES[key].path.read_bytes().replace(b"\r\n", b"\n")).hexdigest()


def describe() -> list[dict]:
    """Every source with its class, editions, reference, recorded origin and version (what an audit run would record)."""
    return [{"key": s.key, "file": s.file, "data_class": s.data_class, "effective_class": s.effective_class,
             "editions": list(s.editions), "reference": s.reference, "use": s.use,
             "recorded_origin": read(s.key).get(s.origin_field) if s.origin_field else None, "version": version(s.key)}
            for s in SOURCES.values()]
