# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\terminal_frames.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Named closed terminal symbols. Presence and wiring only, never installation."""
import math, re
from .pmt_symbols import distance
from .drawing_layout import contains_box
from .asbuilt_segments import projection

def inside(point,polygon):
    x,y=point;hit=False
    for a,b in zip(polygon,polygon[1:]+polygon[:1]):
        if (a[1]>y)!=(b[1]>y) and x<(b[0]-a[0])*(y-a[1])/(b[1]-a[1])+a[0]:hit=not hit
    return hit
def detect(page,zones,cables):
    labels=[w for w in page.get_text('words') if re.fullmatch(r'S[-/](?:NEW|\d+)',str(w[4]),re.I) and not contains_box(w[:4],zones)]
    if not labels:return []
    candidates=[]
    for d in page.get_drawings():
        if not d.get('color') or max(d['color'])>=.3:continue
        for it in d['items']:
            if it[0]=='qu':
                q=it[1];ps=[list(q.ul),list(q.ur),list(q.lr),list(q.ll)];box=list(q.rect)
            elif it[0]=='re':
                box=list(it[1]);x,y,z,t=box;ps=[[x,y],[z,y],[z,t],[x,t]]
            else:continue
            lengths=[math.dist(a,b)for a,b in zip(ps,ps[1:]+ps[:1])]
            if min(lengths)<2 or max(lengths)>12 or max(lengths)/min(lengths)>1.7 or contains_box(box,zones):continue
            contact=lambda p:inside(p,ps)or min(projection(p,(a,b))[0]for a,b in zip(ps,ps[1:]+ps[:1]))<.5
            if not any(contact(p)for a,b,color in cables for p in(a,b)):continue
            near=sorted((distance(box,w[:4]),i)for i,w in enumerate(labels))
            if near[0][0]>10 or len(near)>1 and near[1][0]-near[0][0]<2:continue
            candidates.append((near[0][1],box,ps))
    out=[]
    for i,b,ps in candidates:
        if sum(1 for j,_,_ in candidates if j==i)!=1:continue
        out.append({'type':'station','name':str(labels[i][4]),'bbox':b,'symbol_boxes':[b],
            'symbol_count':1,'type_confirmed':True,'recognition_basis':'explicit_station_label_closed_frame_and_terminal_contact'})
    return out
