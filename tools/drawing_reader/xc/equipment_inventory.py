# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\equipment_inventory.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Inventory of drawn sites and symbols, separate from executed equipment quantities."""
import re, math, json, hashlib
from .equipment_symbols import symbols, centre
from .drawing_layout import regions, contains_box
from .drawing_colors import edges

def detect(page,sha,page_number,*,zones=None):
 zones=regions(page) if zones is None else zones;boxes=[b for b in symbols(page)if not contains_box(b,zones)];cables=edges(page,sha,zones=zones)
 # Equipment contact can be proved by an unclassified colored conductor (e.g. magenta).
 # This proves contact only; it does not infer voltage/size or create a priced feeder.
 for drawing in page.get_drawings():
  color=drawing.get('color')
  if not color or max(color)-min(color)<.4:continue
  for item in drawing['items']:
   if item[0]=='l'and not contains_box([min(item[1].x,item[2].x),min(item[1].y,item[2].y),max(item[1].x,item[2].x),max(item[1].y,item[2].y)],zones):cables.append((list(item[1]),list(item[2]),'unclassified_colored_contact'))
 names=[w for w in page.get_text('words')if re.fullmatch(r'(?:S[-/]?\d+|PMT[-/]?\d+|RMU[-/]?\d+|PANEL[-/]?\d+|CAB[-/]?\d+)',str(w[4]),re.I)]
 rows=[];assigned={}
 def contact(box):return any(box[0]-.3<=p[0]<=box[2]+.3 and box[1]-.3<=p[1]<=box[3]+.3 for a,b,_ in cables for p in (a,b))
 for b in boxes:
  if not contact(b):continue
  candidates=sorted((math.dist(centre(b),centre(w[:4])),i)for i,w in enumerate(names))
  if not candidates or candidates[0][0]>25 or len(candidates)>1 and candidates[1][0]-candidates[0][0]<2:
   rows.append({'type':'equipment_unclassified','name':'رمز معدة بدون تعريف محسوم','bbox':b,'symbol_count':1,'type_confirmed':False});continue
  assigned.setdefault(candidates[0][1],[]).append(b)
 for i,group in assigned.items():
  w=names[i];name=str(w[4]);kind='rmu'if name.upper().startswith('RMU')else'cabinet'if name.upper().startswith('CAB')else'service_panel'if name.upper().startswith('PANEL')else'station'
  rows.append({'type':kind,'name':name,'bbox':[min(b[0]for b in group),min(b[1]for b in group),max(b[2]for b in group),max(b[3]for b in group)],'symbol_boxes':group,'symbol_count':len(group),'type_confirmed':True})
 # A small framed slash at a cable end is a service-panel/cabinet candidate.
 # Classification remains open without a name or source legend, not auto-installed.
 black=[];frames=[]
 for d in page.get_drawings():
  if not d.get('color')or max(d['color'])>=.4:continue
  for it in d['items']:
   if it[0]=='l':black.append((list(it[1]),list(it[2])))
   elif it[0]in('re','qu'):
    q=it[1]
    if it[0]=='qu':ps=[list(q.ul),list(q.ur),list(q.lr),list(q.ll)];b=list(q.rect)
    else:b=list(q);ps=[[b[0],b[1]],[b[2],b[1]],[b[2],b[3]],[b[0],b[3]]]
    frames.append((b,ps))
 for b,ps in frames:
  if not(.3<min(b[2]-b[0],b[3]-b[1])and max(b[2]-b[0],b[3]-b[1])<18)or contains_box(b,zones)or not contact(b):continue
  if any(math.dist(centre(b),centre(x))<1 for x in boxes):continue
  diagonal=any(any((math.dist(a,ps[i])<.3 and math.dist(z,ps[i+2])<.3)or(math.dist(z,ps[i])<.3 and math.dist(a,ps[i+2])<.3)for i in (0,1))for a,z in black)
  if not diagonal:continue
  if any(math.dist(centre(b),centre(x['bbox']))<1 for x in rows):continue
  nearby=sorted((math.dist(centre(b),centre(w[:4])),w)for w in names if str(w[4]).upper().startswith(('RMU','PANEL','CAB')))
  named=bool(nearby and nearby[0][0]<18 and (len(nearby)==1 or nearby[1][0]-nearby[0][0]>2))
  name=str(nearby[0][1][4])if named else'كابينة / لوحة خدمة — نوع الرمز يحتاج دليلًا'
  kind=('rmu'if name.upper().startswith('RMU')else'cabinet'if name.upper().startswith('CAB')else'service_panel')if named else'cabinet_or_service_panel'
  rows.append({'type':kind,'name':name,'bbox':b,'symbol_count':1,'type_confirmed':named})
 from .terminal_frames import detect as terminal_frames
 for item in terminal_frames(page,zones,cables):
  rows=[x for x in rows if not(not x['type_confirmed'] and math.dist(centre(x['bbox']),centre(item['bbox']))<1)]
  if not any(math.dist(centre(x['bbox']),centre(item['bbox']))<1 for x in rows):rows.append(item)
 from .pmt_symbols import detect as pmt_sites
 rows.extend(pmt_sites(page,zones,cables))
 for row in rows:
  row.update(id='inventory-'+hashlib.sha256(json.dumps([sha,page_number,row['bbox'],row['name']]).encode()).hexdigest()[:20],page=page_number,source_sha=sha,action='unknown',installed_quantity=None,basis='source_symbol_and_name_or_terminal_geometry')
 return rows
