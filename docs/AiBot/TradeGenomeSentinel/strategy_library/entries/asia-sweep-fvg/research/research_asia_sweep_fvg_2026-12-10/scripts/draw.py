import sys; sys.path.insert(0,'.')
from datetime import date, datetime
import matplotlib; matplotlib.use('Agg')
import matplotlib.pyplot as plt
from matplotlib.patches import Rectangle
from engine import Cfg, Session, _swing, MIN
from load import minutes, COSTS, NY
from engine import trade
bars=minutes('xau'); s=Session(bars, date(2026,3,2)); t=trade(s,Cfg(),*COSTS['xau'])
b=s.b; ext_i,sh,fi,ei=t['sweep_i'],t['shift_i'],t['fill_i'],t['exit_i']
j=next(k for k in range(min(ext_i,sh-2),1,-1) if _swing(b,k,'sell'))
sweep_first=next(i for i in range(s.w0,s.w1) if b[i][2]>s.hi)
a0=s.w0-20; a1=ei+6
X=lambda i: i-a0
lab=lambda i: datetime.fromtimestamp(b[i][0]/1000,NY)
fig,ax=plt.subplots(figsize=(13,7.2),dpi=130)
bg,fg,up,dn='#ffffff','#1a1a1a','#0a7a3a','#b3261e'
for i in range(a0,a1):
    o,h,l,c=b[i][1:]; x=X(i); col=up if c>=o else dn
    ax.plot([x,x],[l,h],color=col,lw=1)
    ax.add_patch(Rectangle((x-0.32,min(o,c)),0.64,max(abs(c-o),0.05),color=col))
n=a1-a0
ax.add_patch(Rectangle((-1,s.lo),X(s.w0)+0.5,s.hi-s.lo,color='#888',alpha=0.10))
ax.axhline(s.hi,color='#555',lw=1.2,ls='--'); 
# FVG
lo_g,hi_g=t['fvg']; fa=next(a for a in range(sh-1,ext_i-1,-1) if b[a][3]>b[a+2][2] and abs(b[a+2][2]-lo_g)<1e-9)
ax.add_patch(Rectangle((X(fa)-0.4,lo_g),X(fi)-X(fa)+0.4,hi_g-lo_g,color='#e0a000',alpha=0.25))
e=t['entry']; sl=t['ext']+0.1; tp=e-3*t['risk']
x0,x1=X(fi),X(ei)
ax.add_patch(Rectangle((x0,e),x1-x0,sl-e,color=dn,alpha=0.12)); ax.add_patch(Rectangle((x0,tp),x1-x0,e-tp,color=up,alpha=0.12))
for y,c,txt in ((e,'#1f5fbf','Entry %.2f'%e),(sl,dn,'SL %.2f'%sl),(tp,up,'TP 3R %.2f'%tp)):
    ax.plot([x0,x1+3],[y,y],color=c,lw=1.6); ax.text(x1+3.3,y,txt,color=c,va='center',fontsize=10,weight='bold')
ax.plot([X(j),X(sh)],[b[j][3]]*2,color='#7a3fbf',lw=1.3,ls=':')
def mark(n_,x,y,txt,tx,ty):
    ax.annotate(f'{n_}  {txt}',(x,y),(tx,ty),fontsize=10.5,ha='center',
        bbox=dict(boxstyle='round,pad=0.3',fc='#fff',ec='#333'),arrowprops=dict(arrowstyle='->',color='#333'))
mark(1,X(s.w0)-12,s.hi,'Box: high and low of the 4H candle\n16:00–20:00 NY (02:30–06:30 IST)',X(s.w0)-12,s.hi+10)
mark(2,X(sweep_first),b[sweep_first][2],'Sweep: price breaks the box high\n→ now look only for a sell',X(sweep_first)-6,s.hi+19)
mark(3,X(sh),b[sh][4],'Shift: a 1M candle closes below\nthe last swing low (dotted)',X(sh)-12,s.hi-14)
mark(4,X(fa)+1,hi_g,'FVG: gap left by the fast drop',X(fa)-9,t['ext']+9)
ax.text(X(ext_i)+0.5,sl+0.6,'SL just above the sweep high',fontsize=9,color=dn)
mark(5,X(fi),e,'Entry: sell limit at the FVG,\nfilled 2 min later',X(fi)+19,t['ext']+9)
mark(6,X(ei),tp,'Target 3R hit 14 min later:\n+2.8R after fees',X(ei)+4,tp-14)
ticks=list(range(0,n,10)); ax.set_xticks(ticks); ax.set_xticklabels([lab(a0+i).strftime('%H:%M')+'\n'+(lab(a0+i).astimezone(__import__('zoneinfo').ZoneInfo('Asia/Kolkata')).strftime('%H:%M IST')) for i in ticks],fontsize=9)
ax.axvline(X(s.w0)-0.5,color='#999',lw=1); ax.text(X(s.w0),s.hi-28,' 20:00 NY: Asia opens, trade window starts',va='bottom',fontsize=9,color='#555')
ax.set_xlim(-1,n+16); ax.set_ylim(s.hi-30,s.hi+26); ax.set_ylabel('Gold (CoinDCX XAU/USDT)')
ax.set_title('Rule 0.1 · Asia sweep → 1M shift + FVG · real trade, gold, Mon 2 Mar 2026 (New York evening = Tue 3 Mar morning IST)',fontsize=12,loc='left')
ax.grid(alpha=0.2); fig.tight_layout(); fig.savefig('../results/rule-0-1-example.png')
print(t['day'],s.hi,s.lo,lab(sweep_first),lab(ext_i),lab(sh),lab(fi),lab(ei),e,sl,tp,t['r'])
