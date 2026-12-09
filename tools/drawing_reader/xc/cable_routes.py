# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\cable_routes.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Source-bound route annotations; never post quantities or approve takeoff."""
import math
from functools import lru_cache

def key(oid,sha,page,rid):return f'cable-route:{oid}:{sha}:{page}:{rid}'
def route_graph(paths):
 key=tuple((p.get('id',str(i)),p.get('color','red'),tuple(tuple(v)for v in p['points']),p.get('voltage'),str(p.get('size') or ''))for i,p in enumerate(paths))
 graph,owners=_cached_route_graph(key)
 # Never expose cached mutable adjacency/ownership sets to a caller.
 return {k:set(v)for k,v in graph.items()},{k:set(v)for k,v in owners.items()}
@lru_cache(maxsize=256)
def _cached_route_graph(key):
 paths=[{'id':rid,'color':color,'points':points,'voltage':voltage,'size':size}for rid,color,points,voltage,size in key]
 families={p['id']:(p['voltage'],p['size'])for p in paths}
 # Split only collinear overlaps, never connect a crossing or snap nearby cables.
 edges=[(tuple(a)+(p.get('color','red'),),tuple(b)+(p.get('color','red'),),p.get('id',str(i))) for i,p in enumerate(paths) for a,b in zip(p['points'],p['points'][1:]) if a!=b]
 graph={};owners={}
 for a,b,rid in edges:
  dx,dy=b[0]-a[0],b[1]-a[1];length2=dx*dx+dy*dy
  cuts={a,b}
  for c,d,_ in edges:
   if a[2]!=c[2]:continue
   if abs(dx*(d[1]-c[1])-dy*(d[0]-c[0]))>1e-6:continue
   for q in (c,d):
    if abs(dx*(q[1]-a[1])-dy*(q[0]-a[0]))<1e-6 and 0<=((q[0]-a[0])*dx+(q[1]-a[1])*dy)<=length2:cuts.add(q)
  cuts=sorted(cuts,key=lambda q:(q[0]-a[0])*dx+(q[1]-a[1])*dy)
  for u,v in zip(cuts,cuts[1:]):
   graph.setdefault(u,set()).add(v);graph.setdefault(v,set()).add(u)
   owners.setdefault(tuple(sorted((u,v))),set()).add(rid)
 # PDF exporters can leave a sub-point gap at an otherwise isolated cable bend.
 # Join mutually unique endpoints only, with space from every neighbouring cable.
 tips=[p for p,adj in graph.items()if len(adj)==1];pairs={}
 for p in tips:
  choices=sorted((math.dist(p[:2],q[:2]),q)for q in tips if q!=p and q[2]==p[2] and math.dist(p[:2],q[:2])<=.75)
  if len(choices)==1:pairs[p]=choices[0][1]
 for p,q in list(pairs.items()):
  if p>=q or pairs.get(q)!=p:continue
  pa=next(iter(graph[p]));qa=next(iter(graph[q]));gap=math.dist(p[:2],q[:2])
  lp,lq=math.dist(p[:2],pa[:2]),math.dist(q[:2],qa[:2])
  if not lp or not lq or gap>min(lp,lq)*.2:continue
  dot=((pa[0]-p[0])*(qa[0]-q[0])+(pa[1]-p[1])*(qa[1]-q[1]))/(lp*lq)
  if dot>.8:continue
  if gap>.45:
   # Larger export gaps require an isolated near-right-angle corner. The
   # inferred intersection must stay inside the gap-sized neighbourhood of
   # both finite tips; never extend a conductor to a distant crossing.
   if abs(dot)>.15:continue
   ux,uy=(pa[0]-p[0])/lp,(pa[1]-p[1])/lp
   vx,vy=(qa[0]-q[0])/lq,(qa[1]-q[1])/lq
   den=ux*vy-uy*vx
   if abs(den)<.9:continue
   t=((q[0]-p[0])*vy-(q[1]-p[1])*vx)/den
   intersection=(p[0]+t*ux,p[1]+t*uy)
   if max(math.dist(intersection,p[:2]),math.dist(intersection,q[:2]))>gap+.01:continue
  from .asbuilt_segments import projection
  own=set(owners.get(tuple(sorted((p,pa))),set()))|set(owners.get(tuple(sorted((q,qa))),set()))
  known_families={families[rid] for rid in own if all(families[rid])}
  if len(known_families)>1:continue
  if any(rid not in own and a[2]==p[2] and min(projection(t[:2],(a[:2],b[:2]))[0] for t in (p,q))<max(.3,gap*.75) for a,b,rid in edges):continue
  if any(rid not in own and a[2]==p[2] and any(projection([p[0]+(q[0]-p[0])*t,p[1]+(q[1]-p[1])*t],(a[:2],b[:2]))[0]<.15 for t in (.25,.5,.75))for a,b,rid in edges):continue
  graph[p].add(q);graph[q].add(p);owners[tuple(sorted((p,q)))]=own
 return graph,owners
