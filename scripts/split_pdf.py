#!/usr/bin/env python3
"""
MI PRO — Multi-Page PDF Auto-Classifier & Logical Splitter (Stage 7 — Spec §6)
Uses PyMuPDF (fitz) to inspect each page of a bundled PDF and group contiguous pages into
logical SEC package sections: sketch, permit, lab_cert, form155, material_list, other.
Outputs UTF-8 JSON on stdout.
"""
import json
import re
import sys

try:
    import pymupdf as fitz
except Exception:
    try:
        import fitz  # PyMuPDF fallback
    except Exception as e:
        print(json.dumps({"ok": False, "error": f"PyMuPDF unavailable: {e}", "page_count": 0, "sections": []}))
        sys.exit(0)

LABELS = {
    "sketch": "كروكي / أزبلت",
    "permit": "تصريح حفر (بلدي)",
    "lab_cert": "شهادة مختبر / دك",
    "form155": "نموذج 155 / تسليم",
    "material_list": "كشف مواد / SAP / UDS",
    "other": "مستند مرفق",
}


def classify_page(text: str) -> str:
    low = text.lower()
    if re.search(r"3070[1-5]\d{4}", text) or any(k in low for k in ["proctor", "marshall", "مختبر", "دك التربة", "اختبار دك"]):
        return "lab_cert"
    if any(k in low for k in ["بلدي", "تصريح حفر", "أمانة", "رخصة حفر", "balady", "excavation permit"]):
        return "permit"
    if any(k in low for k in ["ysms0h9", "material_code", "mat group", "صرفية", "مستودع", "مقايسة uds", "المواد المصروفة"]):
        return "material_list"
    if any(k in low for k in ["نموذج 155", "إجراء 155", "انتهاء المقاول", "site inspection card", "sec 26", "sec-08"]):
        return "form155"
    if re.search(r"\b\d+(?:\.\d+)?\s*(?:as|ng|cp|conc)\b", low) or re.search(r"\b\d+x\d+p\b", low) or any(k in low for k in ["as-built", "asbuilt", "كروكي", "أزبلت", "feeder", "substation", "sp-"]):
        return "sketch"
    return "other"


def main() -> None:
    if len(sys.argv) < 2:
        print(json.dumps({"ok": False, "error": "Missing PDF path", "page_count": 0, "sections": []}))
        return
    pdf_path = sys.argv[1]
    try:
        doc = fitz.open(pdf_path)
    except Exception as e:
        print(json.dumps({"ok": False, "error": str(e), "page_count": 0, "sections": []}))
        return

    page_count = len(doc)
    sections = []
    for idx in range(page_count):
        txt = doc[idx].get_text("text") or ""
        sec_type = classify_page(txt)
        pno = idx + 1
        if sections and sections[-1]["type"] == sec_type:
            sections[-1]["to_page"] = pno
        else:
            sections.append({
                "type": sec_type,
                "label": LABELS.get(sec_type, "مستند"),
                "from_page": pno,
                "to_page": pno,
            })
    doc.close()

    for s in sections:
        s["pages"] = f"{s['from_page']}" if s["from_page"] == s["to_page"] else f"{s['from_page']}-{s['to_page']}"

    summary_parts = [f"ص{s['pages']} {s['label']}" for s in sections[:6]]
    if len(sections) > 6:
        summary_parts.append(f"+{len(sections) - 6} أقسام")

    print(json.dumps({
        "ok": True,
        "page_count": page_count,
        "sections": sections,
        "page_range_summary": " · ".join(summary_parts),
    }, ensure_ascii=False))


if __name__ == "__main__":
    main()
