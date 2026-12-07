import sys,math,json,re,collections
sys.path.insert(0,'.')
from seglib import *; from trace import pillars, rdist
def components(cs,TOL=0.6):
    n=len(cs); par=list(range(n))
    def f(i):
        while par[i]!=i: par[i]=par[par[i]]; i=par[i]
        return i
    ends=[((s[0],s[1]),i) for i,s in enumerate(cs)]+[((s[2],s[3]),i) for i,s in enumerate(cs)]
    for a in range(len(ends)):
        for b in range(a+1,len(ends)):
            (p,i),(q,j)=ends[a],ends[b]
            if abs(p[0]-q[0])<TOL and abs(p[1]-q[1])<TOL: par[f(i)]=f(j)
    # also T-joins: endpoint on interior of another seg
    for i,s in enumerate(cs):
        for e in ((s[0],s[1]),(s[2],s[3])):
            for j,t in enumerate(cs):
                if i==j: continue
                d,tt=pt_seg(e[0],e[1],t)
                if d<TOL*0.7: par[f(i)]=f(j)
    g=collections.defaultdict(list)
    for i in range(n): g[f(i)].append(cs[i])
    return list(g.values())
def free_ends(comp,TOL=0.6):
    pts=[]
    for s in comp: pts+= [(s[0],s[1]),(s[2],s[3])]
    out=[]
    for k,p in enumerate(pts):
        cnt=sum(1 for q in pts if abs(p[0]-q[0])<TOL and abs(p[1]-q[1])<TOL)
        onint=any(pt_seg(p[0],p[1],s)[0]<TOL*0.7 and 0.05<pt_seg(p[0],p[1],s)[1]<0.95 for s in comp)
        if cnt==1 and not onint: out.append(p)
    return out
