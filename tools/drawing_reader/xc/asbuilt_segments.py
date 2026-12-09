# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\asbuilt_segments.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Source-bound as-built candidates. No live database, approval or certificate writes."""
import math, re, json, hashlib, heapq
from decimal import Decimal
from . import horus_marks as marks

WIDTH=re.compile(r'^\s*(\d+(?:\.\d+)?)\s*[xX×]\s*(\d+(?:\.\d+)?)\s*[mM]?\s*$')
def distance(a,b):return math.hypot(a[0]-b[0],a[1]-b[1])
def centre(box):return [(box[0]+box[2])/2,(box[1]+box[3])/2]
def source_id(sha,page,kind,box,text):
 return hashlib.sha256(json.dumps([sha,page,kind,[round(v,2) for v in box],text],ensure_ascii=False).encode()).hexdigest()[:20]
def segments(page,color):
 out=[]
 for p in page.get_drawings():
  c=p.get('color')
  if not c or not color(c):continue
  for item in p['items']:
   if item[0]=='l':
    a,b=list(item[1]),list(item[2])
    if distance(a,b)>0.15:out.append((a,b))
 return out
def projection(point,edge):
 a,b=edge;dx,dy=b[0]-a[0],b[1]-a[1];l2=dx*dx+dy*dy
 t=max(0,min(1,((point[0]-a[0])*dx+(point[1]-a[1])*dy)/l2))
 q=[a[0]+t*dx,a[1]+t*dy]
 return distance(point,q),q,t
def graph(edges):
 nodes=[];adj={}
 def node(p):
  for i,q in enumerate(nodes):
   if distance(p,q)<1.25:return i
  nodes.append(p);return len(nodes)-1
 for a,b in edges:
  i,j=node(a),node(b)
  adj.setdefault(i,[]).append((j,distance(a,b)));adj.setdefault(j,[]).append((i,distance(a,b)))
 return nodes,adj
def path_between(edges,a,b,edge_pair=None):
 # Split physical vector edges at projected leader ends, so bends remain connected.
 da,ia,pa=min((projection(a,e)[0],i,projection(a,e)[1]) for i,e in enumerate(edges))
 db,ib,pb=min((projection(b,e)[0],i,projection(b,e)[1]) for i,e in enumerate(edges))
 if edge_pair is not None:
  ia,ib=edge_pair;da,pa,_=projection(a,edges[ia]);db,pb,_=projection(b,edges[ib])
 if max(da,db)>16:return None
 split=[]
 for i,(u,v) in enumerate(edges):
  ps=[u,v]+([pa] if i==ia else [])+([pb] if i==ib else [])
  ps.sort(key=lambda x:distance(u,x))
  split.extend((x,y) for x,y in zip(ps,ps[1:]) if distance(x,y)>.05)
 nodes,adj=graph(split)
 start=min(range(len(nodes)),key=lambda i:distance(nodes[i],pa));end=min(range(len(nodes)),key=lambda i:distance(nodes[i],pb))
 queue=[(0,start,[])];seen=set()
 while queue:
  cost,i,route=heapq.heappop(queue)
  if i in seen:continue
  seen.add(i);route=route+[i]
  if i==end:return {'edges':[(nodes[x],nodes[y]) for x,y in zip(route,route[1:])],'points':[nodes[x] for x in route],'leader_snap_distances':[da,db]}
  for j,w in adj.get(i,[]):heapq.heappush(queue,(cost+w,j,route))
 return None
def leaders(box,black):
 cx,cy=centre(box);candidates={}
 def outside(p):return not(box[0]<=p[0]<=box[2] and box[1]<=p[1]<=box[3])
 for a,b in black:
  if distance(a,b)<7:continue
  for p,q in [(a,b),(b,a)]:
   near=math.hypot(max(box[0]-p[0],0,p[0]-box[2]),max(box[1]-p[1],0,p[1]-box[3]))
   if near<=max(7,min(16,(box[3]-box[1])*2)) and outside(q):
    key=(round(p[0]),round(p[1]));candidates.setdefault(key,[]).append((p,q))
 groups=[v for v in candidates.values() if len(v)==2 and distance(v[0][1],v[1][1])>5]
 def gap(g):
  p=g[0][0];return math.hypot(max(box[0]-p[0],0,p[0]-box[2]),max(box[1]-p[1],0,p[1]-box[3]))
 tight=[g for g in groups if gap(g)<=7]
 if tight:groups=tight
 elif groups:
  groups.sort(key=gap)
  if len(groups)>1 and abs(gap(groups[1])-gap(groups[0]))<=1:return None
  groups=groups[:1]
 if len(groups)!=1:return None
 return [groups[0][0][1],groups[0][1][1]]
