# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\black_conductors.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Recognize labelled black service conductors, excluding buildings and title frames."""
import math, re
from collections import defaultdict
from .asbuilt_segments import projection
from .drawing_layout import regions, contains_box

def endpoint_label_distance(center,free,neighbor,limit):
 length=math.dist(free,neighbor)
 if length<.3:return None
 dx,dy=(free[0]-neighbor[0])/length,(free[1]-neighbor[1])/length
 vx,vy=center[0]-free[0],center[1]-free[1]
 forward=vx*dx+vy*dy;side=abs(vx*dy-vy*dx)
 if 0<forward<=limit and side<=min(2,limit/3):return math.hypot(forward,side)
 return None
def terminal_cap(ee,free,neighbor):
    """Short perpendicular end stroke on an already unique equipment-connected chain."""
    length=math.dist(free,neighbor)
    if not .3<=length<=1.5 or len(ee)<3:return False
    prior=[a if b==neighbor else b for a,b in ee if neighbor in (a,b) and free not in (a,b)]
    if len(prior)!=1:return False
    p=prior[0];leg=math.dist(p,neighbor)
    if leg<5:return False
    dot=sum((free[i]-neighbor[i])*(p[i]-neighbor[i]) for i in (0,1))
    return abs(dot)/(length*leg)<.12
def centered_cap(free,neighbor,strokes,*,max_size=4):
    """Full T stroke centered on a proven open conductor endpoint, not a crossing."""
    length=math.dist(free,neighbor)
    if length<5:return None
    result=[]
    for a,b in strokes:
        size=math.dist(a,b)
        if not .6<=size<=max_size:continue
        center=[(a[i]+b[i])/2 for i in (0,1)]
        if math.dist(center,free)>.12+1e-7:continue
        dot=abs(sum((free[i]-neighbor[i])*(b[i]-a[i]) for i in (0,1)))/(length*size)
        if dot>.12:continue
        key=tuple(sorted((tuple(a),tuple(b))))
        if key not in [k for k,_ in result]:result.append((key,[list(a),list(b)]))
    return result[0][1] if len(result)==1 else None
def strip_overdrawn_cap(edges,*,max_size=4):
    """CAD can draw half a T then overdraw the full centered stroke.
    Keep the conductor path and separate only this exact terminal cap pattern.
    """
    if len(edges)<3:return edges,None
    a,joint=edges[-3];j,half=edges[-2];h,end=edges[-1]
    if joint!=j or half!=h:return edges,None
    cap=centered_cap(joint,a,[(half,end)],max_size=max_size)
    if not cap or projection(joint,(half,end))[0]>.05:return edges,None
    if projection(half,(joint,end))[0]<.05:return edges,None
    return edges[:-2],cap
