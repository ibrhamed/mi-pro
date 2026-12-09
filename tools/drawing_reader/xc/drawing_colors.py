# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\drawing_colors.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Vector color is a source attribute, never a universal voltage/size rule."""
import json, math
from pathlib import Path
from . import data_path

def palette():
    return json.loads(data_path("cable_palette.json").read_text(encoding="utf8"))
def source_rules(sha):
    path=data_path("drawing_symbol_rules.json")
    source=json.loads(path.read_text(encoding="utf8")).get(sha,{}) if path.exists() else {}
    return {**source,"colors":{**palette()["colors"],**source.get("colors",{})}}
def cable_color(color):
    if not color or len(color)<3:return None
    r,g,b=color[:3]
    if r>.65 and g<.35 and b<.35:return 'red'
    if b>.65 and r<.35 and g<.35:return 'blue'
    if r>.65 and b>.65 and g<.35:return 'magenta'
    return None
def identified_services(page,sha,*,zones=None):
    from .black_conductors import identified
    black=source_rules(sha).get('colors',{}).get('black',{})
    # Geometry recognition needs an explicit owner-provided palette classification.
    allowed=(black.get('voltage')=='LV' and str(black.get('size'))=='70'
             and str(black.get('basis','')).startswith('owner_'))
    return identified(page,allow_capped=allowed,zones=zones)
def edges(page,sha=None,*,zones=None):
    from .drawing_layout import regions,inside
    excluded=regions(page) if zones is None else zones
    out=[]
    from .black_conductors import identified
    rules={**identified_services(page,sha,zones=excluded),**source_rules(sha).get("drawing_overrides",{})}
    for index,drawing in enumerate(page.get_drawings()):
        override=rules.get(str(index))
        color=override["color"] if override else cable_color(drawing.get("color"))
        if not color:continue
        for item in drawing['items']:
            if item[0]!='l':continue
            a,b=item[1:3]
            if override and any(((math.dist(a,u)<.02 and math.dist(b,v)<.02) or (math.dist(a,v)<.02 and math.dist(b,u)<.02)) for u,v in override.get('excluded_edges',[])):continue
            if a!=b and not any(inside(a,z['bbox']) and inside(b,z['bbox']) for z in excluded):out.append((list(a),list(b),color))
    return out
