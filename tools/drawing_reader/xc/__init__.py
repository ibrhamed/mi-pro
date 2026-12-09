# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\__init__.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Pruned, DB-free copies of the source drawing-reader modules (asbuilt.extract and what it calls), for the PyMuPDF helper.
Each module keeps only the definitions reachable from asbuilt.extract, with the source text unchanged except: imports nothing
kept uses are dropped, and data files are read through data_path (Laravel passes their paths; the private ones are copied by
horus:import-source-rules). Built by a script from the source tree; do not edit by hand, except the HORUS parts:
confirmed_lengths (the source keeps an owner decision in code, so the copy reads it from the private
confirmed_lengths.json) and scan_reader (extra readings of scanned sketches, hooked into asbuilt.extract).
"""
from pathlib import Path

DATA = {'windows_ocr.ps1': str(Path(__file__).resolve().parent.parent / 'windows_ocr.ps1')}


def data_path(name):
    """The configured file, or a path that does not exist (the source treats a missing optional file as empty)."""
    return Path(DATA[name]) if DATA.get(name) else Path(__file__).with_name('missing-' + name)


def private_constant(name):
    """Template fingerprints the source keeps in code (official_2026_inputs.TEMPLATE_SHA, native_technical_headers' seal and
    logo shas), read from the private template_fingerprints.json that horus:import-source-rules derives."""
    import json
    path = data_path('template_fingerprints.json')
    if not path.is_file(): raise ValueError('بصمات القالب غير متاحة؛ استوردها بالأمر horus:import-source-rules')
    return json.loads(path.read_text(encoding='utf-8'))[name]
