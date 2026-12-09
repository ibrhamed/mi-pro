# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\drawing_layout.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Identify metadata by table topology AND textual evidence, never by color alone."""
import math, os, re, unicodedata
# Laravel copy: the source names its own contractor here; the deployment's name comes from horus.contractor.name (unset: none).
CONTRACTOR=os.environ.get('HORUS_CONTRACTOR_NAME','')

def inside(point,box,tolerance=.12):
 return box[0]-tolerance<=point[0]<=box[2]+tolerance and box[1]-tolerance<=point[1]<=box[3]+tolerance
def normalized(text):
 text=unicodedata.normalize('NFKC',text).replace('أ','ا').replace('إ','ا').replace('آ','ا')
 return re.sub(r'[\s\x00-\x1f]+','',text).upper()
def touches(a,b):
 return ((abs(a[0]-b[2])<.35 or abs(a[2]-b[0])<.35)and min(a[3],b[3])-max(a[1],b[1])>2)or ((abs(a[1]-b[3])<.35 or abs(a[3]-b[1])<.35)and min(a[2],b[2])-max(a[0],b[0])>2)
def table_groups(rects,area):
 # Only shared cell borders, never proximity. A page frame cannot absorb the plan.
 boxes=[b for b in rects if min(b[2]-b[0],b[3]-b[1])>2 and (b[2]-b[0])*(b[3]-b[1])<area*.15]
 seen=set();out=[]
 for i in range(len(boxes)):
  if i in seen:continue
  todo=[i];seen.add(i);group=[]
  while todo:
   n=todo.pop();group.append(boxes[n])
   for j,b in enumerate(boxes):
    if j not in seen and touches(boxes[n],b):seen.add(j);todo.append(j)
  if len(group)<2:continue
  b=[min(x[0]for x in group),min(x[1]for x in group),max(x[2]for x in group),max(x[3]for x in group)]
  if (b[2]-b[0])*(b[3]-b[1])<area*.15:out.append(b)
 return out
# The sheet frame the table topology may miss (PHP SourceDrawingLayout::frameBoxes, kept identical): words linked to a frame anchor by
# gaps of at most FRAME_GAP (measurement labels excluded), three distinct anchors, no plan word inside, under 15% of the page.
FRAME_ANCHORS=('PAGE-','SQMM','امرالعم','الموق','المحط','التاريخ','NORTH','الشمال','حفري')
FRAME_GAP=16.0
LABEL=re.compile(r'^\d+(?:\.\d+)?(?:\+\d+(?:\.\d+)?)*(?:NG|AS|CP|T|I)$')
PLAN=re.compile(r'^\d+(?:\.\d+)?(?:\+\d+(?:\.\d+)?)*(?:NG|AS|CP|T|I)$|PIPE|^\d+(?:\.\d+)?X\d|^S[-/]\d+|^\d+(?:\.\d+)?ML$')
def frame_boxes(words,width,height):
 def gap(a,b):return max(a[0]-b[2],b[0]-a[2],a[1]-b[3],b[1]-a[3])
 def anchor(w):
  if re.search(r'\b\d{1,2}[-/]\d{1,2}[-/]\d{4}\b',str(w[4])):return 'date'
  t=normalized(str(w[4]))
  if re.fullmatch(r'\d+LT',t):return 'LT'
  return next((a for a in FRAME_ANCHORS if a in t),None)
 cands=[w for w in words if not LABEL.match(normalized(str(w[4])))]
 seen=set();out=[]
 for start,w in enumerate(cands):
  if start in seen or anchor(w) is None:continue
  todo=[start];seen.add(start);group=[]
  while todo:
   c=todo.pop();group.append(cands[c])
   for j,o in enumerate(cands):
    if j not in seen and gap(cands[c],o)<=FRAME_GAP:seen.add(j);todo.append(j)
  anchors={a for a in map(anchor,group)if a}
  box=[min(g[0]for g in group)-4,min(g[1]for g in group)-4,max(g[2]for g in group)+4,max(g[3]for g in group)+4]
  table_sp=lambda sp:any(re.fullmatch(r'\d+-\d+',normalized(str(x[4])))and gap(sp,x)<=FRAME_GAP for x in words)
  plan=any(inside(((x[0]+x[2])/2,(x[1]+x[3])/2),box)and(PLAN.search(normalized(str(x[4])))or(normalized(str(x[4]))=='SP'and not table_sp(x)))for x in words)
  if len(anchors)>=3 and not plan and (box[2]-box[0])*(box[3]-box[1])<width*height*.15:out.append(box)
 return out
