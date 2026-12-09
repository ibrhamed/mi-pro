# Copied unchanged from HORUS (read-only source): C:\laragon\www\horus\scripts\render\xc\asbuilt.py
# Copied 2026-12-09 for MI PRO port step P1 (docs/horus_asbuilt_port_spec_2026-12-09.md). Do not edit here;
# re-copy from the source and update tools/drawing_reader/SOURCE.md.
import re, math, json, shutil, subprocess
from decimal import Decimal
from .drawing_colors import edges as colored_edges
import pymupdf as fitz
from . import data_path

PATTERN=re.compile(r"(?<![\w.])(\d+(?:\.\d+)*(?:\s*\+\s*\d+(?:\.\d+)*)*)\s*(AS|NG|CP|T|I)(?![A-Z])")
PIPE=re.compile(r"(?<!\d)(\d+(?:\.\d+)?)\s*[Xx×]\s*(\d+)\s*P\b")
def _normalize_rotations(doc):
 rotated_with_annotations=any(p.rotation and next(p.annots() or iter(()),None) is not None for p in doc)
 if rotated_with_annotations:
  # Baking is restricted to rotated pages. Unrotated annotation objects stay intact.
  detached=[]
  try:
   for page in doc:
    if not page.rotation:
     kind,value=doc.xref_get_key(page.xref,'Annots')
     if kind!='null':
      detached.append((page.xref,value));doc.xref_set_key(page.xref,'Annots','null')
   doc.bake(annots=True,widgets=False)
  finally:
   for xref,value in detached:doc.xref_set_key(xref,'Annots',value)
 for page in doc:
  if page.rotation:page.remove_rotation()
 return doc
def page_document(raw):
 doc=fitz.open(stream=raw,filetype="pdf") if raw.startswith(b"%PDF") else fitz.open("pdf",fitz.open(stream=raw).convert_to_pdf())
 # Text, vector paths, crops and rendered overlays must share displayed coordinates.
 return _normalize_rotations(doc)
def geometry(page,sha=None):
 from .drawing_colors import edges
 lines=[]
 for a,b,color in edges(page,sha):
  dx,dy=b[0]-a[0],b[1]-a[1];ll=math.hypot(dx,dy)
  if ll>1:lines.append((a[0],a[1],dx/ll,dy/ll,ll))
 return lines
def count_proposal(box,lines,direction=None,max_distance=35):
 x,y=(box[0]+box[2])/2,(box[1]+box[3])/2;near=[]
 for ax,ay,ux,uy,ll in lines:
  if direction and abs(ux*direction[0]+uy*direction[1])<.98:continue
  t=(x-ax)*ux+(y-ay)*uy
  if 0<=t<=ll:near.append((abs((x-ax)*uy-(y-ay)*ux),ax+t*ux,ay+t*uy,ux,uy))
 if not near:return None
 distance,px,py,ux,uy=min(near)
 if distance>max_distance:return None
 offsets=[]
 for ax,ay,vx,vy,ll in lines:
  dot=ux*vx+uy*vy
  if abs(dot)<.98:continue
  t=((px-ax)*ux+(py-ay)*uy)/dot
  if not -.05<=t<=ll+.05:continue
  off=(ax+t*vx-px)*(-uy)+(ay+t*vy-py)*ux
  if abs(off)<24 and not any(abs(off-v)<.2 for v in offsets):offsets.append(off)
 if not offsets:return None
 selected=[min(offsets,key=abs)]
 for side in [-1,1]:
  edge=0
  for off in sorted([v for v in offsets if v*side>.2],key=abs):
   if abs(off-edge)>3:break
   selected.append(off);edge=off
 return {"cable_count":len(selected),"distance":round(distance,2),"cross":[px,py],"direction":[ux,uy],"offsets":selected,"authority":"proposal_only"}
def tess_exe():
 p=shutil.which("tesseract") or r"C:\Program Files\Tesseract-OCR\tesseract.exe"
 from pathlib import Path
 return p if Path(p).is_file() else None
def ocr_words(page):
 exe=tess_exe()
 if not exe:
  import tempfile,os
  from pathlib import Path
  if os.name!="nt":raise ValueError("محركOCRغير متاح")
  scale=min(3,2400/max(page.rect.width,page.rect.height))
  with tempfile.TemporaryDirectory(prefix="xcutor-drawing-")as folder:
   image=Path(folder)/"page.png";image.write_bytes(page.get_pixmap(matrix=fitz.Matrix(scale,scale),alpha=False).tobytes("png"))
   result=subprocess.run(["powershell.exe","-NoProfile","-ExecutionPolicy","Bypass","-File",str(data_path("windows_ocr.ps1")),"-ImagePath",str(image),"-Language","en-US"],capture_output=True,timeout=35,creationflags=0x08000000)
   if result.returncode:raise ValueError("تعذرت قراءة الصورة بمحرك Windows OCR")
   out=json.loads(result.stdout.decode("utf-8-sig"))
  return [(w["x"]/scale,w["y"]/scale,(w["x"]+w["width"])/scale,(w["y"]+w["height"])/scale,w["text"],0)for w in out["words"]]

 scale=min(3,3500/max(page.rect.width,page.rect.height));pix=page.get_pixmap(matrix=fitz.Matrix(scale,scale),alpha=False)
 result=subprocess.run([exe,"stdin","stdout","-l","eng","--psm","11","tsv"],input=pix.tobytes("png"),capture_output=True,timeout=75)
 if result.returncode:raise ValueError("تعذرت قراءة الصورة بمحركOCR")
 words=[]
 for ln in result.stdout.decode("utf-8","replace").splitlines()[1:]:
  a=ln.split("\t")
  if len(a)<12 or not a[11].strip():continue
  try:
   x,y,w,h=map(float,a[6:10]);conf=float(a[10])
  except ValueError:continue
  words.append((x/scale,y/scale,(x+w)/scale,(y+h)/scale,a[11],conf))
 return words
