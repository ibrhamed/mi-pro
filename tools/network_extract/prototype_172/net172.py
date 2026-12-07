"""Prototype: vector As-Built -> cable network graph -> RN-038 terminations.
usage: python -I net172.py <asbuilt.pdf> [horus.json]   (scratch-only, read-only on inputs)"""
import sys,math,json,re,collections,os
sys.path.insert(0,os.path.dirname(os.path.abspath(__file__)))
from seglib import load, cn, seglen, pt_seg
from trace import trace_from, rdist
from runs import components, free_ends
pdf=sys.argv[1]; doc,p,dr,segs,spans=load(pdf)
kinds=lambda d:''.join(x[0][0] for x in d['items'])
# ---- 1. legend: filled swatch bars next to "<n> SQMM" text
legend={}
sq=[s for s in spans if s['t']=='SQMM']
nums=[s for s in spans if re.fullmatch(r'\d{2,3}',s['t'])]
for d in dr:
    if d['type']=='f' and d.get('fill') and max(d['rect'].width,d['rect'].height)>40 and min(d['rect'].width,d['rect'].height)<3:
        R=d['rect']; end=(R.x0+R.x1)/2,R.y1
        n=min(nums,key=lambda s:math.hypot(s['c'][0]-end[0],s['c'][1]-end[1]))
        if math.hypot(n['c'][0]-end[0],n['c'][1]-end[1])<12: legend[cn(d['fill'])]=n['t']+' SQMM'
SIZE={'red':'500','blu':'300','mag':'185','blk':'70'}
# quantities table (text)
qt={k:None for k in ('70LT','185LT','300LT')}
# ---- 2. node symbols
subs=[i for i,d in enumerate(dr) if d['type']=='s' and cn(d['color'])=='blk' and round(d['width'],2)==0.72 and kinds(d)=='q' and max(d['rect'].width,d['rect'].height)<12]
sl=[s for s in spans if re.fullmatch(r'S/\d+',s['t'])]
def subname(i):
    R=dr[i]['rect']; c=((R.x0+R.x1)/2,(R.y0+R.y1)/2)
    return min(sl,key=lambda s:math.hypot(s['c'][0]-c[0],s['c'][1]-c[1]))['t']
pill=[]
for i,d in enumerate(dr):
    if d['type']!='s' or cn(d['color'])!='blk' or round(d['width'],2)!=0.48: continue
    qs=[it[1] for it in d['items'] if it[0]=='qu']
    if len(qs)!=1: continue
    q=qs[0]; a=math.hypot(q.ur.x-q.ul.x,q.ur.y-q.ul.y); b=math.hypot(q.ll.x-q.ul.x,q.ll.y-q.ul.y)
    if 1.5<=max(a,b)<=8 and min(a,b)>0.3 and max(a,b)/min(a,b)>=1.8: pill.append(i)
dots=[i for i,d in enumerate(dr) if d['type']=='s' and kinds(d)=='llllllll' and max(d['rect'].width,d['rect'].height)<2.5]
def endtype(e):
    if any(rdist(e[0],e[1],list(dr[i]['rect']))<1.5 for i in subs): return 'SUBSTATION:'+subname(min(subs,key=lambda i:rdist(e[0],e[1],list(dr[i]['rect']))))
    if any(rdist(e[0],e[1],list(dr[i]['rect']))<1.0 for i in pill): return 'PILLAR'
    if any(rdist(e[0],e[1],list(dr[i]['rect']))<2.0 for i in dots): return 'SP'
    return 'OPEN_END'
