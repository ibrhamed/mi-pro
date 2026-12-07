import pymupdf, re, math, json
COL={(0,0,0):'blk',(0,0,1):'blu',(1,0,0):'red',(1,0,1):'mag',(0,1,0):'grn'}
def cn(c):
    if c is None: return None
    return COL.get(tuple(round(x,3) for x in c),'oth')
def load(pdf):
    doc=pymupdf.open(pdf); p=doc[0]
    dr=p.get_drawings()
    segs=[]  # (x1,y1,x2,y2,color,width,pathidx)
    for i,d in enumerate(dr):
        if d['type'] not in ('s','fs'): continue
        c=cn(d['color']); w=round(d.get('width') or 0,2)
        for it in d['items']:
            k=it[0]
            if k=='l': pts=[it[1],it[2]]
            elif k=='qu': q=it[1]; pts=[q.ul,q.ur,q.lr,q.ll,q.ul]
            elif k=='re': r=it[1]; pts=[r.tl,r.tr,r.br,r.bl,r.tl]
            elif k=='c':
                P0,P1,P2,P3=it[1],it[2],it[3],it[4]; pts=[]
                for t in [j/8 for j in range(9)]:
                    a=(1-t)**3;b=3*(1-t)**2*t;cc=3*(1-t)*t*t;dd=t**3
                    pts.append(pymupdf.Point(a*P0.x+b*P1.x+cc*P2.x+dd*P3.x,a*P0.y+b*P1.y+cc*P2.y+dd*P3.y))
            else: continue
            for a,b in zip(pts,pts[1:]):
                if abs(a.x-b.x)+abs(a.y-b.y)>1e-6: segs.append((a.x,a.y,b.x,b.y,c,w,i))
    spans=[]
    for b in p.get_text('dict')['blocks']:
        for l in b.get('lines',[]):
            for s in l['spans']:
                t=s['text'].strip()
                if t: 
                    x0,y0,x1,y1=s['bbox']; spans.append(dict(t=t,bbox=(x0,y0,x1,y1),c=((x0+x1)/2,(y0+y1)/2),dir=l['dir'],size=s['size']))
    return doc,p,dr,segs,spans
def seglen(s): return math.hypot(s[2]-s[0],s[3]-s[1])
def pt_seg(px,py,s):
    x1,y1,x2,y2=s[:4]; dx,dy=x2-x1,y2-y1; L2=dx*dx+dy*dy
    t=0 if L2==0 else max(0,min(1,((px-x1)*dx+(py-y1)*dy)/L2))
    return math.hypot(px-(x1+t*dx),py-(y1+t*dy)),t