# Summary tables drawn as a grid of plain lines (PHP SourceDrawingLayout::tableGrids, kept identical): from a table word, short (<=250 pt)
# axis lines touching it and every short line touching those; two distinct table words, no plan word, under 15% of the page. A plan-free
# row grid within 6 pt of an accepted one is the same table.
TABLE_WORDS=('حفري','تمدي','رابي','فلت','بلاط','سحب','بوص','مواس','SQMM')
def table_grids(drawings,words,width,height):
 lines=[]
 for d in drawings:
  for it in d['items']:
   if it[0]=='l':segs=[(list(it[1]),list(it[2]))]
   elif it[0]=='re':
    r=it[1];segs=[([r.x0,r.y0],[r.x1,r.y0]),([r.x1,r.y0],[r.x1,r.y1]),([r.x0,r.y1],[r.x1,r.y1]),([r.x0,r.y0],[r.x0,r.y1])]
   else:segs=[]
   for a,b in segs:
    length=math.hypot(b[0]-a[0],b[1]-a[1])
    if (abs(a[0]-b[0])<.03 or abs(a[1]-b[1])<.03) and 2<=length<=250:lines.append([min(a[0],b[0]),min(a[1],b[1]),max(a[0],b[0]),max(a[1],b[1])])
 near=lambda a,b,reach:a[0]-reach<=b[2] and b[0]-reach<=a[2] and a[1]-reach<=b[3] and b[1]-reach<=a[3]
 def table_word(w):
  t=normalized(str(w[4]))
  if re.fullmatch(r'\d+LT',t):return 'LT'
  return next((x for x in TABLE_WORDS if x in t),None)
 used=set();out=[];rest=[]
 for seed in words:
  centre=((seed[0]+seed[2])/2,(seed[1]+seed[3])/2)
  if table_word(seed) is None or any(inside(centre,b) for b in out+rest):continue
  todo=[i for i,l in enumerate(lines) if i not in used and near(l,seed,3)]
  if not todo:continue
  used.update(todo);group=[]
  while todo:
   c=todo.pop();group.append(lines[c])
   for j,l in enumerate(lines):
    if j not in used and near(lines[c],l,.6):used.add(j);todo.append(j)
   if len(group)>400:break
  box=[min(g[0]for g in group)-2,min(g[1]for g in group)-2,max(g[2]for g in group)+2,max(g[3]for g in group)+2]
  ins=[w for w in words if inside(((w[0]+w[2])/2,(w[1]+w[3])/2),box)]
  terms={t for t in map(table_word,ins)if t}
  plan=any(PLAN.search(normalized(str(w[4])))for w in ins)
  if plan or (box[2]-box[0])*(box[3]-box[1])>=width*height*.15:continue
  if len(group)>=6 and len(terms)>=2:out.append(box)
  elif len(group)>=4:rest.append(box)
 for _ in range(3):
  for b in list(rest):
   if any(near(b,a,6)for a in out):out.append(b);rest.remove(b)
 return out