def enhanced(page,old,sha,pi,word_data=None):
 from . import asbuilt
 red=segments(page,lambda c:c[0]>.85 and c[1]<.2 and c[2]<.2)
 black=segments(page,lambda c:max(c)<.15)
 lines=asbuilt.geometry(page,sha)
 words=word_data if word_data is not None else page.get_text('words')
 placed=[{'text':str(w[4]),'x':w[0],'y':w[1],'width':w[2]-w[0],'height':w[3]-w[1]} for w in words]
 joined=[]
 for line in marks._lines(marks._placed(placed)):joined.extend(marks._join_line(line))
 joined=marks._dedupe_placed(joined)
 # Retain ambiguous raw decimals rather than silently using the shadow heuristic.
 rows=[dict(x) for x in old]
 for w in joined:
  box=[w['x'],w['y'],w['x']+w['width'],w['y']+w['height']]
  match=asbuilt.PATTERN.fullmatch(w['text'])
  pipe=asbuilt.PIPE.fullmatch(w['text'])
  if not match and not pipe:continue
  kind='segment' if match else 'pipe'
  def same(r):
   if r['kind']!=kind:return False
   a=r['bbox'];inter=max(0,min(a[2],box[2])-max(a[0],box[0]))*max(0,min(a[3],box[3])-max(a[1],box[1]))
   return inter/max(1,min((a[2]-a[0])*(a[3]-a[1]),(box[2]-box[0])*(box[3]-box[1])))>.3
  if any(same(r) for r in rows):continue
  r={'page':pi,'bbox':box,'raw_text':w['text'],'kind':kind,'length':(match or pipe).group(1),'surface':match.group(2) if match else None,'cable_count':None,'voltage':None,'milling_extra':None,'tile_type':None,'curb_crossings':None,'state':'pending','method':'horus_spatial_token_assembly','proposal':None}
  if pipe:r['proposal']={'pipe_count':int(pipe.group(2)),'pipe_total':str(Decimal(pipe.group(1))*int(pipe.group(2)))}
  rows.append(r)
 spans=[s for b in page.get_text('dict')['blocks'] for l in b.get('lines',[]) for s in l.get('spans',[]) if s.get('color')==16711680]
 for s in spans:
  m=WIDTH.fullmatch(s['text'])
  if not m:continue
  box=list(s['bbox'])
  rows.append({'page':pi,'bbox':box,'raw_text':s['text'].strip(),'kind':'milling_zone','length':m.group(1),'method':'red_length_times_width','state':'pending','proposal':{'route_length':m.group(1),'written_width':m.group(2),'semantics':None,'linked_segment_ids':[],'warnings':['العرض المكتوب لا يثبت أنه إضافي أو شامل الحفرية؛ يلزم مرجع التنفيذ']}})
 # Preserve split pipe tokens as review candidates, never silently join remote labels.
 starts=[w for w in words if re.fullmatch(r"\d+(?:\.\d+)?[Xx×]",str(w[4]))]
 ends=[w for w in words if re.fullmatch(r"\d+P",str(w[4]))]
 for a in starts:
  nearby=[b for b in ends if distance(centre(a[:4]),centre(b[:4]))<=80]
  proposal={'warnings':['وسم مواسير مجزأ؛ راجع الطرفين بصريًا قبل احتساب الكمية'],'authority':'proposal_only'}
  box=list(a[:4]);label=str(a[4])
  if len(nearby)==1:
   b=nearby[0];proposal.update(candidate_text=label+str(b[4]),candidate_pipe_total=str(Decimal(label[:-1])*Decimal(str(b[4])[:-1])),candidate_bbox=list(b[:4]))
   box=[min(a[0],b[0]),min(a[1],b[1]),max(a[2],b[2]),max(a[3],b[3])]
  rows.append({'page':pi,'bbox':box,'raw_text':label,'kind':'pipe_fragment','length':None,'surface':None,'method':'split_pipe_review','proposal':proposal,'state':'pending'})
 for r in rows:
  r['source_id']=source_id(sha,pi,r['kind'],r['bbox'],r['raw_text']);r['source_sha']=sha
  if r['kind']!='segment':continue
  p=asbuilt.count_proposal(r['bbox'],lines)
  warnings=[]
  if p:
   cross=p['cross'];direction=p['direction'];samples=[]
   for delta in [-1.5,0,1.5]:
    x,y=cross[0]+direction[0]*delta,cross[1]+direction[1]*delta
    q=asbuilt.count_proposal([x-.05,y-.05,x+.05,y+.05],lines)
    samples.append(q['cable_count'] if q else None)
   stable=len(set(samples))==1 and samples[0] is not None
   p.update(sample_counts=samples,stable=stable,red_routes_only=False,color_scope=["red","blue"])
   # HORUS deviation from the source (which leaves the count empty here): propose the majority of the 3 samples, still unstable, as a pending hint (golden suite +23, precision unchanged).
   majority=[n for n in set(samples) if n is not None and samples.count(n)>=2]
   if not stable and majority:p.update(cable_count=majority[0],count_basis='sample_majority');warnings.append('العينات اختلفت؛ عدد الخطوط المقترح هو الأغلب بين ثلاث عينات ويحتاج مراجعة موضعية')
   elif not stable:p['cable_count']=None;warnings.append('عدد الخطوط يتغير قرب الفرع؛ يحتاج مراجعة موضعية')
  else:warnings.append('لم يثبت عدد الكابلات من خطوط متصلة')
  r['proposal']={**(p or {}),'milling_candidates':[],'warnings':warnings,'authority':'proposal_only'}
  if r['surface']=='CP':r['proposal']['warnings'].append('تفسير CP غير محسوم لهذا المصدر؛ لا يفترض حفرًا أو سحبًا')
 for zone in [r for r in rows if r['kind']=='milling_zone']:
  ends=leaders(zone['bbox'],black)
  path=path_between(red,*ends) if ends and red else None
  if not path or not path['edges']:continue
  linked=[]
  for r in rows:
   p=r.get('proposal') or {}
   if r['kind']!='segment' or r.get('surface')!='AS' or not p.get('cross'):continue
   d=min(projection(p['cross'],e)[0] for e in path['edges'])
   if d<1.2:linked.append(r)
  amount=sum((Decimal(r['length']) for r in linked if r['length'] is not None),Decimal(0))
  matched=amount==Decimal(zone['length']) and bool(linked)
  if not matched:
   alternatives={}
   first=sorted((projection(ends[0],e)[0],i) for i,e in enumerate(red))[:3]
   second=sorted((projection(ends[1],e)[0],i) for i,e in enumerate(red))[:3]
   for da,ia in first:
    for db,ib in second:
     if max(da,db)>16:continue
     option=path_between(red,*ends,edge_pair=(ia,ib))
     if not option or not option['edges']:continue
     candidates=[r for r in rows if r['kind']=='segment' and r.get('surface')=='AS' and (r.get('proposal')or{}).get('cross') and min(projection(r['proposal']['cross'],e)[0] for e in option['edges'])<1.2]
     total=sum((Decimal(r['length']) for r in candidates if r['length']is not None),Decimal(0))
     if candidates and total==Decimal(zone['length']):alternatives[tuple(sorted(r['source_id'] for r in candidates))]=(option,candidates,total)
   if len(alternatives)==1:
    path,linked,amount=next(iter(alternatives.values()));matched=True
   elif len(alternatives)>1:zone['proposal']['warnings'].append('أكثر من توزيع يطابق الطول؛ لم يختَر القارئ توزيعًا')
  zone['proposal'].update(leader_endpoints=ends,route_path=path['points'],candidate_segment_ids=[r['source_id'] for r in linked],candidate_length_sum=str(amount),length_matches=matched)
  if matched:
   zone['proposal']['linked_segment_ids']=[r['source_id'] for r in linked]
   for r in linked:r['proposal']['milling_candidates'].append({'zone_id':zone['source_id'],'written_width':zone['proposal']['written_width'],'basis':'leader_route_and_exact_length_sum','semantics':None})
  else:zone['proposal']['warnings'].append('مجموع المقاطع على مسار الأسهم لا يطابق الطول المكتوب؛ لم يوزع العرض')
 return rows