def split_capped_services(drawings,at_symbol,zones):
 """Exactly joined PDF chunks: one equipment-connected open chain + a capped tail.
 No gap snapping, building continuation, branch selection or inferred installation.
 Caller must opt in with a source-authorized black service classification.
 """
 chunks=[]
 for index,d in enumerate(drawings):
  if not d.get('color') or max(d['color'])>=.2 or not 2<=len(d['items'])<=30 or any(t[0]!='l' for t in d['items']) or contains_box(list(d['rect']),zones):continue
  original=[(tuple(round(v,2)for v in t[1]),tuple(round(v,2)for v in t[2]))for t in d['items']]
  ee,cap=strip_overdrawn_cap(original,max_size=6)
  if cap:
   # A wider full T is allowed only with its redundant half stroke and the
   # perpendicular final conductor leg longer than the full cap.
   leg=math.dist(*ee[-1])
   if math.dist(*cap)>.8*leg:continue
  graph=defaultdict(set)
  for a,b in ee:graph[a].add(b);graph[b].add(a)
  ends=[p for p,n in graph.items()if len(n)==1]
  if len(ends)!=2 or any(len(n)>2 for n in graph.values()):continue
  reached=set();todo=[ends[0]]
  while todo:
   p=todo.pop()
   if p in reached:continue
   reached.add(p);todo.extend(graph[p]-reached)
  if len(reached)!=len(graph):continue
  chunks.append({'index':index,'edges':ee,'original':original,'ends':ends,'cap':cap})
 pairs=[]
 for tail in chunks:
  if not tail['cap'] or any(at_symbol(p)for p in tail['ends']):continue
  tip=tail['edges'][-1][1]
  if tip not in tail['ends']:continue
  join=next(p for p in tail['ends']if p!=tip)
  seeds=[s for s in chunks if not s['cap'] and s['index']!=tail['index'] and join in s['ends']
         and not at_symbol(join) and sum(at_symbol(p)for p in s['ends'])==1]
  if len(seeds)!=1:continue
  seed=seeds[0]
  # The common endpoint must have exactly two incident conductor strokes
  # across the entire page, so a fork or a building junction cannot be chosen.
  incident=[]
  for index,d in enumerate(drawings):
   if not d.get('color')or max(d['color'])>=.2:continue
   for t in d['items']:
    if t[0]!='l':continue
    edge=tuple(tuple(round(v,2)for v in p)for p in t[1:3])
    if projection(join,edge)[0]<.01 and math.dist(*edge)>.05:incident.append(index)
  if sorted(incident)!=sorted([seed['index'],tail['index']]):continue
  pairs.append((seed,tail,tip))
 out={}
 counts=defaultdict(int)
 for seed,tail,tip in pairs:
  counts[seed['index']]+=1;counts[tail['index']]+=1
 for seed,tail,tip in pairs:
  if any(counts[x['index']]!=1 for x in(seed,tail)):continue
  parts=[seed['index'],tail['index']]
  common={'color':'black','voltage':'LV','size':'70','authority':'proposal_only',
          'basis':'source_palette_and_exact_split_open_chain_to_centred_T_cap','source_parts':parts}
  out[str(seed['index'])]=dict(common)
  cap=tail['cap'];excluded=[e for e in tail['original']if projection(e[0],cap)[0]<.05 and projection(e[1],cap)[0]<.05]
  out[str(tail['index'])]={**common,'terminal_point':list(tip),'terminal_cap':cap,'excluded_edges':[[list(a),list(b)]for a,b in excluded]}
 return out