def inlegend(s): return (s[0]>613 and s[1]>853) or (s[0]<215 and 500<s[1]<620)
out=dict(pdf=os.path.basename(pdf),legend=legend,nodes=dict(substations=sorted(collections.Counter(subname(i) for i in subs)),substation_boxes=len(subs),pillars=len(pill),sp_dots=len(dots)),runs={},lv_cables={})
# ---- 3. coloured runs (500/300/185)
for col in ('red','blu','mag'):
    cs=[s for s in segs if s[4]==col and s[5]<0.5 and seglen(s)>0.05 and not inlegend(s)]
    comps=components(cs); rr=[]
    for c in comps:
        ends=[endtype(e) for e in free_ends(c)]
        if col=='mag':  # pillar may be off by snapping: nearest pillar within 2.5
            if 'PILLAR' not in ends:   # pillar end hidden by snapping/merging: any vertex of the run inside a pillar box
                pts=[(s[0],s[1]) for s in c]+[(s[2],s[3]) for s in c]
                if any(rdist(x,y,list(dr[i]['rect']))<1.0 for x,y in pts for i in pill): ends=['PILLAR']+[t for t in ends][:1]
        rr.append(dict(ends=ends,geom_units=round(sum(seglen(s) for s in c),1)))
    out['runs'][SIZE[col]]=dict(n=len(comps),end_types=dict(collections.Counter(t.split(':')[0] for r in rr for t in r['ends'])),runs=rr)
# ---- 4. black 70 routes: trace from every pillar (U-detour to wall / T-cap / free end)
lab70=[s for s in spans if s['t']=='70ml']; lab185=[s for s in spans if s['t']=='185ml']
r70=[]
for P in pill:
    wall,res=trace_from(P,dr,segs)
    if not res: continue
    path,kind,end=res[0]
    tag=min((math.hypot(l['c'][0]-end[0],l['c'][1]-end[1]) for l in lab70),default=99)
    r70.append(dict(pillar_bbox=[round(v,1) for v in dr[P]['rect']],far_end=kind,far_end_pt=[round(v,1) for v in end],geom_units=round(sum(seglen(s) for s in path),1),tag70_dist=round(tag,1),segs=[[round(v,2) for v in s[:4]] for s in path]))
out['runs']['70']=dict(n=len(r70),tags_70ml=len(lab70),runs=r70)
# ---- 5. RN-038 terminations: count cable ends at equipment (pillar/substation); open ends = 0
def term(ends): return sum(1 for t in ends if t.startswith(('PILLAR','SUBSTATION')))
t70=sum(1 for r in r70)  # each: pillar end (1) + open far end (0)
t185=sum(term(r['ends']) for r in out['runs']['185']['runs'])
out['lv_cables']={'70':dict(cables=len(r70),open_far_ends=sum(1 for r in r70 if r['far_end']!='equipment'),terminations_RN038=t70),
                  '185':dict(cables=out['runs']['185']['n'],tags_185ml=len(lab185),terminations_RN038=t185),
                  '300':dict(cables=out['runs']['300']['n'],terminations_RN038=sum(term(r['ends']) for r in out['runs']['300']['runs']))}
# ---- 6. quantities table text
txt=' '.join(s['t'] for s in spans)
out['table_text_found']={k:(k in txt) for k in ('70LT','185LT','300LT','7904م','19-500')}
json.dump(out,open(os.path.join(os.path.dirname(os.path.abspath(__file__)),'net172_result.json'),'w',encoding='utf-8'),ensure_ascii=False,indent=1)
print(json.dumps({k:out[k] for k in ('legend','nodes','lv_cables')},ensure_ascii=False,indent=1))
for k in ('500','300','185','70'): print(k,'runs',out['runs'][k]['n'],out['runs'][k].get('end_types',''))
# ---- 7. evidence overlay
import pymupdf
src=pymupdf.open(pdf); src.select([0]); pg=src[0]; pg.set_rotation(0)
for i in pill: pg.draw_rect(dr[i]['rect']+(-1,-1,1,1),color=(0,0.7,0),width=0.6)
for i in subs: pg.draw_rect(dr[i]['rect']+(-1,-1,1,1),color=(0,0.6,0.6),width=0.6)
for r in r70:
    for x1,y1,x2,y2 in r['segs']: pg.draw_line((x1,y1),(x2,y2),color=(1,0.55,0),width=1.3)
    pg.draw_circle(r['far_end_pt'],1.5,color=(0.6,0,0.8),width=0.8)
for r,c in zip(out['runs']['185']['runs'],[None]*99): pass
src.save(os.path.join(os.path.dirname(os.path.abspath(__file__)),'net172_overlay.pdf'))
