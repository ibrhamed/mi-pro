#!/usr/bin/env python3
"""
MI PRO — Multi-Page PDF page-range label (Stage 7 — Spec §6), read before the OCR of an upload.

Batch 30: a thin user of scripts/page_kinds.py (the one set of page rules — the owner's sorter port, ADR-047): the pages
are sorted from their text layer only (a scanned page has none here; the bundle is sorted again after its OCR by
IntakeService::splitBundle). Output keys unchanged: ok, page_count, sections [{type, label, from_page, to_page, pages}],
page_range_summary. UTF-8 JSON on stdout.
"""
import json
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))  # -I drops the script folder from sys.path

try:
    import page_kinds
except Exception as e:
    print(json.dumps({"ok": False, "error": f"page_kinds unavailable: {e}", "page_count": 0, "sections": []}))
    sys.exit(0)


def main() -> None:
    if len(sys.argv) < 2:
        print(json.dumps({"ok": False, "error": "Missing PDF path", "page_count": 0, "sections": []}))
        return
    try:
        with page_kinds.fitz.open(sys.argv[1]) as doc:
            res = page_kinds.classify_pdf(doc, None)
    except Exception as e:
        print(json.dumps({"ok": False, "error": str(e), "page_count": 0, "sections": []}))
        return
    sections = [{"type": s["doc_type"], "kind": s["kind"], "label": s["label"], "from_page": s["from_page"],
                 "to_page": s["to_page"], "pages": s["pages"]} for s in res["sections"]]
    print(json.dumps({"ok": True, "page_count": res["page_count"], "sections": sections,
                      "page_range_summary": res["page_range_summary"]}, ensure_ascii=False))


if __name__ == "__main__":
    main()
