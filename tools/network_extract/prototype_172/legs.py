import sys,math,json,re
sys.path.insert(0,'.')
from seglib import *
def ng_labels(spans): return [s for s in spans if re.fullmatch(r'[\d.]+NG',s['t'])]
def leg_labels(leg,ngs,segs,maxd=9):
    x1,y1,x2,y2=leg[:4]; L=math.hypot(x2-x1,y2-y1)
    if L<1.5: return []
    ux,uy=(x2-x1)/L,(y2-y1)/L
    out=[]
    for g in ngs:
        gx,gy=g['c']; dx,dy=g['dir']
        if abs(dx*ux+dy*uy)<0.9: continue
        t=((gx-x1)*ux+(gy-y1)*uy)/L
        d=abs((gx-x1)*uy-(gy-y1)*ux)
        if d>maxd or t<-0.4 or t>1.4: continue
        # nearest other parallel segment (any colour, excluding this leg) on same side, closer than this leg
        closer=[]
        for s in segs:
            if s[4] not in('blk','blu','red','mag') or s[5]>0.5: continue
            l2=seglen(s)
            if l2<1.5: continue
            if abs(((s[2]-s[0])/l2)*ux+((s[3]-s[1])/l2)*uy)<0.97: continue
            ds,ts=pt_seg(gx,gy,s)
            if ds<d-0.5 and 0<ts<1: closer.append((round(ds,1),s[4]))
        out.append(dict(t=g['t'],val=float(g['t'][:-2]),c=[round(v,1) for v in g['c']],d=round(d,1),closer=sorted(closer)[:3]))
    return sorted(out,key=lambda o:o['d'])
