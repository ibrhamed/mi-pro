import sys,math,json
sys.path.insert(0,'.')
from seglib import *
def kinds(d): return ''.join(x[0][0] for x in d['items'])
def pillars(dr):
    return [i for i,d in enumerate(dr) if d['type']=='s' and cn(d['color'])=='blk' and kinds(d)=='ql' and max(d['rect'].width,d['rect'].height)<9]
def rdist(x,y,R): return math.hypot(max(R[0]-x,0,x-R[2]),max(R[1]-y,0,y-R[3]))
def unit(s):
    L=seglen(s); return ((s[2]-s[0])/L,(s[3]-s[1])/L)
def line_dist(x,y,s):
    ux,uy=unit(s); return abs((x-s[0])*uy-(y-s[1])*ux)
def pillar_axis(d):
    q=[it[1] for it in d['items'] if it[0]=='qu'][0]
    a=(q.ur.x-q.ul.x,q.ur.y-q.ul.y); b=(q.ll.x-q.ul.x,q.ll.y-q.ul.y)
    v=a if math.hypot(*a)>=math.hypot(*b) else b
    L=math.hypot(*v); return (v[0]/L,v[1]/L)
def find_wall(R,segs,pidx,axis=None):
    best=None
    for s in segs:
        if s[4]!='blk' or s[6]==pidx or seglen(s)<8: continue
        # wall passes along pillar: both near-touch and the pillar centre within ~2 of line
        cx,cy=(R[0]+R[2])/2,(R[1]+R[3])/2
        if axis is not None:
            u=unit(s)
            if abs(u[0]*axis[0]+u[1]*axis[1])<0.95: continue
        d,t=pt_seg(cx,cy,s)
        if d<3.5 and 0<t<1:
            if best is None or d<best[0]: best=(d,s)
    return best[1] if best else None
def trace_from(P,dr,segs,color='blk',maxseg=7,maxlen=90,TOL=0.55):
    R=list(dr[P]['rect']); wall=find_wall(R,segs,P,pillar_axis(dr[P]))
    cand=[s for s in segs if s[4]==color and s[5]<0.5 and s[6]!=P and seglen(s)>0.2]
    def on_wall(x,y): return wall is not None and line_dist(x,y,wall)<1.3
    def wall_col(s):  # segment lies along wall line
        return wall is not None and on_wall(s[0],s[1]) and on_wall(s[2],s[3]) and seglen(s)>2.0
    cand=[s for s in cand if not wall_col(s)]
    # short perpendicular bars = potential T caps
    bars=[s for s in cand if seglen(s)<6.0]
    longs=[s for s in segs if s[4]=='blk' and s[6]!=P and seglen(s)>8]
    def is_tcap(x,y,prev):
        for b in bars:
            if b is prev: continue
            d,t=pt_seg(x,y,b)
            if d<0.4 and 0.2<t<0.8: return b
        return None
    starts=[]
    for s in cand:
        for a,b in (((s[0],s[1]),(s[2],s[3])),((s[2],s[3]),(s[0],s[1]))):
            if rdist(a[0],a[1],R)<TOL: starts.append((s,a,b))
    results=[]
    def dfs(path,end,total):
        if len(path)>maxseg or total>maxlen: return
        last=path[-1]
        if len(path)>=2 and rdist(end[0],end[1],R)>1.5:
            if on_wall(end[0],end[1]): results.append((path[:],'wall',end)); return
            free=not any((math.hypot(s2[0]-end[0],s2[1]-end[1])<TOL or math.hypot(s2[2]-end[0],s2[3]-end[1])<TOL) for s2 in cand if s2 not in path)
            near=[w for w in longs if w not in path and pt_seg(end[0],end[1],w)[0]<(2.5 if free else 0.8) and 0.0<=pt_seg(end[0],end[1],w)[1]<=1.0]
            if near and (free or len(path)>=3):
                results.append((path[:],'free_end_at_bldg' if free else 'bldg',end))
                if free: return
            cap=is_tcap(end[0],end[1],last)
            if cap: results.append((path[:]+[cap],'tcap',end)); return
        for s in cand:
            if s in path: continue
            for a,b in (((s[0],s[1]),(s[2],s[3])),((s[2],s[3]),(s[0],s[1]))):
                if math.hypot(a[0]-end[0],a[1]-end[1])<TOL:
                    path.append(s); dfs(path,b,total+seglen(s)); path.pop()
    for s,a,b in starts: dfs([s],b,seglen(s))
    PRI={'tcap':0,'wall':1,'free_end_at_bldg':2,'bldg':3}
    results.sort(key=lambda r:(PRI[r[1]],len(r[0]),sum(seglen(x) for x in r[0])))
    return wall,results
