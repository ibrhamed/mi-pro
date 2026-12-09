# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\equipment_symbols.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Find crossed equipment symbols; ordinary pipe rectangles have no diagonal X."""
import math
from .asbuilt_segments import segments

def centre(b):return ((b[0]+b[2])/2,(b[1]+b[3])/2)
def symbols(page):
 black=segments(page,lambda c:max(c)<.4)
 frames=[]
 for drawing in page.get_drawings():
  if drawing.get('color') and max(drawing['color'])<.4:
   frames.extend(list(item[1]) if item[0]=='re' else list(item[1].rect) for item in drawing['items'] if item[0] in ('re','qu'))
 # Quads retain their actual rotated boundary; the bounding box is not that boundary.
 for drawing in page.get_drawings():
  if not drawing.get('color') or max(drawing['color'])>=.4:continue
  for item in drawing['items']:
   if item[0]=='qu':
    q=item[1];ps=[list(q.ul),list(q.ur),list(q.lr),list(q.ll)];black.extend(zip(ps,ps[1:]+ps[:1]))
 diags=[(a,b) for a,b in black if 3<math.dist(a,b)<18];found=[]
 for i,(a,b) in enumerate(diags):
  for c,d in diags[i+1:]:
   mid=lambda u,v:((u[0]+v[0])/2,(u[1]+v[1])/2)
   if math.dist(mid(a,b),mid(c,d))>.25 or abs(math.dist(a,b)-math.dist(c,d))>.4:continue
   ux,uy=b[0]-a[0],b[1]-a[1];vx,vy=d[0]-c[0],d[1]-c[1]
   if abs(ux*vx+uy*vy)/(math.hypot(ux,uy)*math.hypot(vx,vy))>.15:continue
   pts=[a,b,c,d];box=[min(x[0] for x in pts),min(x[1] for x in pts),max(x[0] for x in pts),max(x[1] for x in pts)]
   corners=sorted(pts,key=lambda p:math.atan2(p[1]-centre(box)[1],p[0]-centre(box)[0]))
   closed=all(any((math.dist(u,x)<.5 and math.dist(v,y)<.5) or (math.dist(u,y)<.5 and math.dist(v,x)<.5) for x,y in black) for u,v in zip(corners,corners[1:]+corners[:1]))
   if not closed and not any(max(abs(x-y) for x,y in zip(frame,box))<.5 and all(min(math.dist(p,q) for q in ((frame[0],frame[1]),(frame[0],frame[3]),(frame[2],frame[1]),(frame[2],frame[3])))<.5 for p in pts) for frame in frames):continue
   if not any(math.dist(centre(z),centre(box))<1 for z in found):found.append(box)
 return found
def nearest(boxes,label_box):
 if not boxes:return None
 b=min(boxes,key=lambda b:math.dist(centre(b),centre(label_box)))
 return b if math.dist(centre(b),centre(label_box))<=25 else None
