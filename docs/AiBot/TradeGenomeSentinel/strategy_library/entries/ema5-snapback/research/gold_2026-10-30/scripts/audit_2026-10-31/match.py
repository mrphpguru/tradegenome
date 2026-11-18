import sys, os; sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from PIL import Image
from m3 import *
img = Image.open(sys.argv[1]).convert("RGB"); W,H = img.size
px = img.load()
ys = {}
for x in range(60, W-50):
    c = [y for y in range(60, int(H*0.85)) if (lambda p: p[2]>200 and p[0]<130 and 120<p[1]<190)(px[x,y])]
    if c: ys[x] = sum(c)/len(c)
xs = sorted(ys); print("blue cols", len(xs), xs[0], xs[-1])
m3, em = load(["2026-10-25","2026-10-26","2026-10-27","2026-10-28","2026-10-29","2026-10-30","2026-10-31"])
E = [float(e) for e in em]
def at(x):
    x0 = int(x); 
    for d in range(0,4):
        if x0+d in ys: return ys[x0+d]
        if x0-d in ys: return ys[x0-d]
    return None
best=[]
for s10 in range(115, 136):
    s = s10/10
    for off in range(0, int(s), 2):
        xr = xs[-1]-off
        pts=[]; k=0
        while xr-k*s > xs[0]:
            pts.append(at(xr-k*s)); k+=1
        n=len(pts)
        for j in range(n, len(E)):
            pr=[(E[j-1-k], pts[k]) for k in range(n) if pts[k] is not None]
            m=len(pr); sx=sum(a for a,_ in pr); sy=sum(b for _,b in pr)
            sxx=sum(a*a for a,_ in pr); sxy=sum(a*b for a,b in pr)
            vx=sxx-sx*sx/m
            if vx<=0: continue
            a=(sxy-sx*sy/m)/vx
            if a>=0: continue
            b=(sy-a*sx)/m
            r=sum((y-(a*x+b))**2 for x,y in pr)/m
            vy=sum((y-sy/m)**2 for _,y in pr)/m
            best.append((r/vy, s, off, j-1, a))
best.sort(); 
for r,s,off,j,a in best[:6]: print(f"{r:.4f} s={s} off={off} last={ist(m3[j][0])} idx={j} px/pt={-a:.1f} rightmost_x={xs[-1]-off}")
