# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\pmt_symbols.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
"""Recognize a PMT site from text + compact symbol + conductor contact.
No installation, termination kit, or power-flow direction is inferred here.
"""
import math, re
from .drawing_layout import contains_box

def distance(a,b):
 return math.hypot(max(a[0]-b[2],b[0]-a[2],0),max(a[1]-b[3],b[1]-a[3],0))
def closed_lines(items):
 if len(items)<3 or any(x[0]!='l'for x in items):return False
 degree={}
 for _,a,b in items:
  for p in (a,b):
   key=tuple(round(v,2)for v in p);degree[key]=degree.get(key,0)+1
 return len(degree)>=3 and all(v==2 for v in degree.values())
def detect(page,zones,cables):
 labels=[w for w in page.get_text('words')if re.fullmatch(r'PMT[-/]?\d+',str(w[4]),re.I)and not contains_box(w[:4],zones)]
 if not labels:return []
 drawings=page.get_drawings();triangles=[];loops=[]
 for d in drawings:
  b=list(d['rect']);w,h=b[2]-b[0],b[3]-b[1]
  if contains_box(b,zones)or not closed_lines(d['items']):continue
  fill=d.get('fill');color=d.get('color')
  if fill and max(fill)<.3 and len(d['items'])==3 and 3<min(w,h)and max(w,h)<12:triangles.append(b)
  if color and max(color)<.3 and 6<=len(d['items'])<=24 and .5<min(w,h)and max(w,h)<5:loops.append(b)
 out=[]
 for b in triangles:
  nearby=sorted((distance(b,w[:4]),i)for i,w in enumerate(labels))
  if not nearby or nearby[0][0]>12 or len(nearby)>1 and nearby[1][0]-nearby[0][0]<2:continue
  parts=[b]+[x for x in loops if distance(x,b)<=2]
  if not any(any(x[0]-.5<=p[0]<=x[2]+.5 and x[1]-.5<=p[1]<=x[3]+.5 for x in parts)for a,z,_ in cables for p in(a,z)):continue
  name=str(labels[nearby[0][1]][4]);bbox=[min(x[0]for x in parts),min(x[1]for x in parts),max(x[2]for x in parts),max(x[3]for x in parts)]
  if any(distance(x['bbox'],bbox)<.1 and x['name']==name for x in out):continue
  out.append({'type':'pole_mounted_transformer','name':name,'bbox':bbox,'symbol_boxes':parts,
              'symbol_count':1,'type_confirmed':True,'recognition_basis':'PMT_label_filled_triangle_and_conductor_contact'})
 return out