def measured_boundary_tails(candidates,drawings,black,at_symbol,words):
 from .asbuilt import PATTERN
 labels=[w for w in words if PATTERN.fullmatch(str(w[4]).strip()) and '+' not in str(w[4])]
 found={}
 for index,edges,free,neighbor in candidates:
  if len(edges)!=2 or drawings[index].get('closePath') or drawings[index].get('fill') is not None:continue
  if any(abs(a[0]-b[0])>.02 and abs(a[1]-b[1])>.02 for a,b in edges):continue
  if any(math.dist(a,b)<1 for a,b in edges):continue
  shared=set(edges[0])&set(edges[1])
  if len(shared)!=1:continue
  bend=next(iter(shared));tips=[p for edge in edges for p in edge if p!=bend]
  if len(tips)!=2 or sum(bool(at_symbol(p)) for p in tips)!=1 or at_symbol(free):continue
  first=next(p for p in tips if at_symbol(p));lastleg=(neighbor,free);length=math.dist(*lastleg)
  if abs(sum((tips[0][i]-bend[i])*(tips[1][i]-bend[i]) for i in (0,1)))/(math.dist(tips[0],bend)*math.dist(tips[1],bend))>.05:continue
  # Every leg needs its own finite source measurement glyph span; proximity alone is insufficient.
  matched=[]
  for a,b in edges:
   ll=math.dist(a,b);u=[(b[i]-a[i])/ll for i in (0,1)];hits=[]
   for w in labels:
    corners=[(w[0],w[1]),(w[0],w[3]),(w[2],w[1]),(w[2],w[3])]
    ts=[sum((p[i]-a[i])*u[i] for i in (0,1)) for p in corners];span=max(ts)-min(ts)
    if span<=0 or min(ll,max(ts))-max(0,min(ts))<.6*span:continue
    ns=[(p[0]-a[0])*-u[1]+(p[1]-a[1])*u[0] for p in corners]
    if min(ns)<=0<=max(ns) or min(abs(n) for n in ns)>4:continue
    hits.append(w)
   if len(hits)!=1:break
   matched.append(hits[0])
  if len(matched)!=2 or tuple(matched[0][:4])==tuple(matched[1][:4]):continue
  boundaries={}
  for a,b in black:
   ll=math.dist(a,b)
   if ll<8 or projection(free,(a,b))[0]>.05 or min(math.dist(free,a),math.dist(free,b))<.5:continue
   if abs(sum((free[i]-neighbor[i])*(b[i]-a[i]) for i in (0,1)))/(length*ll)>.05:continue
   # The long boundary must join another perpendicular parcel stroke at an actual endpoint.
   if not any(min(math.dist(p,q) for p in (a,b) for q in (v,w))<.05 and math.dist(v,w)>6 and abs((b[0]-a[0])*(w[1]-v[1])-(b[1]-a[1])*(w[0]-v[0]))/(ll*math.dist(v,w))>.9 for v,w in black):continue
   boundaries[tuple(sorted((tuple(a),tuple(b))))]=[list(a),list(b)]
  if len(boundaries)!=1:continue
  coloured_contact=False
  for d in drawings:
   if not d.get('color') or max(d['color'])<.4:continue
   for item in d['items']:
    if item[0]=='l' and projection(free,(item[1],item[2]))[0]<.15:coloured_contact=True
  if coloured_contact:continue
  found[str(index)]={'color':'black','voltage':'LV','size':'70','authority':'proposal_only','basis':'source_palette_and_two_measured_legs_from_equipment_to_parcel_boundary','boundary_terminal_point':list(free),'boundary':next(iter(boundaries.values())),'equipment_point':list(first),'measurement_labels':[{'text':w[4],'bbox':list(w[:4])} for w in matched]}
 return found
def joined_boundary_services(drawings,at_symbol,black,words,zones):
 """Exact native CAD chunks, measured legs and a unique parcel boundary.
 Caller requires the source-owner black LV70 classification. No gap snapping,
 installation decision, physical trench count or measured quantity is inferred.
 """
 def edges(d):return [(tuple(round(v,2)for v in it[1]),tuple(round(v,2)for v in it[2]))for it in d['items']if it[0]=='l']
 pairs=[]
 for si,seed in enumerate(drawings):
  if not seed.get('color')or max(seed['color'])>=.2 or len(seed['items'])!=1 or seed['items'][0][0]!='l' or seed.get('fill')is not None or seed.get('closePath') or contains_box(list(seed['rect']),zones):continue
  a,b=edges(seed)[0]
  if not .5<math.dist(a,b)<12 or sum(bool(at_symbol(p))for p in(a,b))!=1:continue
  join=b if at_symbol(a)else a;equipment=a if at_symbol(a)else b
  incident=[(i,e)for i,d in enumerate(drawings)if d.get('color')and max(d['color'])<.2 for e in edges(d)if projection(join,e)[0]<.01 and math.dist(*e)>.05]
  if len(incident)!=2:continue
  ids={i for i,e in incident if i!=si}
  if len(ids)!=1:continue
  ti=next(iter(ids));tail=drawings[ti]
  if len(tail['items'])!=2 or any(it[0]!='l'for it in tail['items'])or contains_box(list(tail['rect']),zones):continue
  if abs(float(seed.get('width')or 0)-float(tail.get('width')or 0))>.02:continue
  if str(seed.get('dashes','')).replace(' ','') not in ('','[]0') or str(tail.get('dashes','')).replace(' ','')not in('','[]0'):continue
  te=edges(tail);graph=defaultdict(set)
  for x,y in te:graph[x].add(y);graph[y].add(x)
  ends=[point for point,neighbors in graph.items()if len(neighbors)==1]
  if len(ends)!=2 or join not in ends or any(at_symbol(point)for point in ends):continue
  free=next(point for point in ends if point!=join);neighbor=next(iter(graph[free]))
  proof=measured_boundary_tails([(ti,te,free,neighbor)],drawings,black,lambda point:at_symbol(point)or point==join,words)
  if str(ti)not in proof:continue
  spec={**proof[str(ti)],'basis':'source_palette_and_exact_joined_measured_service_to_parcel_boundary','equipment_point':list(equipment),'join':list(join),'source_parts':[si,ti],'read_only':True}
  pairs.append((si,ti,spec))
 claims=defaultdict(int)
 for si,ti,spec in pairs:claims[si]+=1;claims[ti]+=1
 out={}
 for si,ti,spec in pairs:
  if claims[si]==claims[ti]==1:out[str(si)]=dict(spec);out[str(ti)]=dict(spec)
 return out