def model_preview(result,scope):
 groups={};held=[];counted=0
 for r in result['observations']:
  if r['kind']!='segment':continue
  p=r.get('proposal') or {};n=p.get('cable_count') if p.get('count_basis')!='sample_majority' else None;widths=p.get('milling_candidates',[])
  reasons=list(p.get('warnings',[]))
  if r.get('length') is None:reasons.append('طول ملتبس')
  if not n:reasons.append('عدد الكابلات غير محسوم')
  if r.get('surface')=='AS' and len(widths)!=1:reasons.append('حدود أو عرض الكشط غير محسوم')
  width=widths[0]['written_width'] if len(widths)==1 else None
  if n and r.get('length') is not None and r.get('surface') not in ('CP',):
   key=(r['surface'],n,width,r['source_id'] if r['surface'] in ('T','I') or (r['surface']=='AS' and width is None) else '')
   g=groups.setdefault(key,{'surface':r['surface'],'proposed_cables':n,'written_milling_width':width,'length':Decimal(0),'segment_ids':[],'model_inputs':{'H':'length','G':'MV cable count only after voltage confirmation'},'status':'proposal_only'})
   g['length']+=Decimal(r['length']);g['segment_ids'].append(r['source_id']);counted+=1
  # No generic drawing or nearest line establishes voltage, soil, width semantics or approval.
  reasons.extend(['تأكيد الجهد وشروط التربة والردم','مراجعة المقطع قبل إدخاله في النموذج'])
  if width is not None:reasons.append('تحديد هل عرض الكشط إضافي أم كامل؛ لا ينقل إلى P تلقائياً')
  held.append({'source_id':r['source_id'],'reasons':list(dict.fromkeys(reasons))})
 for g in groups.values():g['length']=str(g['length'])
 return {'scope':scope,'groups':list(groups.values()),'held':held,'grouped_candidate_segments':counted,'automatic_transfer':False,'quantity_approval':False,'model':'2021' if scope.get('contract')=='4400014765' else None,'note':'تجميع تجريبي: الطول لا يضرب في عدد الكابلات للحفرية؛ لا تعدل صيغ النموذج أو بيانات المعاملة'}