def regions(page):
 # Rectangles/quads are strong frame candidates. Open line-only grids are grouped
 # at their actual shared endpoints; no bounding-box merge of nearby cables.
 ds=page.get_drawings();rects=[];lines=[]
 for d in ds:
  for item in d['items']:
   if item[0]=='re':rects.append(list(item[1]))
   elif item[0]=='qu':rects.append(list(item[1].rect))
   elif item[0]=='l':
    a,b=list(item[1]),list(item[2]);lines.append((a,b))
 # Four-sided, line-built rectangles (PDF exporters commonly split the sides).
 axis=[(a,b)for a,b in lines if abs(a[0]-b[0])<.03 or abs(a[1]-b[1])<.03]
 vertical=[(a[0],min(a[1],b[1]),max(a[1],b[1]))for a,b in axis if abs(a[0]-b[0])<.03]
 horizontal=[(a[1],min(a[0],b[0]),max(a[0],b[0]))for a,b in axis if abs(a[1]-b[1])<.03]
 for x,lo,hi in vertical:
  if hi-lo<8:continue
  for xx,ll,hh in vertical:
   if xx<=x+2 or abs(ll-lo)>.12 or abs(hh-hi)>.12:continue
   if all(any(abs(y-level)<.12 and a<=x+.12 and b>=xx-.12 for y,a,b in horizontal)for level in (lo,hi)):rects.append([x,lo,xx,hi])
 rects.extend(table_groups(rects,page.rect.get_area()))
 words=page.get_text('words');out=[];seen=set()
 for box in rects:
  key=tuple(round(v,1)for v in box)
  if key in seen:continue
  seen.add(key);w,h=box[2]-box[0],box[3]-box[1]
  if min(w,h)<2 or w*h>page.rect.get_area()*.15:continue
  text=' '.join(str(z[4])for z in words if inside(((z[0]+z[2])/2,(z[1]+z[3])/2),box))
  date=bool(re.search(r'\b\d{1,2}[-/]\d{1,2}[-/]\d{4}\b',text))
  metadata=bool(re.search(r'PAGE|DRAWING|CONTRACTOR|DRAWN|APPROVED|التاريخ|مؤسسة'+('|'+re.escape(CONTRACTOR) if CONTRACTOR else ''),text,re.I))
  legend=len(set(re.findall(r'\b(?:70|185|300)\s*LT\b',text,re.I)))>=2
  internal=sum(inside(a,box)and inside(b,box)for a,b in axis)
  compact=normalized(text)
  summary=sum(term in compact for term in ('اجمالي','الحفريات','اللحامات','النهايات','تمديدالكابلات','SPLICEPOINT','TERMINATION','SQMM'))>=3
  if (date and (metadata or internal>=4)) or (legend and internal>=6) or (summary and internal>=4):out.append({'bbox':box,'kind':'drawing_metadata','reason':'table_grid_and_metadata_text','text':text})
 # Include caption/logo boxes that TOUCH an established metadata table. Merely
 # nearby frames or cable loops never qualify; expansion is bounded to small cells.
 for _ in range(3):
  additions=[]
  for box in rects:
   if box[2]-box[0]>50 or box[3]-box[1]>80:continue
   if any(box==r['bbox']for r in out):continue
   for r in out:
    b=r['bbox'];touch=(abs(box[0]-b[2])<.2 or abs(box[2]-b[0])<.2)and min(box[3],b[3])-max(box[1],b[1])>1 or (abs(box[1]-b[3])<.2 or abs(box[3]-b[1])<.2)and min(box[2],b[2])-max(box[0],b[0])>1
    if touch:additions.append({'bbox':box,'kind':'drawing_metadata','reason':'cell_touching_verified_metadata_table','text':''});break
  out.extend(additions)
 # Tiny many-sided logos beside a verified title table are metadata, too.
 for d in ds:
  box=list(d['rect']);w,h=box[2]-box[0],box[3]-box[1]
  if len(d['items'])>=12 and 1<w<12 and 1<h<12:
   near_title=any(math.hypot(max(b['bbox'][0]-box[2],box[0]-b['bbox'][2],0),max(b['bbox'][1]-box[3],box[1]-b['bbox'][3],0))<30 for b in out)
   nearby_text=normalized(' '.join(str(z[4])for z in words if inside(((z[0]+z[2])/2,(z[1]+z[3])/2),[box[0]-15,box[1]-15,box[2]+15,box[3]+15]))) if near_title else ''
   compass=near_title and any(t in nearby_text for t in ('الشمال','NORTH'))
   logo=any(b['bbox'][1]<=box[1]<box[3]<=b['bbox'][3] and 0<=box[0]-b['bbox'][2]<10 for b in out)
   if compass or logo:out.append({'bbox':box,'kind':'drawing_metadata','reason':'logo_inside_title_strip','text':''})
  if len(d['items'])>=2 and w>2 and h>2 and all(i[0]=='l' and (abs(i[1].x-i[2].x)<.03 or abs(i[1].y-i[2].y)<.03)for i in d['items']):
   text=' '.join(str(z[4])for z in words if inside(((z[0]+z[2])/2,(z[1]+z[3])/2),box))
   if not text or re.search(r'\d+(?:\.\d+)?(?:NG|AS|CP)\b',text):continue
   if any(max(0,min(box[2],r['bbox'][2])-max(box[0],r['bbox'][0]))*max(0,min(box[3],r['bbox'][3])-max(box[1],r['bbox'][1]))/(w*h)>.9 for r in out):
    out.append({'bbox':box,'kind':'drawing_metadata','reason':'overlapping_table_cell_with_metadata','text':text})
 # Keep maximal regions; original text/graphics remain in the source PDF.
 out=[r for i,r in enumerate(out)if not any(i!=j and r['bbox']!=s['bbox'] and inside(r['bbox'][:2],s['bbox'])and inside(r['bbox'][2:],s['bbox'])for j,s in enumerate(out))]
 # The frame regions come after the source's own and never absorb them (PHP regions(), docs/KNOWN_DEVIATIONS.md).
 for box in frame_boxes(words,page.rect.width,page.rect.height)+table_grids(ds,words,page.rect.width,page.rect.height):
  if not any(inside(box[:2],r['bbox'])and inside(box[2:],r['bbox'])for r in out):
   out.append({'bbox':box,'kind':'drawing_metadata','reason':'drawing_frame_anchor_cluster','text':' '.join(str(z[4])for z in words if inside(((z[0]+z[2])/2,(z[1]+z[3])/2),box))})
 return out
def contains_box(box,zones):
 return any(inside(box[:2],z['bbox'])and inside(box[2:],z['bbox'])for z in zones)
