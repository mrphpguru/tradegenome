{
const $=i=>document.getElementById(i),NB='\u2060',R=v=>Math.round(v)
const inr=v=>(R(v)<0?'−'+NB:R(v)>0?'+'+NB:'')+'₹'+Math.abs(R(v)).toLocaleString('en-IN'),col=v=>`<span class="n ${v<-.5?'dn':v>.5?'up':''}">${inr(v)}</span>`,px=v=>`<span class="n">₹${v.toFixed(2)}</span>`,nf=v=>R(v).toLocaleString('en-IN')
const Cap=s=>s[0].toUpperCase()+s.slice(1),MO='Jan Feb Mar Apr May Jun Jul Aug Sep Oct Nov Dec'.split(' '),WD='Sun Mon Tue Wed Thu Fri Sat'.split(' ')
const dn=s=>{const d=new Date(s+'T12:00:00Z');return`${WD[d.getUTCDay()]} ${d.getUTCDate()} ${MO[d.getUTCMonth()]}`}
let D,T,t,tf,mode='st',timer,steps
const TF=[[1,'1m','1 min'],[5,'5m','5 min'],[15,'15m','15 min'],[60,'1H','hour'],[240,'4H','4H'],[0,'1D','day']]
// one candle of the chosen time: [start, width]; candles begin at the market's own opening time
const cell=x=>{const d=Math.floor(x/T.N),k=Math.floor((x-d*T.N)/tf)*tf;return[d*T.N+k,Math.min(tf,T.N-k)]},isD=()=>tf===T.N
const day=x=>Math.min(T.days.length-1,Math.floor(Math.max(0,x-.001)/T.N)),hm=x=>{let m=Math.round(x-day(x)*T.N+T.open);return`${(Math.floor(m/60)+11)%12+1}:${String(m%60).padStart(2,'0')} ${m<720?'AM':'PM'}`}
const S=l=>l.side==='sell'?1:-1,pl=(l,p)=>S(l)*(l.in-p)*l.q,pAt=(l,x)=>{if(x>=l.z)return l.out;let v=l.in;for(const q of l.p){if(q[0]>x)break;v=q[1]}return v}
const sAt=(l,x)=>{let v=l.s[0][1];for(const q of l.s){if(q[0]>x)break;v=q[1]}return v}
const money=x=>{let c=0,o=0;for(const l of T.L)if(x>=l.z)c+=pl(l,l.out);else if(x>=l.a)o+=pl(l,pAt(l,x));return{c,o,t:c+o}}
const uf=v=>v.toLocaleString('en-IN',{minimumFractionDigits:T.dp,maximumFractionDigits:T.dp}),bend=b=>Math.min(b[0]+T.res,(Math.floor(b[0]/T.N)+1)*T.N)
const px0=x=>{let v=T.bars[0][1];for(const b of T.bars){if(b[0]>=x||bend(b)>x+1.1)break;v=b[4]}return v}
const next=l=>T.L.find(y=>y.lane===l.lane&&y.a>=l.z&&y!==l),wait=x=>T.L.filter(l=>l.z<=x&&x<T.end&&next(l)&&next(l).a>x)
function build(){const by=new Map(),add=(x,o)=>{by.has(x)?by.get(x).push(o):by.set(x,[o])}
 const st=T.L.filter(l=>l.a===T.t0);add(T.t0,{h:'The trade starts.',b:st.map(l=>`${l.side==='sell'?'Sold':'Bought'} the ${l.nm.replace('sold ','')} for ${px(l.in)}.`).join(' ')+' '+T.go})
 for(const l of T.L){if(l.a>T.t0){const f=T.L.filter(y=>y.lane===l.lane&&y.z<=l.a).pop();if(!(f&&f.z===l.a))add(l.a,{h:`The ${l.nm} is ${l.side==='sell'?'sold':'bought'} again.`,b:`It came back to ${px(l.in)}, close to the first price.`})}
  if(l.z<T.end){const v=pl(l,l.out),still=T.L.filter(y=>y.a<=l.z&&y.z>l.z),nx=next(l);
   const w={leg_stop:`The ${l.nm} hits its stop.`,target:`The ${l.nm} reaches its profit target.`,at_cost:`The ${l.nm} is back at its start price and closes.`,hedge_roll:`The ${l.nm} ends soon, so a new one takes its place.`,roll:`The ${l.nm} ends soon, so a new one takes its place.`}[l.why]||`The ${l.nm} closes.`
   add(l.z,{h:w,b:`${nx&&nx.a===l.z?'The old '+l.nm:'This leg'} ${v<0?'lost':'made'} ${col(v)}. `+(nx&&nx.a===l.z?'':still.length?`<b>The trade is not over:</b> the ${still.map(y=>y.nm).join(' and the ')} ${still.length>1?'are':'is'} still open.`:nx?`No leg is open now, but <b>the trade is not over:</b> the ${l.nm} is sold again if it comes back.`:'')})}}
 const e=T.L.filter(l=>l.z===T.end);if(!T.live)add(T.end,{h:T.endh,b:e.map(l=>`${Cap(l.nm)}: ${col(pl(l,l.out))}.`).join(' ')+` <b>Now the trade is over: ${col(T.net)}</b> after ${inr(T.ch).replace('+'+NB,'')} charges.`})
 steps=[...by].sort((a,b)=>a[0]-b[0]).map(([m,v])=>({m,h:v.map(y=>y.h).join(' '),b:v.map(y=>y.b).join(' ')}))}
const long=()=>T.days.length>1
function live(x){const o=T.L.filter(l=>l.a<=x&&l.z>x),m=money(x),w=wait(x),d=px0(x)-px0(T.t0),out=[`${T.und} is ${uf(Math.abs(d))}${T.mv} ${d<0?'lower':'higher'} than at the start.`]
 const s=o.map(l=>[l,pl(l,pAt(l,x))]).sort((a,b)=>b[1]-a[1]);const g=s.filter(q=>q[1]>0),b=s.filter(q=>q[1]<0)
 if(g.length)out.push(`The ${g[0][0].nm} helps most: ${col(g[0][1])}.`);if(b.length)out.push(`The ${b[b.length-1][0].nm} costs you ${col(b[b.length-1][1])}.`)
 if(w.length)out.push(`The ${w[0].nm} waits to be ${w[0].side==='sell'?'sold':'bought'} again.`);return out.join(' ')}
function range(){const pw=W-G,fit=Math.floor(pw/(W>600?7:5)),all=T.days.length*T.N
 if(!long())return[Math.max(0,T.t0-Math.max(10,tf*8)),Math.min(T.N,T.end+Math.max(8,tf*2))]
 const span=fit*tf*T.N/(Math.ceil(T.N/tf)*tf);if(span>=all*.8)return[0,all]
 const a=cell(Math.max(0,Math.min(all-span,t-span*.8)))[0];return[a,a+span]}
function lanes(){const names=[...new Set(T.L.map(l=>l.lane))];$('lanes').innerHTML=`<div class="ln"><div class="row"><h3>${T.und}</h3><b class="n" id="vp"></b></div><p id="sp"></p></div><svg id="gp"></svg>`+names.map((n,i)=>`<div class="ln leg" id="l${i}"><div class="row"><h3 id="h${i}">${n}</h3><b id="v${i}"></b></div><p id="s${i}"></p></div><svg class="leg" id="g${i}"></svg>`).join('')+`<div class="ln leg"><div class="row"><h3>All legs together</h3><b id="vt2"></b></div><p>The trade ends only when the last leg is closed.</p></div><svg class="leg" id="gt"></svg><svg id="gx"></svg>`;return names}
let names
const P=(id,h,inner)=>{const s=$(id);s.setAttribute('height',h);s.setAttribute('viewBox',`0 0 ${W} ${h}`);s.innerHTML=inner};let W=360
const G=52
function paint(){const over=t>=T.end&&!T.live,m=money(t),[a,b]=range(),pw=W-G,X=x=>(Math.max(a,Math.min(b,x))-a)/(b-a)*pw,k=steps.reduce((r,s,i)=>s.m<=t?i:r,0),s=steps[k],near=y=>y.m<=t&&day(y.m)===day(t)&&(isD()||y.m===s.m||t-y.m<tf),hit=near(s)&&(isD()||t-s.m<tf)
 const o=T.L.filter(l=>l.a<=t&&l.z>t).length,w=wait(t).length
 $('chip').className='chip'+(over?' over':!o?' wait':'');$('chip').textContent=over?'Trade over':o?`${o} leg${o>1?'s':''} open`:'Waiting'
 $('when').textContent=(long()?`Day ${day(t)+1}${isD()?' of '+T.days.length:''} · `:'')+dn(T.days[day(t)])+(isD()?'':', '+hm(t))
 $('tl').textContent=over?'Result after charges':'Total before charges';$('tot').innerHTML=col(over?T.net:m.t)
 $('st').classList.toggle('hit',hit);$('say').innerHTML=hit?steps.filter(near).map(y=>`<b>${y.h}</b> ${y.b}`).join(' '):live(t)
 $('split').innerHTML=over?`<span>All legs<b>${col(m.t)}</b></span><i>−</i><span>Charges<b class="n">₹${nf(T.ch)}</b></span><i>=</i><span>Result<b>${col(T.net)}</b></span>`:`<span>Closed legs<b>${col(m.c)}</b></span><i>+</i><span>Open legs<b>${col(m.o)}</b></span><i>=</i><span>Together<b>${col(m.t)}</b></span>`
 const ev=steps.filter(y=>y.m<=t&&y.m>=a&&y.m<=b).map(y=>`<line x1="${X(y.m)}" x2="${X(y.m)}" y1="0" y2="600" stroke="var(--rule2)"/>`).join('')
 const full=b-a>=T.days.length*T.N-1&&long()
 const now=`<line x1="${X(t)}" x2="${X(t)}" y1="0" y2="600" stroke="var(--acc)" stroke-dasharray="2 3"/>`
 // price
 {const bs=[];for(const q of T.bars){if(q[0]<a||q[0]>=b||q[0]>=t||bend(q)>t+1.1)continue;const[c,w]=cell(q[0]),z=bs[bs.length-1];z&&z[0]===c?(z[2]=Math.max(z[2],q[2]),z[3]=Math.min(z[3],q[3]),z[4]=q[4]):bs.push([c,q[1],q[2],q[3],q[4],w])}
  const act=T.L.filter(l=>l.a<=t&&l.z>t&&l.k);const p0=px0(t);let lo=bs.length?Math.min(...bs.map(x=>x[3])):p0*.99,hi=bs.length?Math.max(...bs.map(x=>x[2])):p0*1.01;const ks=mode==='an'?[]:[...new Map((act.length?act:mode==='tr'?[]:T.L.filter(l=>l.k)).map(l=>[l.k+l.cp+l.side,l])).values()]
  const lvl=mode==='an'?levels():[];for(const[,v]of lvl)if(Math.abs(v-p0)<(hi-lo)*2){lo=Math.min(lo,v);hi=Math.max(hi,v)}
  const sp=(hi-lo)||1;for(const l of ks){if(l.side==='sell'&&(l.k<lo?lo-l.k:l.k-hi)<sp*(mode==='tr'?6:full?3:1.2)){lo=Math.min(lo,l.k);hi=Math.max(hi,l.k)}}const pd=(hi-lo)*.09;lo-=pd;hi+=pd;const H=mode==='st'?(innerWidth>=960?230:150):innerWidth>=960?460:300,Y=v=>8+(hi-v)/(hi-lo)*(H-14);let g=''
  const sc=ks.filter(l=>l.side==='sell'&&l.cp==='CE').map(l=>l.k),pc=ks.filter(l=>l.side==='sell'&&l.cp==='PE').map(l=>l.k),top=sc.length?Math.min(...sc):hi,bot=pc.length?Math.max(...pc):lo
  if(T.band&&(sc.length||pc.length)&&top>bot)g+=`<rect x="0" width="${pw}" y="${Y(Math.min(top,hi))}" height="${Math.max(0,Y(Math.max(bot,lo))-Y(Math.min(top,hi)))}" fill="var(--safe)"/>`
  g+=mode==='an'?'':ev;if(!full||pw/T.days.length>40)for(let d=Math.ceil(a/T.N);d*T.N<b;d++)if(d)g+=`<line x1="${X(d*T.N)}" x2="${X(d*T.N)}" y1="0" y2="600" stroke="var(--rule)"/>`;for(const q of bs){const cw=pw*q[5]/(b-a),x=(q[0]+q[5]/2-a)/(b-a)*pw,c=q[4]>=q[1]?'var(--go)':'var(--stop)';g+=`<line x1="${x}" x2="${x}" y1="${Y(q[2])}" y2="${Y(q[3])}" stroke="${c}"/><rect x="${x-Math.min(7,cw*.33)}" width="${Math.max(1.4,Math.min(14,cw*.66))}" y="${Math.min(Y(q[1]),Y(q[4]))}" height="${Math.max(1.4,Math.abs(Y(q[1])-Y(q[4])))}" fill="${c}"/>`}
  const cl=bs.length?bs[bs.length-1][4]:px0(t),tg=[[Y(cl),uf(cl),1]];const seen={},ly=[];for(const[n,v]of lvl)if(v>lo&&v<hi){const yy=Y(v)+(/high/.test(n)?-4:12),fr=ly.every(q=>Math.abs(q-yy)>12);if(fr)ly.push(yy);g+=`<line x1="0" x2="${pw}" y1="${Y(v)}" y2="${Y(v)}" stroke="var(--ink3)" stroke-dasharray="3 4"/>${fr?`<text x="4" y="${yy}" fill="var(--ink2)" stroke="var(--s1)" stroke-width="3" paint-order="stroke">${n}</text>`:''}`;tg.push([Y(v),uf(v),0])}
  for(const l of ks){if(l.side!=='sell'||l.k<lo||l.k>hi||seen[l.k])continue;seen[l.k]=1;g+=`<line x1="0" x2="${pw}" y1="${Y(l.k)}" y2="${Y(l.k)}" stroke="var(--ink2)" stroke-dasharray="5 4"/>`;tg.push([Y(l.k),nf(l.k),0])}
  tg.sort((p,q)=>p[0]-q[0]);for(let i=1;i<tg.length;i++)if(tg[i][0]-tg[i-1][0]<16)tg[i][0]=tg[i-1][0]+16
  g+=now+tg.map(([y,s,f])=>`${f?`<rect x="${pw+3}" y="${y-8}" width="${G-4}" height="16" rx="3" fill="var(--ink)"/>`:''}<text x="${pw+7}" y="${y+4}" fill="${f?'var(--bg)':'var(--ink2)'}">${s}</text>`).join('');P('gp',H,g);$('vp').textContent=uf(px0(t));$('sp').textContent=mode==='an'?'Prices only. Your trades are not drawn here.':mode==='tr'&&!act.length?'No leg is open now':T.zone}
 if(mode==='an'){analysis();axis(a,b,pw,X);dock();return}if(mode==='tr'){trading(over,m,w);axis(a,b,pw,X);dock();return}
 // legs in money, one scale
 const dat=names.map(n=>T.L.filter(l=>l.lane===n)),pts=l=>{const e=Math.min(t,l.z),r=[[Math.max(l.a,a),pl(l,pAt(l,Math.max(l.a,a)))]];const g=(b-a)/pw*2;let lx=-1e9;for(const q of l.p)if(q[0]>r[0][0]&&q[0]<e&&q[0]<=b){if(q[0]-lx<g)continue;lx=q[0];r.push([q[0],pl(l,q[1])])}r.push([e,pl(l,pAt(l,e))]);return r}
 const rg=dat.map(ls=>{let lo=0,hi=0;for(const l of ls){if(l.a>b||l.z<a)continue;for(const q of l.p)if(q[0]>=a&&q[0]<=b){const v=pl(l,q[1]);lo=Math.min(lo,v);hi=Math.max(hi,v)}for(const q of l.s)lo=Math.min(lo,pl(l,q[1]));const v=pl(l,l.out);if(l.z>=a&&l.z<=b){lo=Math.min(lo,v);hi=Math.max(hi,v)}}return[lo,hi]}),sum=rg.reduce((s,q)=>s+q[1]-q[0],0)||1,bud=(innerWidth>=960?90:62)*names.length
 dat.forEach((ls,i)=>{const[lo,hi]=rg[i],H=Math.max(44,Math.min(150,(hi-lo)/sum*bud))+22,sc=Math.min(bud/sum,(H-22)/((hi-lo)||1)),Y=v=>11+(hi-v)*sc+((H-22)-(hi-lo)*sc)/2;let stl=null,g=ev+`<line x1="0" x2="${pw}" y1="${Y(0)}" y2="${Y(0)}" stroke="var(--ink3)"/>`,last
  for(const l of ls){if(l.a>t||l.a>b||l.z<a)continue;last=l;const q=pts(l),v=pl(l,pAt(l,t)),d=q.map((p,j)=>{const x=X(p[0]);return(j?`H${x}V`:`M${x} `)+Y(p[1])}).join(''),id=`c${i}_${T.L.indexOf(l)}`
   g+=`<clipPath id="${id}u"><rect x="0" y="0" width="${pw}" height="${Y(0)}"/></clipPath><clipPath id="${id}d"><rect x="0" y="${Y(0)}" width="${pw}" height="${H}"/></clipPath>`
   for(const[c,f]of[['u','go'],['d','stop']])g+=`<path d="${d}V${Y(0)}H${X(q[0][0])}Z" fill="var(--${f})" opacity=".28" clip-path="url(#${id}${c})"/>`
   if(t<l.z&&l.s.length){const sv=pl(l,sAt(l,t)),sy=Y(sv);if(sy>2&&sy<H-2){g+=`<line x1="${X(l.a)}" x2="${pw}" y1="${sy}" y2="${sy}" stroke="var(--stop)" stroke-dasharray="5 3"/>`;stl=sy}}
   g+=`<path d="${d}" fill="none" stroke="var(--ink)" stroke-width="2" stroke-linejoin="round"/>`
   if(l.a>=a&&l.a>T.t0)g+=`<line x1="${X(l.a)}" x2="${X(l.a)}" y1="${Y(0)-12}" y2="${Y(0)+12}" stroke="var(--ink)" stroke-width="2"/>`
   const ex=X(Math.min(t,l.z)),ey=Y(v);if(t>=l.z&&l.z<=b){const nx=next(l),c=v<0?'stop':'go';g+=`<circle cx="${Math.max(9,Math.min(pw-9,ex))}" cy="${ey}" r="9" fill="var(--${c})"/><text x="${Math.max(9,Math.min(pw-9,ex))}" y="${ey+4}" text-anchor="middle" fill="var(--bg)" font-weight="700">${nx&&nx.a===l.z?'↻':v<0?'✕':'✓'}</text>`
     const wd=ex-X(Math.max(a,l.a)),tx=inr(v);if(wd>120&&Math.abs(v)>100)g+=`<text x="${ex-14}" y="${Math.max(12,Math.min(H-4,Y(0)+(v<0?-6:14)))}" text-anchor="end" fill="var(--ink2)" stroke="var(--s1)" stroke-width="4" paint-order="stroke">${tx}</text>`}else g+=`<circle cx="${ex}" cy="${ey}" r="4" fill="var(--ink)"/>`}
  if(last&&t>last.z&&next(last)&&next(last).a>t||0)g+=`<path d="M${X(last.z)+12} ${Y(0)}H${X(t)}" stroke="var(--s1)" stroke-width="3"/><path d="M${X(last.z)+12} ${Y(0)}H${X(t)}" stroke="var(--ink2)" stroke-width="2" stroke-dasharray="1 5" stroke-linecap="round"/><text x="${(X(last.z)+X(t))/2+6}" y="${Y(0)-6}" text-anchor="middle" fill="var(--ink2)">${X(t)-X(last.z)>50?'waits':''}</text>`
  g+=now+``+(stl!==null?`<text x="${pw+7}" y="${stl+4}" fill="var(--stop)">stop</text>`:'')+(stl!==null&&Math.abs(stl-Y(0))<13?'':`<text x="${pw+7}" y="${Y(0)+4}" fill="var(--ink2)">start</text>`);P('g'+i,H,g)
  const all=ls.filter(l=>l.a<=t),tt=all.reduce((r,l)=>r+pl(l,pAt(l,t)),0),c=all[all.length-1];$('v'+i).innerHTML=all.length?col(tt):'';const op=c&&t<c.z,p=c&&pAt(c,t),nx=c&&next(c),l=c||ls[0]
  $('l'+i).classList.toggle('off',!op);$('s'+i).innerHTML=!c?'Not open yet':(l.side==='sell'?'Sold':'Bought')+` ${l.lbl} at ${px(l.in)}, `+(op?`now ${px(p)}`+(l.s.length?`, stop ${px(sAt(l,t))}`:''):`closed at ${px(l.out)}`+(nx&&!over&&nx.a>t?'. Waits to enter again':''))+'';$('h'+i).textContent=names[i]+(all.length>1?`, leg ${all.length}`:'')})
 // total
 {const xs=new Set([a,b,T.t0,T.end]);T.L.forEach(l=>{xs.add(l.a);xs.add(l.z);l.p.forEach(q=>xs.add(q[0]))});const g0=(b-a)/pw*2;let lx=-1e9;const ser=[...xs].sort((p,q)=>p-q).filter(x=>x>=Math.max(a,T.t0)&&x<=Math.min(b,T.end)).filter(x=>{if(x-lx<g0&&!steps.some(s=>s.m===x))return 0;lx=x;return 1}).map(x=>[x,money(x).t,money(x).c]);const vs=ser.flatMap(q=>[q[1],q[2]]).concat(0),lo=Math.min(...vs),hi=Math.max(...vs),H=innerWidth>=960?110:78,Y=v=>7+(hi-v)/((hi-lo)||1)*(H-14),vis=ser.filter(q=>q[0]<=t);vis.push([t,m.t,m.c]);const d=vis.map((q,j)=>(j?`H${X(q[0])}V`:`M${X(q[0])} `)+Y(q[1])).join('');let g=ev+`<line x1="0" x2="${pw}" y1="${Y(0)}" y2="${Y(0)}" stroke="var(--ink3)"/>`
  for(const[c,f,y,h]of[['tu','go',0,Y(0)],['td','stop',Y(0),H]])g+=`<clipPath id="${c}"><rect x="0" y="${y}" width="${pw}" height="${h}"/></clipPath><path d="${d}V${Y(0)}H${X(vis[0][0])}Z" fill="var(--${f})" opacity=".28" clip-path="url(#${c})"/>`
  g+=`<path d="${d}" fill="none" stroke="var(--ink)" stroke-width="2.5" stroke-linejoin="round"/><circle cx="${X(t)}" cy="${Y(m.t)}" r="4.5" fill="var(--ink)"/>`+now+`<text x="${pw+7}" y="${Y(0)+4}" fill="var(--ink2)">₹0</text>`;P('gt',H,g);$('vt2').innerHTML=col(m.t)}
 axis(a,b,pw,X)
 $('di').querySelectorAll('button').forEach(e=>{const x=+e.dataset.m;e.classList.toggle('later',x>t);const cu=e.dataset.k==='s'?x===s.m:0;cu?e.setAttribute('aria-current','step'):e.removeAttribute('aria-current')})
 $('sw').hidden=!over;$('nx').hidden=!(T.live&&t>=T.end);$('nxt').textContent=T.next||'';dock()}
function axis(a,b,pw,X){let g='',last=-99;const put=(x,s)=>{if(x-last<62||x>pw-20)return;last=x;g+=`<text x="${x+2}" y="13" fill="var(--ink2)">${s}</text>`},dw=pw*T.N/(b-a)
 if(dw<130)for(let d=Math.ceil(a/T.N);d*T.N<b;d++)put(X(d*T.N),dn(T.days[d]).slice(4))
 else{const st=[5,15,30,60,120,180].find(q=>q/(b-a)*pw>=64)||240;for(let x=Math.ceil((a+T.open%st)/st)*st-T.open%st;x<b;x+=st)put(X(x),long()&&x%T.N<st&&T.N%st+1?(x%T.N<1?dn(T.days[Math.round(x/T.N)]).slice(4):hm(x+.002).replace(':00 ',' ')):hm(x+.002).replace(':00 ',' '))}
 P('gx',20,g)}
function dock(){$('play').textContent=timer?'❚❚ Pause':t>=T.end?'↻ Again':'▶ Play';$('ps').disabled=$('pc').disabled=t<=T.t0;$('ns').disabled=$('nc').disabled=t>=T.end
 document.querySelectorAll('.u').forEach(e=>e.textContent=TF.find(q=>(q[0]||T.N)===tf)[2]);$('vw').querySelectorAll('button').forEach(e=>e.setAttribute('aria-pressed',(+e.dataset.v||T.N)===tf));$('vs').querySelectorAll('button').forEach(e=>e.setAttribute('aria-pressed',e.dataset.v===mode));$('rg').max=T.end-T.t0;$('rg').value=t-T.t0;$('rg').setAttribute('aria-valuetext',$('when').textContent)}
// Analysis: the market only
const dayHL=(k,x)=>{let h=-1e9,l=1e9,c=null;for(const q of T.bars)if(q[0]>=k*T.N&&q[0]<(k+1)*T.N&&(q[0]<x)&&bend(q)<=x+1.1){h=Math.max(h,q[2]);l=Math.min(l,q[3]);c=q[4]}return c===null?null:[T.days[k],h,l,c]}
const past=()=>[...(T.prev||[]),...T.days.slice(0,day(t)).map((d,k)=>dayHL(k,1e9))].slice(-5)
function levels(){const p=past(),y=p[p.length-1],d=dayHL(day(t),t),o=[];if(d)o.push(["Today's high",d[1]],["Today's low",d[2]]);if(y)o.push([`Previous high`,y[1]],['Previous low',y[2]]);if(p.length>2)o.push([`${p.length}-day high`,Math.max(...p.map(q=>q[1]))],[`${p.length}-day low`,Math.min(...p.map(q=>q[2]))]);const seen=new Set;return o.filter(q=>!seen.has(q[1])&&seen.add(q[1]))}
function analysis(){const now=px0(t),p=past(),y=p[p.length-1],d=dayHL(day(t),t),lv=levels(),pt=T.mv||' rupees',o=T.L.some(l=>l.a<=t&&l.z>t)
 $('mw').textContent=dn(T.days[day(t)])+(isD()?'':', '+hm(t));$('mn').textContent=T.und;$('mp').textContent=uf(now);const ch=y?now-y[3]:0
 const pos=!y?'':now>y[1]?' It is above the previous day\'s high.':now<y[2]?' It is below the previous day\'s low.':' It is inside the previous day\'s range.'
 $('ms').innerHTML=(y?`${T.und} is <b class="${ch<0?'dn':'up'}">${uf(Math.abs(ch))}${T.mv} ${ch<0?'lower':'higher'}</b> than the previous close.${pos}`:'This is the first day in the drawing, so there is no earlier day to compare with.')
 $('mt').textContent=o?'A trade is open here: see it in Trading':'No trade is open: see the last Story';$('mt').onclick=()=>show(o?'tr':'st')
 const row=[...lv.map(q=>[q[0],q[1],0]),['Price now',now,1]].sort((a,b)=>b[1]-a[1]);$('lt').innerHTML=row.map(([n,v,c])=>`<tr class="${c?'now':''}"><td>${n}</td><td class="n">${uf(v)}</td><td class="n">${c?'':uf(Math.abs(v-now))+(v>=now?' above':' below')}</td></tr>`).join('')
 const rs=[...p,...(d?[d]:[])].map(q=>[q[0],q[1]-q[2]]),mx=Math.max(1e-9,...rs.map(q=>q[1])),av=p.length?p.reduce((s,q)=>s+q[1]-q[2],0)/p.length:0,td=d?d[1]-d[2]:0
 $('rt').textContent=(d?`Today, from low to high: ${uf(td)}${pt}.`:'Today has no candle yet.')+(p.length>1?` An average day (last ${p.length} days): ${uf(av)}${pt}.`:'')
 $('rb').innerHTML=rs.map((q,i)=>`<div class="rb ${d&&i===rs.length-1?'now':''}"><span>${dn(q[0])}</span><span><i style="width:${q[1]/mx*100}%"></i></span><span class="n">${uf(q[1])}</span></div>`).join('')}
// Trading: only what is open now
function trading(over,m,w){const now=px0(t),o=T.L.filter(l=>l.a<=t&&l.z>t),sd=o.filter(l=>l.side==='sell'&&l.k),ws=wait(t);
 $('say').innerHTML=over?'Every leg is closed. Nothing is open now.':(sd.length?`${T.und} is `+sd.map(l=>`<b>${uf(Math.abs(l.k-now))}${T.mv} ${now<l.k?'below':'above'}</b> your ${nf(l.k)} ${l.cp==='CE'?'call':'put'}`).join(' and ')+'.':'No leg is open.')+(ws.length?` The ${ws.map(l=>l.nm).join(' and the ')} waits to be sold again near ${px(T.L.find(l=>l.lane===ws[0].lane).in)}.`:'');$('st').classList.remove('hit')
 $('po').innerHTML=(over?`<div class="po"><h3>Nothing is open</h3><p>The last trade ended with ${col(T.net)}. The next one shows here by itself.</p><button class="go" id="bk">Show it while it was open</button></div>`:'')+o.map(l=>{const p=pAt(l,t),stp=l.s.length?sAt(l,t):0,tg=T.tg?l.in*T.tg:0,lo=tg||Math.min(p,l.in*2-stp),f=stp?Math.max(2,Math.min(98,p<=l.in?(p-lo)/((l.in-lo)||1)*50:50+(p-l.in)/((stp-l.in)||1)*50)):0
  return`<div class="po"><div class="row"><h3>${l.side==='sell'?'Sold':'Bought'} ${l.lbl.replace(/^([\d,]+)/,`$1 ${l.cp==='CE'?'call':'put'}`)}</h3><b>${col(pl(l,p))}</b></div><p>${l.side==='sell'?'Sold':'Bought'} at ${px(l.in)}, now ${px(p)}, ${l.q} units${l.side==='buy'?'. This is the insurance':''}</p>${stp?`<div class="tk"><i style="left:${f}%"></i></div><div class="tl"><span>${tg?'target '+px(tg):'cheaper is good'}</span><span>stop ${px(stp)}</span></div>`:l.side==='sell'?'<p>No price stop. The RSI signal closes it.</p>':''}</div>`}).join('')+(over?'':ws.map(l=>`<div class="po"><div class="row"><h3>${Cap(l.nm)} waits</h3><b>${col(T.L.filter(y=>y.lane===l.lane&&y.z<=t).reduce((s,y)=>s+pl(y,y.out),0))}</b></div><p>Closed so far. It is sold again if its price comes back.</p></div>`).join(''))
 if(over)$('bk').onclick=()=>{stop();go((T.t0+steps[steps.length-2].m)/2)}
 $('cl').hidden=over;$('cu').innerHTML=T.closes.map(x=>`<li>${x}</li>`).join('');const L=T.lim;$('mm').innerHTML=L?`<div class="tk" style="background:linear-gradient(90deg,var(--stop),var(--rule2) ${-L[0]/(L[1]-L[0])*100}%,var(--go))"><i style="left:${Math.max(1,Math.min(99,(m.t-L[0])/(L[1]-L[0])*100))}%"></i></div><div class="tl" style="margin-bottom:.625rem"><span>${inr(L[0])}</span><span>now ${col(m.t)}</span><span>${inr(L[1])}</span></div>`:''}
const head=()=>$('h').textContent=mode==='an'?(T.mk||T.und):T.title
function show(v){stop();mode=v;document.body.dataset.v=v;head();paint()}
function diary(){const it=[],add=(m,w,x,v,k)=>it.push(`<li><button data-m="${m}" data-k="${k}"><span class="w">${w}</span><span class="x">${x}</span><span>${v===null?'':col(v)}</span></button></li>`)
 if(!long())steps.forEach(s=>add(s.m,hm(s.m),`${s.h}<small>${s.b.split('<b>The trade is not over')[0]}</small>`,null,'s'));else{let wk=null,prev=0,q=0,qs=0,qm=0;const flush=()=>{if(q)add(qm,`${q} day${q>1?'s':''}`,`${q>1?'Quiet days':'A quiet day'}, no leg changed.`,qs,'q');q=qs=0}
  T.days.forEach((d,i)=>{const e=Math.min(T.end,(i+1)*T.N);if(e<T.t0)return;const v=e>=T.end&&!T.live?T.net:money(e).t,dv=v-prev;prev=v;const w=Math.floor((Date.parse(d)/864e5+3)/7),k=steps.filter(s=>day(s.m)===i);if(w!==wk){flush();wk=w;const E=T.days.filter(y=>Math.floor((Date.parse(y)/864e5+3)/7)===w).pop(),em=Math.min(T.end,(T.days.indexOf(E)+1)*T.N);it.push(`<li class="wk"><span>Week ${1+Math.round((w-Math.floor((Date.parse(T.days[0])/864e5+3)/7)))}</span><span>trade at ${col(em>=T.end&&!T.live?T.net:money(em).t)}</span></li>`)}
   if(k.length){flush();add(k[k.length-1].m,dn(d),k.map(s=>s.h).join(' ')+`<small>${k.length>0?k.map(s=>s.b.split('<b>The trade is not over')[0]).join(' '):''}</small>`,dv,'s')}else if(Math.abs(dv)>T.bigd){flush();add(e,dn(d),`${dv>0?'A good day.':'A hard day.'} ${T.und} moved ${uf(Math.abs(px0(e)-px0(i*T.N)))}${T.mv}.`,dv,'q')}else{q++;qs+=dv;qm=e}});flush()}
 $('di').innerHTML=it.join('')
 $('sum').innerHTML=(T.live?[]:T.L).map(l=>`<tr><td>${Cap(l.nm)}${T.L.some(y=>y.lane===l.lane&&y.a<l.a&&y.nm===l.nm)?', second time':''}<small>${l.side==='sell'?'Sold':'Bought'} at ₹${l.in.toFixed(2)}, closed at ₹${l.out.toFixed(2)} · ${l.q} units</small></td><td>${col(pl(l,l.out))}</td></tr>`).join('')+`<tr><td>Charges</td><td>${col(-T.ch)}</td></tr><tr><td>Result of the trade</td><td>${col(T.net)}</td></tr>`}
const stop=()=>{clearInterval(timer);timer=null}
function go(x){t=Math.max(T.t0,Math.min(T.end,x));paint()}
const fwd=()=>{const[c,w]=cell(t+1e-6);let x=c+w;if(!isD()){const s=steps.find(s=>s.m>t&&s.m<x);if(s)x=s.m}return Math.min(T.end,x)},back=()=>Math.max(T.t0,cell(Math.max(0,t-1e-3))[0])
function play(){if(timer){stop();paint();return}if(t>=T.end)t=T.t0;let hold=0;if(innerWidth<960)scrollTo({top:$('st').offsetTop-6,behavior:'smooth'});timer=setInterval(()=>{if(hold-->0)return;const o=t;go(fwd());if(t>=T.end){stop();paint();return}if(steps.some(s=>s.m>o&&s.m<=t))hold=isD()?3:tf>=60?5:9},isD()?700:tf>=60?350:130);paint()}
function load(i,at){stop();T=D[i];tf=T.tf;$('tn').hidden=true;$('vw').innerHTML=TF.map(q=>`<button data-v="${q[0]}"${q[0]&&q[0]<T.res?' data-no':''}>${q[1]}</button>`).join('');t=T.t0;build();names=lanes();head();$('bet').textContent=T.bet;$('src').textContent=T.src;diary();$('pick').querySelectorAll('button').forEach((b,j)=>b.setAttribute('aria-pressed',j===i));W=$('gp').clientWidth||360;go(at??T.show??T.t0)}
$('play').onclick=play;$('nc').onclick=()=>{stop();go(fwd())};$('pc').onclick=()=>{stop();go(back())};$('ns').onclick=()=>{stop();go((steps.find(s=>s.m>t)||{m:T.end}).m)};$('ps').onclick=()=>{stop();go((steps.filter(s=>s.m<t).pop()||{m:T.t0}).m)}
$('rg').oninput=e=>{stop();go(T.t0+ +e.target.value)};$('vw').onclick=e=>{const b=e.target.closest('button');if(!b)return;const no='no'in b.dataset;$('tn').hidden=!no;$('tn').textContent=no?'This picture holds hourly NIFTY prices for this trade. In Sentinel 1m, 5m and 15m work here too.':'';if(!no){stop();tf=+b.dataset.v||T.N;paint()}};$('vs').onclick=e=>{const b=e.target.closest('button');if(b)show(b.dataset.v)}
$('di').onclick=e=>{const b=e.target.closest('button');if(!b)return;stop();go(+b.dataset.m);if(innerWidth<960)scrollTo({top:$('st').offsetTop-8,behavior:'smooth'})}
$('pick').onclick=e=>{const b=e.target.closest('button');if(b)load(+b.dataset.i)}
fetch('data.json').then(r=>{if(!r.ok)throw 0;return r.json()}).then(j=>{D=j;$('pick').innerHTML=D.map((x,i)=>`<button data-i="${i}">${x.tab}<small>${x.sub}</small></button>`).join('');document.body.dataset.v=mode;load(+new URLSearchParams(location.search).get('t')||0);const ro=new ResizeObserver(()=>{const w=$('gp').clientWidth;if(w&&w!==W){W=w;paint()}});ro.observe($('lanes'));window.dbg={load,go,v:x=>{tf=x||T.N;paint()},show,get T(){return T},get steps(){return steps},get t(){return t}}}).catch(e=>{console.error(e);$('say').textContent='The option prices are private and not saved here.'})
}