def literal_ocr(raw,page_number,rotation):
 if rotation not in (0,90,180,270):raise ValueError("زاوية القراءة غير صالحة")
 with page_document(raw) as doc:
  if not 1<=page_number<=len(doc):raise ValueError("صفحة غير موجودة")
  page=doc[page_number-1];bounds=fitz.Rect(page.rect)
  if max(bounds.width,bounds.height)>16000:raise ValueError("أبعاد الصفحة كبيرة جدًا")
  page.set_rotation(rotation)
  try:words=ocr_words(page)
  except subprocess.TimeoutExpired as exc:raise ValueError("انتهت مهلة قراءة OCR؛ لم تحفظ أي بيانات") from exc
  except OSError as exc:raise ValueError("تعذر تشغيل محرك OCR؛ لم تحفظ أي بيانات") from exc
  if len(words)>3000:raise ValueError("نتيجة OCR كبيرة جدًا؛ راجع المصدر على أجزاء")
  readings=[]
  for x0,y0,x1,y1,text,confidence in words:
   box=(fitz.Rect(x0,y0,x1,y1)*page.derotation_matrix)&bounds
   if box.is_empty or not str(text).strip():continue
   readings.append({"text":str(text),"bbox":[round(float(v),3) for v in box],"confidence":round(float(confidence),1)})
  return {"page":page_number,"rotation":rotation,"width":bounds.width,"height":bounds.height,
          "readings":readings,"read_only":True}
