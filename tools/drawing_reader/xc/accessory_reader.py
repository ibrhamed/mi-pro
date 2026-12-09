# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\accessory_reader.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Spatial accessory candidates and independent drawing totals, never approval."""
import re, math, unicodedata, hashlib, json
from decimal import Decimal
from .asbuilt_segments import centre, projection, source_id

VERSION='accessories-v4-physical-equipment-terminals'
def norm(s):return re.sub(r'[\x00-\x1fـѧ\s]+','',unicodedata.normalize('NFKC',s)).upper()
def overlap(a,b,pad=0):return a[0]<=b[2]+pad and a[2]>=b[0]-pad and a[1]<=b[3]+pad and a[3]>=b[1]-pad
def tables(page):
 # Blue is also LV cable colour. Only a recognised title/legend region is metadata.
 from .drawing_layout import regions
 return [r['bbox'] for r in regions(page)]
def extract_page(page,sha,pi,words,existing):
 from .asbuilt import geometry
 from .drawing_colors import cable_color
 from .asbuilt_segments import segments
 grid=tables(page);summaries=[];out=[];red=segments(page,lambda c:bool(cable_color(c)))
 spans=[{'text':s['text'],'bbox':list(s['bbox'])} for b in page.get_text('dict')['blocks'] for line in b.get('lines',[]) for s in line.get('spans',[])]
 # Use whole PDF lines as well as spans for split labels, but deduplicate at the same location.
 for b in page.get_text('dict')['blocks']:
  for line in b.get('lines',[]):
   if line.get('spans'):spans.append({'text':' '.join(s['text'] for s in line['spans']),'bbox':list(line['bbox'])})
 def summary(kind,value,b,text):
  if any(x['kind']==kind and overlap(x['bbox'],b) for x in summaries):return
  summaries.append({'kind':kind,'value':str(value),'page':pi,'bbox':b,'raw_text':text,'scope':'drawing_reference_not_additive'})
 for s in spans:
  t=norm(s['text']);m=re.fullmatch(r'(\d+)(SPLICEPOINTS?|JOINTS?|TERMINATIONS?)',t)
  if m:summary('termination' if m[2].startswith('TERMINATION') else 'joint',m[1],s['bbox'],s['text'])
 for box in grid:
  inside=[s for s in spans if overlap(s['bbox'],box)]
  headers=[s for s in inside if 'مواسير' in norm(s['text']) or norm(s['text']) in ('PIPES','PIPE')]
  for h in headers:
   vals=[]
   for s in inside:
    m=re.fullmatch(r'(\d+(?:\.\d+)?)(?:M|م)',norm(s['text']))
    if m and centre(s['bbox'])[1]>=h['bbox'][1]-2:vals.append((abs(centre(s['bbox'])[1]-centre(h['bbox'])[1]),s,m[1]))
   if vals:
    _,s,value=min(vals,key=lambda x:x[0]);summary('pipe',value,s['bbox'],s['text'])
 def add(kind,b,text,proposal):
  for r in out:
   if r['kind']!=kind or not overlap(r['bbox'],b):continue
   prior=r['proposal'].get('equipment_bbox');current=proposal.get('equipment_bbox')
   if kind=='termination' and prior and current and max(abs(x-y)for x,y in zip(prior,current))>=1:continue
   return
  out.append({'kind':kind,'page':pi,'bbox':b,'raw_text':text,'length':None,'state':'pending','method':VERSION,'source_id':source_id(sha,pi,kind,b,text),'proposal':{'authority':'proposal_only','reader':VERSION,**proposal}})
  return out[-1]
 # Explicit splice labels only near a physical cable route, never the totals/legend.
 for s in spans+[{'text':str(w[4]),'bbox':list(w[:4])} for w in words]:
  t=norm(s['text']);m=re.fullmatch(r'(?:(\d+)[-X]?)?SP(?:[-]?(\d+))?',t)
  if not m or any(overlap(s['bbox'],b) for b in grid):continue
  near_cable=bool(red) and min(projection(centre(s['bbox']),e)[0] for e in red)<=25
  n=int(m[1] or m[2] or 1)
  if 1<=n<=100:add('joint',s['bbox'],s['text'],{'proposed_quantity':n if near_cable else None,'label_quantity':n,'requires_connectivity':not near_cable,'basis':'explicit_SP_label_near_cable' if near_cable else 'explicit_SP_label_requires_leader_trace','warning':'عدد مقترح من الوسم؛ راجع هل الرقم عدد أطقم أم رقم تعريف، وثبت نوع اللحام'})
 # Retain split pipe assembly as a visibly uncertain candidate, never an accepted quantity.
 for r in existing:
  if r['kind']!='pipe_fragment':continue
  p=r.get('proposal') or {};m=re.fullmatch(r'(\d+(?:\.\d+)?)[Xx](\d+)P',p.get('candidate_text',''))
  if not m:continue
  new=add('pipe',r['bbox'],p['candidate_text'],{'pipe_count':int(m[2]),'pipe_total':str(Decimal(m[1])*int(m[2])),'basis':'split_pipe_tokens','warning':'الطول وعدد المواسير مكتوبان متباعدين؛ راجع الموضعين قبل التأكيد','source_fragment':r['source_id']})
  if new:new['length']=m[1]
 for s in spans:
  m=re.fullmatch(r'(?:TERM|TERMINATION)(?:[-X]?(\d+))?',norm(s['text']))
  if not m or any(overlap(s['bbox'],b) for b in grid):continue
  if red and min(projection(centre(s['bbox']),e)[0] for e in red)<=25:add('termination',s['bbox'],s['text'],{'proposed_quantity':int(m[1]) if m[1] else None,'basis':'explicit_termination_label','warning':'راجع هل الرقم عدد أطقم أم تعريف، وثبت التنفيذ والنوع'})
 # Geometric endpoints close to equipment labels are review locations, not executed kits.
 equipment=[w for w in words if re.fullmatch(r'(?:S[-/]\w+|PMT[-/]?\d+)',norm(str(w[4])))]
 unique=[];nodes=[]
 for a,b in red:
  key=tuple(sorted((tuple(round(v,2) for v in a),tuple(round(v,2) for v in b))))
  if key in unique:continue
  unique.append(key)
  for pt in (a,b):
   near=next((n for n in nodes if math.dist(n['point'],pt)<.8),None)
   if near:near['degree']+=1
   else:nodes.append({'point':pt,'degree':1})
 grouped={}
 for node in nodes:
  if node['degree']!=1 or not equipment:continue
  pt=node['point'];w=min(equipment,key=lambda w:math.dist(pt,centre(w[:4])))
  if math.dist(pt,centre(w[:4]))>max(22,(w[3]-w[1])*4):continue
  if any(overlap([pt[0]-5,pt[1]-5,pt[0]+5,pt[1]+5],g) for g in grid):continue
  if any(r['kind'] in ('joint','termination') and math.dist(pt,centre(r['bbox']))<12 for r in out):continue
  key=tuple(w[:4]);grouped.setdefault(key,{'word':w,'points':[]})['points'].append(pt)
 from .equipment_symbols import symbols,nearest
 equipment_boxes=symbols(page)
 for g in grouped.values():
  pts=g['points'];b=[min(x[0] for x in pts)-4,min(x[1] for x in pts)-4,max(x[0] for x in pts)+4,max(x[1] for x in pts)+4]
  b=[max(0,b[0]),max(0,b[1]),min(page.rect.width,b[2]),min(page.rect.height,b[3])]
  symbol=nearest(equipment_boxes,g['word'][:4])
  if symbol:continue
  add('termination',b,'نهاية مرشحة — '+str(g['word'][4]),{'equipment':str(g['word'][4]),'equipment_bbox':None,'endpoint_bbox':b,'endpoint_count':len(pts),'proposed_quantity':None,'basis':'cable_endpoint_near_equipment_label','warning':'موضع طرف مرشح؛ لم يثبت رمز المعدة، راجع الرسم قبل الحصر'})
 # A site's shared station label must not hide a separate connected cell symbol.
 from .equipment_inventory import detect
 from .drawing_colors import edges
 from .route_contacts import terminals
 paths=[{'id':str(i),'color':color,'points':[a,b]} for i,(a,b,color) in enumerate(edges(page,sha))]
 endpoints=terminals(paths)
 for site in detect(page,sha,pi):
  site_boxes=site.get('symbol_boxes') or [site['bbox']]
  for box in site_boxes:
   contacts=[p for p in endpoints if box[0]-.3<=p[0]<=box[2]+.3 and box[1]-.3<=p[1]<=box[3]+.3]
   if not contacts:continue
   add('termination',box,'نهاية مرشحة — '+site['name'],{
    'equipment':site['name'],'equipment_bbox':box,'equipment_kind':site['type'],
    'source_inventory_id':site['id'],'endpoint_count':len(contacts),
    'source_terminal_id':site['id']+':symbol:'+hashlib.sha256(json.dumps(box).encode()).hexdigest()[:10] if len(site_boxes)>1 else site['id'],
    'endpoint_points':contacts,'proposed_quantity':None,'basis':'crossed_equipment_symbol',
    'warning':'موضع مستقل لرمز معدة متصل؛ اسم الموقع لا يثبت نوع الخلية أو تنفيذ النهايات. راجع الاتصال ونوع الطقم دون جمع رموز الموقع.'})
 return out,summaries
def same_location(a,b):
 if a['page']!=b['page'] or a['kind']!=b['kind']:return False
 if a['kind']=='termination':
  def proposal(r):
   p=r.get('proposal') or {};return json.loads(p) if isinstance(p,str) else p
  pa,pb=proposal(a),proposal(b)
  if pa.get('equipment') and pa.get('equipment')==pb.get('equipment'):
   ba,bb=pa.get('equipment_bbox'),pb.get('equipment_bbox')
   if ba and bb:return max(abs(x-y)for x,y in zip(ba,bb))<1
 x=a['bbox'];y=b['bbox'];return overlap(x,y) and (math.dist(centre(x),centre(y))<max(8,(x[2]-x[0]+x[3]-x[1])/2))