def identified(page, allow_capped=False, *, zones=None):
 labels=[w for w in page.get_text('words')if re.fullmatch(r'70(?:ml|mm2|mm²)',str(w[4]),re.I)]
 if not labels and not allow_capped:return {}
 drawings=page.get_drawings();zones=regions(page) if zones is None else zones;black=[];frames=[]
 for d in drawings:
  if not d.get('color')or max(d['color'])>=.2:continue
  for t in d['items']:
   if t[0]=='l':black.append((list(t[1]),list(t[2])))
   elif t[0]in('re','qu'):
    q=t[1];b=list(q.rect)if t[0]=='qu'else list(q)
    ps=[list(q.ul),list(q.ur),list(q.lr),list(q.ll)]if t[0]=='qu'else[[b[0],b[1]],[b[2],b[1]],[b[2],b[3]],[b[0],b[3]]]
    if .3<min(b[2]-b[0],b[3]-b[1])and max(b[2]-b[0],b[3]-b[1])<18 and not contains_box(b,zones):frames.append((b,ps))
 frames=[b for b,ps in frames if any(any((math.dist(a,ps[i])<.2 and math.dist(z,ps[i+2])<.2)or(math.dist(z,ps[i])<.2 and math.dist(a,ps[i+2])<.2)for i in(0,1))for a,z in black)]
 def at_symbol(p):return any(b[0]-.15<=p[0]<=b[2]+.15 and b[1]-.15<=p[1]<=b[3]+.15 for b in frames)
 candidates=[]
 for i,d in enumerate(drawings):
  if not d.get('color')or max(d['color'])>=.2 or not 2<=len(d['items'])<=30 or any(t[0]!='l'for t in d['items'])or contains_box(list(d['rect']),zones):continue
  ee=[(tuple(round(v,2)for v in t[1]),tuple(round(v,2)for v in t[2]))for t in d['items']]
  ee,overdrawn=strip_overdrawn_cap(ee)
  graph=defaultdict(set)
  for a,b in ee:graph[a].add(b);graph[b].add(a)
  ends=[p for p,neighbors in graph.items()if len(neighbors)==1]
  if len(ends)!=2 or any(len(v)>2 for v in graph.values())or sum(at_symbol(p)for p in ends)!=1:continue
  reached=set();todo=[ends[0]]
  while todo:
   p=todo.pop()
   if p in reached:continue
   reached.add(p);todo.extend(graph[p]-reached)
  if len(reached)!=len(graph):continue
  free=next(p for p in ends if not at_symbol(p))
  candidates.append((i,ee,free,next(iter(graph[free]))))
 found=split_capped_services(drawings,at_symbol,zones) if allow_capped else {}
 if allow_capped:
  for i,ee,free,neighbor in candidates:
   full=centered_cap(free,neighbor,black)
   original=[(tuple(round(v,2)for v in t[1]),tuple(round(v,2)for v in t[2]))for t in drawings[i]['items']]
   _,overdrawn=strip_overdrawn_cap(original)
   if full or overdrawn:
    cap=overdrawn or full
    excluded=[e for e in original if projection(e[0],cap)[0]<.05 and projection(e[1],cap)[0]<.05]
    found[str(i)]={'color':'black','voltage':'LV','size':'70','basis':'source_palette_and_equipment_connected_open_chain_with_centred_T_cap','authority':'proposal_only','terminal_point':list(free),'terminal_cap':cap,'excluded_edges':[[list(a),list(b)]for a,b in excluded]}
   elif terminal_cap(ee,free,neighbor):
    found[str(i)]={'color':'black','voltage':'LV','size':'70','basis':'source_palette_and_equipment_connected_open_chain_with_terminal_cap','authority':'proposal_only','terminal_point':list(neighbor),'terminal_cap':[list(free),list(neighbor)],'excluded_edges':[[list(free),list(neighbor)]]}
 for w in labels:
  if not re.fullmatch(r'70(?:ml|mm2|mm²)',str(w[4]),re.I)or contains_box(list(w[:4]),zones):continue
  center=[(w[0]+w[2])/2,(w[1]+w[3])/2];limit=max(3,min(9,min(w[2]-w[0],w[3]-w[1])*2))
  scores=sorted((min(projection(center,e)[0]for e in ee),i)for i,ee,free,neighbor in candidates)
  # Service size text can sit just beyond the free endpoint, inside a plot.
  # Require forward alignment with that endpoint and a unique equipment-connected
  # open conductor; nearby building outlines are never promoted to conductors.
  extension=[]
  for i,ee,free,neighbor in candidates:
   distance=endpoint_label_distance(center,free,neighbor,limit)
   if distance is not None:extension.append((distance,i))
  extension.sort()
  extended=bool(extension and (len(extension)==1 or extension[1][0]-extension[0][0]>.3))
  if extended:scores=extension
  if not scores or scores[0][0]>limit or len(scores)>1 and scores[1][0]-scores[0][0]<.2:continue
  # An ineligible closer black line is a conflict, not permission to claim a farther conductor.
  if not extended and min((projection(center,e)[0]for e in black if e[0]!=e[1]),default=float("inf"))+.3<scores[0][0]:continue
  selected=scores[0][1]
  previous=found.get(str(selected),{})
  # Explicit 70mm2 text authorizes classification without a source color rule,
  # but must retain the same structural cap evidence and exclude its strokes.
  if not previous.get('terminal_point'):
   _,ee,free,neighbor=next(x for x in candidates if x[0]==selected)
   original=[(tuple(round(v,2)for v in t[1]),tuple(round(v,2)for v in t[2]))for t in drawings[selected]['items']]
   _,overdrawn=strip_overdrawn_cap(original)
   cap=overdrawn or centered_cap(free,neighbor,black)
   if cap:
    excluded=[e for e in original if projection(e[0],cap)[0]<.05 and projection(e[1],cap)[0]<.05]
    previous={'authority':'proposal_only','terminal_point':list(free),'terminal_cap':cap,'excluded_edges':[[list(a),list(b)]for a,b in excluded]}
  found[str(selected)]={**previous,'color':'black','voltage':'LV','size':'70','basis':'explicit_70_label_and_open_conductor_at_equipment_symbol','label':w[4],'label_bbox':list(w[:4])}
 if allow_capped:
  additional=joined_boundary_services(drawings,at_symbol,black,page.get_text('words'),zones)
  for index,spec in additional.items():
   if all(str(part)not in found for part in spec['source_parts']):
    for part in spec['source_parts']:found[str(part)]=dict(spec)
 return found