def extract(raw,page_numbers=None):
 doc=page_document(raw)
 selected=set(page_numbers) if page_numbers is not None else set(range(1,len(doc)+1))
 if not selected or any(not isinstance(n,int) or not 1<=n<=len(doc) for n in selected):raise ValueError('صفحة غير موجودة')
 if len(selected)>40:raise ValueError("قسّم الملف إلى40صفحة أو أقل")
 result=[];pages=[];detected=set();methods=set();accessory_summaries=[];reader_warnings=[];metadata_readings=[]
 import hashlib,time
 sha=hashlib.sha256(raw).hexdigest()
 # Extra reading of scanned pages stops starting after this, inside the caller's timeout (120s + 60s per page).
 scan_deadline=time.monotonic()+60+40*len(selected)
 for pi,page in enumerate(doc):
  if pi+1 not in selected:continue
  if max(page.rect.width,page.rect.height)>16000:raise ValueError("أبعاد الصفحة كبيرة جدًا")
  words=page.get_text("words");method="pdf_text_vector"
  if not words:
   words=ocr_words(page);method="ocr_eng_review"
  else:
   # A text header does not prove that a scanned drawing underneath was read.
   image_area=max((fitz.Rect(i['bbox']).get_area() for i in page.get_image_info()),default=0)
   if image_area>=page.rect.get_area()*.35:
    try:
     scanned=ocr_words(page)
     for w in scanned:
      b=fitz.Rect(w[:4])
      if not any(str(w[4]).strip()==str(n[4]).strip() and (b & fitz.Rect(n[:4])).get_area()>0 for n in words):words.append(w)
     method="pdf_text_vector+ocr_eng_review"
     reader_warnings.append("صفحة "+str(pi+1)+": رسم ممسوح مع نص؛ جمعت قراءة OCR مع النص الأصلي، ويلزم التحقق البصري")
    except ValueError as exc:
     reader_warnings.append("صفحة "+str(pi+1)+": لم تكتمل قراءة الجزء الممسوح؛ "+str(exc))
  methods.add(method);lines=geometry(page,sha)
  pages.append({"page":pi+1,"width":page.rect.width,"height":page.rect.height,"method":method,"cable_line_segments":len(lines),"cable_colors":["red","blue"]})
  for word in words:
   text=str(word[4]);box=[round(float(v),3) for v in word[:4]];detected.update(re.findall(r"(?<!\d)\d{9}(?!\d)",text))
   for m in PATTERN.finditer(text):
    proposal=count_proposal(box,lines) if method.startswith("pdf_text_vector") else None
    result.append({"page":pi+1,"bbox":box,"raw_text":m.group(),"kind":"segment","length":m.group(1) if m.group(1).count(".")<=1 and "+" not in m.group(1) else None,"surface":m.group(2),"cable_count":None,"voltage":None,"milling_extra":None,"tile_type":None,"curb_crossings":None,"method":method,"proposal":proposal,"state":"pending"})
   for m in PIPE.finditer(text):
    result.append({"page":pi+1,"bbox":box,"raw_text":m.group(),"kind":"pipe","length":m.group(1),"surface":None,"cable_count":None,"voltage":None,"method":method,"proposal":{"pipe_count":int(m.group(2)),"pipe_total":str(Decimal(m.group(1))*int(m.group(2))),"diameter":None,"supplier":None},"state":"pending"})
  for block in page.get_text("dict").get("blocks",[]):
   for line in block.get("lines",[]):
    for span in line.get("spans",[]):
     if span.get("color")!=16711680:continue
     m=re.fullmatch(r"(\d+(?:\.\d+)?)\s*M",span["text"].strip())
     if m:result.append({"page":pi+1,"bbox":list(span["bbox"]),"raw_text":span["text"],"kind":"milling_width","length":m.group(1),"method":"pdf_red_dimension","proposal":{"semantics":None,"applies_to":None},"state":"pending"})
  from .asbuilt_segments import enhanced
  previous=[r for r in result if r['page']==pi+1]
  fresh=enhanced(page,previous,sha,pi+1,words)
  # HORUS deviation from the source: a scanned sketch is read again at three turns (scan_reader).
  from .scan_reader import extend as extend_scan
  fresh,scan_notes=extend_scan(page,fresh,sha,pi+1,scan_deadline);reader_warnings.extend(scan_notes)
  from .drawing_layout import regions,contains_box
  metadata_zones=regions(page)
  metadata_readings.extend({**r,'reading_scope':'metadata_not_takeoff'}for r in fresh if contains_box(r['bbox'],metadata_zones))
  fresh=[r for r in fresh if not contains_box(r['bbox'],metadata_zones)]
  text=page.get_text();kv=re.findall(r'(?<![\d.])(\d+(?:\.\d+)?)\s*K\s*V\b',text,re.I)
  voltage='MV' if kv and all(1<float(v)<=36 for v in kv) and not re.search(r'(?:\b|\d)(?:LV|LT)\b',text) and not any(x[2]=='blue' for x in colored_edges(page,sha)) else None
  for r in fresh:
   r['method']+=':display_coordinates_v2'
   if r['kind']=='segment' and voltage:
    r['voltage']=voltage;r.setdefault('proposal',{})['voltage_evidence']={'kv_labels':kv,'page':pi+1,'basis':'single_voltage_page_label','voltage':voltage}
  for r in fresh:
   if r['kind']=='segment' and '+' in r['raw_text']:
    r['length']=None
    r['proposal']=r.get('proposal') or {}
    r['proposal'].setdefault('warnings',[]).append('رمز مركب: لا يثبت طول حفرية؛ راجع أبعاد ونطاق مربع اللحام من الأصل')
  from pathlib import Path
  verified_file=data_path('verified_cable_counts.json')
  verified=json.loads(verified_file.read_text(encoding='utf8')).get(sha,{}) if verified_file.exists() else {}
  for r in fresh:
   evidence=verified.get(r.get('source_id'))
   if evidence and r['kind']=='segment':
    # A visual-review count replaces a sample-majority hint entirely, as the source did with its empty count.
    r['proposal']['geometry_candidate']=r['proposal'].get('cable_count') if r['proposal'].pop('count_basis',None)!='sample_majority' else None
    r['proposal'].update(cable_count=evidence['count'],stable=True,visual_review=evidence,warnings=[w for w in r['proposal'].get('warnings',[]) if 'عدد الخطوط' not in w])
  from .accessory_reader import extract_page
  accessories,totals=extract_page(page,sha,pi+1,words,fresh)
  # A joint or termination read inside the sheet frame (the summary table's «SP 19-500») is metadata, never takeoff.
  metadata_readings.extend({**r,'reading_scope':'metadata_not_takeoff'}for r in accessories if contains_box(r['bbox'],metadata_zones))
  accessories=[r for r in accessories if not contains_box(r['bbox'],metadata_zones)]
  fresh.extend(accessories);accessory_summaries.extend(totals)
  result=[r for r in result if r['page']!=pi+1]+fresh
  if len(result)>3000:raise ValueError("عدد القراءات كبير؛قسّم الرسم للمراجعة")
 from .confirmed_lengths import apply as apply_confirmed_lengths
 apply_confirmed_lengths(sha,result)
 return {"metadata_readings":metadata_readings,"accessory_summaries":accessory_summaries,"pages":pages,"observations":result,"methods":sorted(methods),"detected_work_orders":sorted(detected),"limitations":reader_warnings+["الوسوم والخطوط مقترحات للمراجعة وليست حصرًا معتمدًا","لا تنتقل عروض الكشط تلقائيًا إلى أقرب مسار","عدد الكابلات يحتاج تأكيدًا بصريًا واتصال الخطوط لا يثبت بالأقرب وحده","OCRالحالي إنجليزي للأرقام والرموز؛العربية تحتاج محركًا مناسبًا"]}
