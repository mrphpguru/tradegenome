import csv,json,sys,datetime as D,math
sys.path.insert(0,'/home/user/tg-margin')
from bots.tradegenome_sentinel.options import pricing as PR, charges as CH
IST=D.timezone(D.timedelta(hours=5,minutes=30)); P='/mnt/project-files/'
rows=[]
for r in csv.DictReader(open(P+'nifty_1m_2026-06-17_to_2026-10-26.csv')):
    t=D.datetime.strptime(r['time_ist'],'%Y-%m-%d %H:%M').replace(tzinfo=IST); rows.append([int(t.timestamp()*1000)]+[float(r[k]) for k in('open','high','low','close')])
vix={r['date']:float(r['close']) for r in csv.DictReader(open(P+'india_vix_daily_2026-06-17_to_2026-10-26.csv'))}
day=lambda ms:D.datetime.fromtimestamp(ms/1000,IST).strftime('%Y-%m-%d')
ms=lambda s:int(D.datetime.strptime(s,'%Y-%m-%d %H:%M').replace(tzinfo=IST).timestamp()*1000)
if len(sys.argv)>1:
    c={}
    for x in rows: c[day(x[0])]=x[4]
    print([(k[5:],round(v),vix.get(k)) for k,v in c.items()][-60:]); sys.exit()
O='/home/user/m137/out/'
nif=json.load(open(O+'nifty.json')); base={k:nif[k] for k in('now','view','coach','meta')}
EXP=ms('2026-10-27 15:30'); Q=65; K=22400
px={x[0]:x[4] for x in rows}
fut=lambda t:round((px[t]*math.exp(.065*(EXP-t)/31536e6))*10)/10
put=lambda t:round(PR.b76(px[t]*math.exp(.065*(EXP-t)/31536e6),K,(EXP-t)/31536e6,(vix.get(day(t),14)+1)/100,False)*20)/20
a,z=ms('2026-10-07 10:15'),ms('2026-10-16 15:14'); ts=[t for t in sorted(px) if a<=t<=z and ((t-a)//60000%5==0 or t==z)]
if ts[-1]!=z: z=ts[-1]
F0,F1,P0,P1=fut(a),fut(z),put(a),put(z)
leg=lambda name,cp,role,tag,f:dict(name=name,cp=cp,role=role,tag=tag,qty=Q,again=0,open_ms=a,close_ms=z,open_px=f(a),close_px=f(z),prices=[[t,f(t)] for t in ts],stop=[],why='signal')
legs=[leg('NIFTY future · 27 Oct','future','bought','BOUGHT',fut),leg('22,400 put · 27 Oct','put','hedge','BOUGHT',put)]
seg=json.load(open('/home/user/tg-margin/config/option_charges.json')); names=[k for k in seg.get('segments',seg)]; print(names[:12])
so=next(n for n in names if 'opt' in n.lower() and ('nse' in n.lower() or 'nfo' in n.lower())); sf=next(n for n in names if 'fut' in n.lower() and ('nse' in n.lower() or 'nfo' in n.lower()))
def tot(s,p,sell):
    r=CH.segment_order_inr(s,p,Q,sell,'kotak','2026-10-07'); return r['total'] if isinstance(r,dict) else r
ch=round(tot(sf,F0,False)+tot(sf,F1,True)+tot(so,P0,False)+tot(so,P1,True),2)
gross=(F1-F0+P1-P0)*Q; net=round(gross-ch,2); low=min(ts,key=lambda t:px[t]); print(F0,F1,P0,P1,ch,gross,net,day(low),px[low],put(low),fut(low))
inr=lambda v:f"{'−' if v<0 else '+'}₹{abs(round(v)):,}"
def step(n,t,name,txt,phase,price=None,ring=False): 
    w=D.datetime.fromtimestamp(t/1000,IST); d=dict(n=n,ms=t,at=t,tf='1H',step=name,text=txt,now=txt,phase=phase,ring=ring,pos='below',when=w.strftime('%a %d %b · ')+w.strftime('%I:%M %p').lstrip('0'))
    if price: d['price']=price
    return d
steps=[step(1,a,'Opened',f'Bought the NIFTY future at {F0:,.1f} and a 22,400 put at ₹{P0:.2f} as protection.','entered',px[a]),
 step(2,low,'The put pays back',f'NIFTY fell to {px[low]:,.0f}. The future is at {inr((fut(low)-F0)*Q)}, the put at {inr((put(low)-P0)*Q)}.','entered',px[low]),
 step(3,z,'Result',f'Both legs closed together: future {inr((F1-F0)*Q)}, put {inr((P1-P0)*Q)}, charges −₹{round(ch):,}. In all {inr(net)}.','ended',px[z],True)]
st=dict(strategy='builder',name='Example: future with a put',side='long',tf='1H',tf_ms=3600000,grid_ms=22500000,day_ms=22500000,key='hyb',head='Hybrid · future bought, put as protection',frame=dict(from_ms=a-86400000,to_ms=z),lines=[],touches=[],candles=[],series=[],levels=[dict(kind='entry',price=px[a],from_ms=a,to_ms=z,label=f'Future bought {F0:,.0f}')],path=[],checks=[],facts=[],now=None,steps=steps,boxes=[],charts=[],result=[dict(label='Result',value=inr(net),sub=f'after ₹{round(ch)} charges',tone=1 if net>0 else -1)],phases=['forming','setup','pending','entered','ended'],phase='ended',now_text='',numbered=True,multi=True,
 position=dict(und='NIFTY',lot=1,word='1 lot',legs=legs,start_ms=a,end_ms=z,net_inr=net,charges=ch,limits={}))
m1=[x for x in rows if '2026-09-28'<=day(x[0])<='2026-10-19']
json.dump(dict(m1=m1,h1=[],stories=dict(hyb=st),**base),open(O+'hybrid.json','w'),separators=(',',':'))
# months: a real tested trade
s=json.load(open(P+'rsi_173.json')); s=s.get('story',s); p=s['position']; p.update(und='NIFTY',word='1 lot',limits={},net_inr=s['net_inr'])
for l in p['legs']: l['qty']=p['lot']; l['cp']='put'; l['stop']=[]; l['again']=0; l['why']='roll'
g=sum((1 if l['role']=='sold' else -1)*(l['open_px']-l['close_px'])*l['qty'] for l in p['legs']); p['charges']=round(g-s['net_inr'],2); s['multi']=True
print('months',g,p['charges'],s['net_inr'],[ (x['n'],x['step'],x['key'],x['when']) for x in s['steps']][:40])
h1=[[h['ms'],h['open'],h['high'],h['low'],h['close']] for h in s['hours']]
pre={}
for x in rows:
    if '2026-09-15'<=day(x[0])<=day(h1[0][0]) and x[0]<h1[0][0]:
        k=ms(day(x[0])+' 09:15'); b=k+(x[0]-k)//3600000*3600000; q=pre.setdefault(b,[b]+x[1:]); q[2]=max(q[2],x[2]);q[3]=min(q[3],x[3]);q[4]=x[4]
h1=[pre[k] for k in sorted(pre)]+h1
print(len(h1),day(h1[0][0]),day(h1[-1][0]))
json.dump(dict(m1=[],h1=h1,stories=dict(m173=s),**base),open(O+'months.json','w'),separators=(',',':'))
