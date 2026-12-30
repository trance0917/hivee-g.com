/* Web 版の素材とスタイルは共通資料から web/ を参照する。 */
// この操作見本はワールドの画面キャプチャとサンプルデータを使用する。
const assets = '../../web/public/assets/images/';
// 村詳細と収穫結果で同じ品名・画像・地形のレアリティを使う。
// 素材の差し替え後も品目コードは各枠のまま、表示名を地形別ドロップ一覧に合わせる。
const plainDrops=[
    ['locust','トノサマバッタ','normal'], ['mugwort','麦','normal'],
    ['hare_fur','ノウサギの毛束','rare'], ['akebi','ヨモギ','rare'],
    ['pheasant_tail','キジの尾羽','super_rare'], ['four_leaf_clover','四つ葉のクローバー','super_rare'],
    ['windbound_susuki','風結びのススキ','epic'],
];
const farmDrops=[
    ['rice_grasshopper','鶏の卵','normal'], ['rice','米','normal'],
    ['pond_loach','タガメ','rare'], ['tamba_black_soybean','丹波黒豆','rare'],
    ['giant_water_bug','鴨肉','super_rare'], ['white_strawberry','白いちご','super_rare'],
    ['stargrain_ear','星粒稲の黄金穂','epic'],
];
const rarityNames={normal:'ノーマル',rare:'レア',super_rare:'スーパーレア',epic:'エピック'};
const places={
    field:{name:'平地',x:904,y:185,q:0,r:0,drops:plainDrops,
        outline:[[854,136],[922,120],[982,167],[960,234],[886,250],[826,201]]},
    farm:{name:'農地',x:1173,y:220,q:2,r:1,drops:farmDrops},
    home:{name:'木漏れ日村',x:875,y:72,q:0,r:-1,drops:plainDrops},
    east:{name:'青葉村',x:679,y:365,q:-2,r:1,drops:plainDrops},
    other:{name:'水辺の村',x:1219,y:369,q:2,r:2,drops:plainDrops},
};
const mine=[
    {id:'hotaru',name:'ほたる',lv:20,type:'hunter',station:'east'},
    {id:'koharu',name:'こはる',lv:12,type:'gatherer',station:'home'},
    {id:'minori',name:'みのり',lv:6,type:'gatherer',station:'home'},
];
const guest={id:'suzu',name:'すず',lv:15,type:'hunter',station:'home'};
const goods = [
    {key:'twin_harvest_bell',name:'喜びの稲鈴',bell:1,stock:5},
    {key:'golden_harvest_bells',name:'豊穣の双鈴',bell:2,stock:2},
    {key:'midnight_harvest_bells',name:'宵実りの三鈴',bell:3,stock:3},
    {key:'leafdew_nectar',name:'若葉の花蜜',mult:1.5,stock:2},
    {key:'moonlight_nectar',name:'月光の花蜜',mult:2,stock:1},
    {key:'starcrown_nectar',name:'星冠の花蜜',mult:3,stock:1},
];
const names = {solo:'単独遠征',host:'合同遠征を募集',join:'合同遠征に参加'};
const phaseName = {prep:'出発準備中',wait:'同行募集中',out:'収穫地へ移動中',back:'収穫完了・帰路',done:'帰着'};
const icons = {
    flag:'<path d="M5 21V3m0 1c5-4 9 4 15 0l-3 5 3 4c-6 4-10-4-15 0"/>', zoomout:'<circle cx="10" cy="10" r="7"/><path d="m15 15 6 6M7 10h6"/>', close:'<path d="m6 6 12 12M18 6 6 18"/>',
    wheat:'<g transform="rotate(35 12 12)"><path d="M12 23V6m0 3c-3-2-3-5 0-8 3 3 3 6 0 8Zm0 5c-4 0-6-3-6-7 4 1 6 4 6 7Zm0 0c4 0 6-3 6-7-4 1-6 4-6 7Zm0 6c-4 0-6-3-6-7 4 1 6 4 6 7Zm0 0c4 0 6-3 6-7-4 1-6 4-6 7Z"/></g>',
    home:'<path d="m2 11 10-8 10 8M5 10v11h14V10M10 21v-7h4v7"/>',
    leaf:'<path d="M4 20c0-10 5-15 16-16-1 10-5 15-13 13m-3 3L16 8"/>',
    team:'<circle cx="9" cy="8" r="3"/><path d="M2 20v-2a7 7 0 0 1 14 0v2Zm14-15a3 3 0 0 1 0 6m1 3c3 0 5 2 5 6"/>',
};
const icon = key => '<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round">'+icons[key]+'</svg>';
const esc = value => String(value).replace(/[&<>"']/g, c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const img = (path, cls='', alt='') => '<img class="'+cls+'" src="'+assets+path+'" alt="'+esc(alt)+'">';
const supplyImg = item => img('items/consumable/'+item.key+'.webp');
// 遠征画面と同じ基本紋章をプレビューにも表示する。
const emblem = fairy => img('characters/emblem-'+fairy.type+'-1.png','fairy',fairy.type==='hunter'?'狩猟系':'採集系');
const action = (a, value, label, cls='secondary', disabled=false) =>
    '<button class="'+cls+'" data-act="'+a+'" data-value="'+esc(value)+'" '+(disabled?'disabled':'')+'>'+label+'</button>';
const back = (a,v='',label='戻る') => action(a,v,'‹ '+label,'back');
const duration = n => n>=60 ? Math.floor(n/60)+'分'+(n%60?n%60+'秒':'') : n+'秒';
const time = n => Math.floor(n/60)+':'+String(n%60).padStart(2,'0');
const blank = () => goods.map(()=>0);
let selected, screen, mode, draft, parties, active, serial, offset, stock, localUses, flashTimer;
const now = () => Math.floor(Date.now()/1000)+offset;
const group = () => parties.find(p=>p.id===active);
const open = () => parties.filter(p=>p.phase==='wait');
const partyBusy = fairy => parties.some(p=>p.phase!=='done' && p.members.some(m=>m.fairy.id===fairy.id));
// サンプル地図の通行可能な六角マスをたどり、迂回も含めた歩数を返す。
function distance(origin,dest) {
    const start=places[origin],target=places[dest],queue=[[start.q,start.r,0]],seen=new Set([start.q+','+start.r]);
    for(let i=0;i<queue.length;i++){
        const [q,r,d]=queue[i];
        if(q===target.q&&r===target.r)return d;
        for(const [dq,dr] of [[1,0],[0,1],[-1,1],[-1,0],[0,-1],[1,-1]]){
            const a=q+dq,b=r+dr,k=a+','+b;
            if(seen.has(k)||(k==='-1,0'&&!(a===target.q&&b===target.r)))continue;
            seen.add(k);queue.push([a,b,d+1]);
        }
    }
}
const atStation = f => !parties.some(p=>['out','back'].includes(p.phase)&&p.members.some(m=>m.fairy.id===f.id));
const available = (dest=selected,origin=null) => mine.filter(f=>!partyBusy(f)&&(!origin||f.station===origin))
    .sort((a,b)=>distance(a.station,dest)-distance(b.station,dest)||b.lv-a.lv);
const candidates = () => available(selected,mode==='join'?group()?.origin:null).filter(f=>mode!=='host'||f.station!==selected);
let boardOrigin='home', mapCenter='field', mapZoom=1, geometry, lastOpener;

const secondsLeft = p => Math.max(0,p.until-now());
const jstDay = () => new Date((now()+9*3600)*1000).toISOString().slice(0,10);
function reset() {
    selected='field';mapCenter='field';mapZoom=1;boardOrigin='home';screen='map'; active=null; offset=0; serial=1; draft=null; localUses={}; stock=goods.map(g=>g.stock);
    parties=[{id:1,origin:'home',dest:'farm',title:'農地で稲穂を集めよう',solo:false,phase:'wait',until:now()+300,
        members:[{fairy:guest,owner:'ひより',items:[1,0,0,0,0,0]}]}];
    render();
}
function totals(items) {
    return {bell:items.reduce((n,q,i)=>n+q*(goods[i].bell||0),0),mult:goods.find((g,i)=>g.mult&&items[i])?.mult||1};
}
function shared(p) { return p ? p.members.reduce((a,m)=>a.map((n,i)=>n+m.items[i]),blank()) : blank(); }
// 募集中と準備中の取り置きは、同じ所有者が別の妖精で参加する際にも差し引く。
function free(i) {
    return stock[i]-parties.filter(p=>['prep','wait'].includes(p.phase)).flatMap(p=>p.members)
        .filter(m=>m.owner==='あなた').reduce((n,m)=>n+m.items[i],0);
}
function durations(dest, members) {
    const bonus=(Math.max(...members.map(m=>m.fairy.lv))-1)*.005+members.filter(m=>m.fairy.type==='hunter').length*.05;
    const steps=Math.max(1,distance(members[0].fairy.station,dest));
    return [steps*10+(dest==='farm'?10:0),steps*10].map(base=>Math.ceil(base/(1+bonus)));
}
function depart(p, at) {
    for(const m of p.members.filter(m=>m.owner==='あなた')) m.items.forEach((q,i)=>stock[i]-=q);
    const [outward,inward]=durations(p.dest,p.members);
    p.phase='out'; p.until=at+outward; p.inward=inward;
}
function tick() {
    let changed=false;
    for(const p of parties) {
        while(p.phase!=='done' && p.until<=now()) {
            changed=true;
            if(p.phase==='prep'||p.phase==='wait') depart(p,p.until);
            else if(p.phase==='out'){p.phase='back';p.until+=p.inward;}
            else p.phase='done';
        }
    }
    if(screen==='form'&&mode==='join'&&group()?.phase!=='wait'){screen='status';changed=true;}
    if(changed){remember();render();}
    document.querySelectorAll('[data-clock]').forEach(el=>{const p=parties.find(x=>x.id===Number(el.dataset.clock));if(p)el.textContent=time(secondsLeft(p));});
}
function say(msg) {clearTimeout(flashTimer);const el=document.querySelector('#notice');el.textContent=msg;flashTimer=setTimeout(()=>el.textContent='',3500);}
function clock(p) {return '<span class="count" data-clock="'+p.id+'">'+time(secondsLeft(p))+'</span>';}
const mapEl=document.querySelector('#map'), dialog=document.querySelector('#window');
const worldSize={width:1998,height:416};
function point(k) {
    const p=places[k];
    return {x:p.x*geometry.scale+geometry.left,y:p.y*geometry.scale+geometry.top};
}
function mapView() {
    const {width,height}=mapEl.getBoundingClientRect(),center=places[mapCenter]||places.field;
    const scale=Math.max(width/worldSize.width,height/worldSize.height)*mapZoom;
    const clamp=(v,n)=>Math.min(0,Math.max(n,v));
    geometry={scale,left:clamp(width*.5-center.x*scale,width-worldSize.width*scale),top:clamp(height*.5-center.y*scale,height-worldSize.height*scale)};
    mapEl.style.backgroundSize=(worldSize.width*scale)+'px '+(worldSize.height*scale)+'px';
    mapEl.style.backgroundPosition=geometry.left+'px '+geometry.top+'px';
    let cells='',markers='',menu='';
    for(const [k,v] of Object.entries(places)){
        const pt=point(k),w=(v.outline?156:132)*scale,h=(v.outline?130:113)*scale;
        const position='left:'+pt.x+'px;top:'+pt.y+'px;',box=position+'width:'+w+'px;height:'+h+'px;';
        const outline=v.outline?'clip-path:polygon('+v.outline.map(([x,y])=>((x-v.x)*scale+w/2)+'px '+((y-v.y)*scale+h/2)+'px').join(',')+');':'';
        cells+='<button class="cell" style="'+box+outline+'" data-act="select" data-value="'+k+'" aria-label="'+v.name+'を選択"></button>';
        if(selected===k){
            cells+='<div class="selected-cell" style="'+box+outline+'"></div>';
            // 本番の円弧メニューの角度とCSSを共用。45度の操作だけを稲穂にする。
            const actions=[['station','flag','駐屯地へ移動'],['prepare','wheat','収穫遠征'],['zoomout','zoomout','この村を縮小'],['home','home','所属村へ戻る'],['dismiss','close','閉じる']];
            menu='<div class="village-action-menu" aria-label="選択した村の操作" style="'+position+'--cell-width:'+w+'px;--radius:'+Math.min(160,Math.max(55,w*.66),width*.37)+'px">'+actions.map(([a,i,label],j)=>'<button style="--angle:'+j*45+'deg" class="'+(a==='prepare'?'harvest':'')+'" title="'+label+'" aria-label="'+label+'" data-act="'+a+'" data-value="'+k+'">'+icon(i)+'</button>').join('')+'</div>';
        }
        const count=open().filter(p=>p.origin===k).length;
        if(count&&mine.some(f=>f.station===k&&atStation(f))){
            markers+='<button class="recruit" style="left:'+(pt.x-w*.46)+'px;top:'+(pt.y+h*.12)+'px" data-act="board" data-value="'+k+'" aria-label="'+v.name+'の同行募集 '+count+'件" title="'+v.name+'の同行募集">'+icon('team')+'<small>'+count+'</small></button>';
        }
    }
    document.querySelector('#village-controls').innerHTML=cells+markers+menu;
    const info=document.querySelector('#village-info');
    info.hidden=!selected;
    if(selected){
        const v=places[selected],stationed=mine.filter(f=>f.station===selected&&atStation(f)).length;
        info.innerHTML='<div class="v-head">'+img('trees/stage-1.webp')+'<div><strong>'+v.name+'</strong><small>Lv. 1</small></div></div><div class="v-stat"><span>村人　0 人</span><span>駐屯中の妖精　'+stationed+' 体</span></div><small class="drops-label">収穫できるアイテム</small><div class="drops">'+v.drops.map(([k,n])=>img('items/harvest/'+k+'.webp','',n)).join('')+'</div>';
    }
    document.querySelector('#hud-fairies').innerHTML=mine.map(f=>action('locate',f.station,emblem(f)+' '+f.name+'<small>Lv '+f.lv+'　⌖</small>','hud-fairy')).join('');
}
function startForm(m) {
    mode=m;
    const list=candidates();
    if(!list.length){screen='empty';render(true);return;}
    screen='form';draft={fairy:list[0].id,items:blank(),title:'',minutes:5};render(true);
}
function supplyRows(){
    return goods.map((g,i)=>'<div class="goods '+(draft.items[i]?'picked':'')+'"><div class="goods-head">'+supplyImg(g)+'<span><strong>'+g.name+'</strong><small>'+(g.bell?'抽選＋'+g.bell+'回':'EXP ×'+g.mult)+'</small></span></div><div class="qty"><small>使える数 '+free(i)+'</small><button data-act="minus" data-value="'+i+'" aria-label="'+g.name+'を減らす" '+(!draft.items[i]?'disabled':'')+'>−</button><b>'+draft.items[i]+'</b><button data-act="plus" data-value="'+i+'" aria-label="'+g.name+'を増やす" '+(!allowed(i)?'disabled':'')+'>＋</button></div></div>').join('');
}
function fairyChoice(f,one){
    const label=emblem(f)+'<span><strong>'+f.name+'　Lv.'+f.lv+'</strong><small>'+places[f.station].name+' ・ '+distance(f.station,selected)+'マス</small></span>';
    return one?'<div class="fairy-option fixed">'+label+'</div>':'<button class="fairy-option" aria-pressed="'+(f.id===draft.fairy)+'" data-act="fairy" data-value="'+f.id+'">'+label+'</button>';
}
function formPanel() {
    const join=mode==='join',options=candidates();
    const canHost=available(selected).some(f=>f.station!==selected);
    const tabs=join?'':'<div class="tabs" role="group" aria-label="収穫方法">'+[['solo','単独収穫'],['host','合同収穫']].map(([k,n])=>'<button data-act="mode" data-value="'+k+'" aria-pressed="'+(mode===k)+'" '+(k==='host'&&!canHost?'disabled title="駐屯地内の収穫は単独のみ"':'')+'>'+n+'</button>').join('')+'</div>';
    const extra=mode==='host'?'<div class="recruit-fields"><label>募集タイトル <small>（任意・30文字）</small><input id="memo" maxlength="30" placeholder="例：農地で稲穂を集めよう" value="'+esc(draft.title)+'"></label><fieldset><legend>募集時間</legend><div class="wait-options">'+[3,5,10,15,30].map(n=>'<button data-act="minutes" data-value="'+n+'" aria-pressed="'+(draft.minutes===n)+'">'+n+'分</button>').join('')+'</div></fieldset></div>':'';
    return tabs+(join?contributions(group()):'')+'<div class="section-title"><h3>向かわせる妖精</h3><small>'+(options.length===1?'出発できる妖精はこの1体です':'収穫先に近い順')+'</small></div><div class="fairy-list">'+options.map(f=>fairyChoice(f,options.length===1)).join('')+'</div>'+extra+'<div class="section-title"><h3>インベントリの持ち込み品</h3><small>鈴は妖精ごとに＋3まで・花蜜は遠征に1個</small></div><div class="inventory">'+supplyRows()+'</div>';
}
function formFooter(){
    const join=mode==='join',p=join?group():null;
    const effects=totals(shared(p).map((q,i)=>q+draft.items[i]));
    const members=[...(p?.members||[]),{fairy:mine.find(f=>f.id===draft.fairy)}];
    const [out,ret]=durations(selected,members);
    const label=join?(members.length===3?'参加して出発':'この妖精で参加する'):mode==='host'?'同行を募集する':'出発を予約する';
    const wait=join&&members.length===3?'参加と同時に出発':mode==='solo'?'1分後に出発':'3体そろうか締切で出発';
    return '<div class="effect" role="status"><b>持ち込み効果の合計</b><span>通常抽選 <b>＋'+effects.bell+'回</b></span><span>獲得EXP <b>×'+effects.mult+'</b></span>'+(mode!=='solo'?'<small>全員に適用</small>':'')+'</div><div class="foot-row"><small>'+wait+'<br>往路 '+duration(out)+'　／　復路 '+duration(ret)+'</small>'+action('submit','',label,'primary')+'</div>';
}
function allowed(i) {
    const g=goods[i],effects=totals(draft.items);
    if(draft.items[i]>=free(i))return false;
    if(g.bell)return effects.bell+g.bell<=3;
    return effects.mult===1 && !(mode==='join' && totals(shared(group())).mult>1);
}
function contributions(p) {
    const effects=totals(shared(p));
    const rows=p.members.flatMap(m=>m.items.flatMap((q,i)=>q?['<li>'+supplyImg(goods[i])+esc(goods[i].name)+' ×'+q+'<small>'+esc(m.owner)+'・'+esc(m.fairy.name)+'</small></li>']:[]));
    return '<h4>みんなの持ち込み品</h4>'+(rows.length?'<ul class="supply-list">'+rows.join('')+'</ul>':'<p class="empty">持ち込み品はまだありません。</p>')+'<p class="effect">全員の通常抽選 ＋'+effects.bell+'回　／　'+(effects.mult>1?'EXP ×'+effects.mult:'花蜜枠は空いています')+'</p>';
}
function listPanel(history) {
    const list=history?parties.filter(p=>p.members.some(m=>m.owner==='あなた')).slice().reverse():open().filter(p=>p.origin===boardOrigin);
    return '<p class="sub">'+(history?'自分の妖精が参加した遠征を確認できます。':'この駐屯地にいる妖精が同行できます。')+'</p><div class="party-list">'+(list.map(p=>action('show',p.id,'<span><small>'+phaseName[p.phase]+' ・ '+p.members.length+(p.solo?'体':' / 3体')+'</small><strong>'+esc(p.title||places[p.dest].name+'で収穫')+'</strong><small>目的地　'+places[p.dest].name+(p.phase==='done'?'':'　残り '+clock(p))+'</small></span><b class="arrow">›</b>','card')).join('')||'<p class="empty">'+(history?'参加中の遠征はありません。':'現在、募集中の遠征はありません。')+'</p>')+'</div>';
}
function harvestResults(p) {
    const ownedMembers=p.members.filter(m=>mine.some(f=>f.id===m.fairy.id));
    if(!ownedMembers.length)return '';

    // 見本では固定の明細を用い、再表示しても同じ結果にする。本実装では本人向けの確定明細を受け取る。
    const pool=p.dest==='farm'?farmDrops:plainDrops;
    const extraDraws=totals(shared(p)).bell;
    const received=[];
    for(const member of ownedMembers){
        const specialty=member.fairy.type==='hunter'?0:1;
        const sampleSlots=[specialty,specialty+2,specialty+4,6];
        const count=1+Math.floor(member.fairy.lv/20)+extraDraws;
        for(let i=0;i<count;i++){
            const item=pool[sampleSlots[i%sampleSlots.length]];
            received.push(item);
        }
    }
    const cards=received.map(([code,name,rarity])=>
        '<li class="reward" data-rarity="'+rarity+'">'+
        img('items/harvest/'+code+'.webp','reward-art')+
        '<span><strong>'+esc(name)+'</strong><small>'+rarityNames[rarity]+'</small></span>'+
        '</li>'
    );
    return '<section aria-labelledby="results-title"><h3 id="results-title">収穫結果</h3><ul class="rewards">'+cards.join('')+'</ul></section>';
}
function statusPanel() {
    const p=group(), waiting=p.phase==='wait', done=p.phase==='done', host=p.members[0].owner==='あなた';
    const stage=['prep','out','back','done'].indexOf(waiting?'prep':p.phase);
    const timeline='<ol class="phase-list">'+[p.solo?'準備':'募集','往路','収穫・復路','帰着'].map((n,i)=>'<li class="'+(i===stage?'now':i<stage?'past':'')+'">'+n+'</li>').join('')+'</ol>';
    const people=p.members.map((m,i)=>'<div class="person">'+emblem(m.fairy)+'<span><strong>'+m.fairy.name+'　<small style="display:inline">Lv.'+m.fairy.lv+'</small></strong><small>'+m.owner+' ・ '+(i===0?'主催':'同行')+'</small></span>'+(waiting&&i&&m.owner==='あなた'?action('leave',m.fairy.id,'離脱','text-btn'):'')+'</div>').join('');
    const when={wait:'募集締切まで',prep:'出発まで',out:'到着まで',back:'帰着まで'};
    let buttons='';
    if(waiting)buttons+=action('join',p.id,p.members.length===2?'最後の1枠に便乗する':'この遠征に便乗する','primary',!available(p.dest,p.origin).length);
    if(host&&(waiting||p.phase==='prep')) buttons+=action('cancel',p.id,p.solo?'出発予約を取り消す':'募集を取り消す','text-btn');
    if(!done)buttons+=action('advance',p.id,'時計を進める（プレビュー）','secondary');
    return back(waiting?'board':'history',p.origin,waiting?'合同募集':'遠征状況')+'<span class="tag">'+phaseName[p.phase]+'</span><h3>'+esc(p.title||places[p.dest].name+'で収穫')+'</h3>'+'<p class="sub">'+places[p.origin].name+' → '+places[p.dest].name+'</p>'+timeline+
       (done?harvestResults(p):'<div class="metrics"><span>'+when[p.phase]+'</span>'+clock(p)+'</div>')+
       (p.phase==='back'?'<p class="info">収穫品が決まりました。EXPは駐屯地に戻ると加算されます。</p>':'')+
       (done?'':'<h4>参加する妖精　<span class="slots">'+p.members.length+(p.solo?'体':' / 3体')+'</span></h4><div class="stack">'+people+'</div>')+
       (waiting?'<p class="sub">あと'+(3-p.members.length)+'体で即出発。締切時は現在のメンバーで出発します。</p>':'')+
       (done?'':contributions(p))+
       '<div class="buttons">'+buttons+'</div>';
}
const cacheKey='hivee.harvest-design.v2';
function remember(){
    try{sessionStorage.setItem(cacheKey,JSON.stringify({parties,serial,offset,stock,localUses,custom:Object.entries(places).filter(([k])=>k.startsWith('cell:'))}));}catch{}
}
function render(navigate=false){
    mapView();
    if(screen==='map'){
        if(dialog.open)dialog.close();
        return;
    }
    const title={form:mode==='join'?'合同収穫に参加':'収穫遠征',board:'合同収穫の募集',status:'遠征の詳細',history:'遠征状況',guide:'収穫遠征の操作',empty:'出発できる妖精がいません'};
    const place=screen==='board'?places[boardOrigin].name+' の駐屯地':screen==='form'||screen==='empty'?'収穫先　'+places[selected].name:screen==='status'?places[group().origin].name+' 発':'ワールド';
    document.querySelector('#window-title').textContent=title[screen];
    document.querySelector('#window-place').textContent=place;
    document.querySelector('#heading-icon').innerHTML=icon(screen==='board'?'team':'wheat');
    const panel=document.querySelector('#panel'),footer=document.querySelector('#commit-action');
    const scroll=panel.scrollTop,focus=dialog.contains(document.activeElement)?document.activeElement:null;
    const renderers={
        form:formPanel,status:statusPanel,board:()=>listPanel(false),history:()=>listPanel(true),
        empty:()=>'<p>ほかの遠征から帰着したら参加できます。</p>',
        guide:()=>'<p>村を選び、右上の稲穂を押すと収穫を設定できます。</p><p>自分の妖精がいる駐屯地の左角に出る人型の印から、同行募集中の遠征を開けます。</p><p class="sub">操作見本では「時計を進める」で出発・帰着まで試せます。</p>'+action('reset','','見本を初期状態に戻す'),
    };
    panel.innerHTML=renderers[screen]();footer.innerHTML=screen==='form'?formFooter():'';
    if(screen==='status'){
        const join=panel.querySelector('[data-act=join]');
        if(join)footer.append(join);
        footer.insertAdjacentHTML('beforeend',action('close','','地図に戻る','secondary'));
    }
    footer.hidden=!footer.childElementCount;
    if(!dialog.open)dialog.showModal();
    panel.scrollTop=navigate?0:scroll;
    if(!navigate&&focus?.dataset.act){
        const selector='[data-act="'+focus.dataset.act+'"][data-value="'+(focus.dataset.value||'')+'"]:not(:disabled)';
        dialog.querySelector(selector)?.focus({preventScroll:true});
    }
}
function submit(){
    const p=mode==='join'?group():null;
    if(mode==='join'&&(!p||p.phase!=='wait'||p.members.length>=3)){screen='board';render(true);return;}
    const fairy=candidates().find(f=>f.id===draft.fairy);
    if(!fairy||draft.items.some((q,i)=>q>free(i))||totals(draft.items).mult>1&&totals(shared(p)).mult>1)return;
    const member={fairy,owner:'あなた',items:draft.items.slice()};
    if(p){
        p.members.push(member);
        if(p.members.length===3)depart(p,now());
    }else{
        const local=selected===fairy.station,key=fairy.id+'/'+jstDay();
        if(local&&(localUses[key]||0)>=3){say('駐屯地での収穫は１日３回までです。');return;}
        if(local)localUses[key]=(localUses[key]||0)+1;
        active=++serial;
        parties.push({id:active,origin:fairy.station,dest:selected,solo:mode==='solo',title:mode==='host'?draft.title.trim():'',
            phase:mode==='solo'?'prep':'wait',until:now()+(mode==='solo'?60:draft.minutes*60),members:[member],dayKey:local?key:null});
    }
    // 地図に戻ると募集元とその左角の目印をすぐ確認できる。
    mapCenter=group().origin;boardOrigin=group().origin;screen='status';remember();render(true);
}
function closeWindow(){
    screen='map';render();
    const opener=lastOpener&&document.querySelector(lastOpener);
    opener?.focus({preventScroll:true});
}
dialog.addEventListener('cancel',e=>{e.preventDefault();closeWindow();});
dialog.addEventListener('click',e=>{
    if(e.target===dialog){const r=dialog.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)closeWindow();}
});
document.addEventListener('input',e=>{if(e.target.id==='memo')draft.title=e.target.value;});
mapEl.addEventListener('click',e=>{
    if(e.target.closest('button'))return;
    // 目印のないマスにもサンプルの収穫先を用意する。座標はキャプチャに合わせた見本用。
    const rect=mapEl.getBoundingClientRect();
    const x=(e.clientX-rect.left-geometry.left)/geometry.scale,y=(e.clientY-rect.top-geometry.top)/geometry.scale;
    const dx=x-places.field.x,dy=y-places.field.y;
    const q=Math.round((dx*105-dy*30)/14550),r=Math.round((dy*130+dx*30)/14550);
    const existing=Object.keys(places).find(k=>places[k].q===q&&places[k].r===r);
    selected=existing||'cell:'+q+','+r;
    if(!existing)places[selected]={name:'平地',x:places.field.x+130*q+30*r,y:places.field.y-30*q+105*r,q,r,drops:plainDrops};
    mapCenter=selected;render();
});
document.addEventListener('click',e=>{
    const btn=e.target.closest('button[data-act]');if(!btn||btn.disabled)return;
    const a=btn.dataset.act,v=btn.dataset.value,before=screen;
    tick();
    if(screen==='map'&&['prepare','board','history','guide'].includes(a))lastOpener='[data-act="'+a+'"]'+(v?'[data-value="'+v+'"]':'');
    if(a==='close'){closeWindow();return;}
    if(a==='reset'){sessionStorage.removeItem(cacheKey);reset();return;}
    if(a==='select'||a==='locate'){selected=v;mapCenter=v;screen='map';}
    if(a==='dismiss')selected=null;
    if(a==='zoomout'){mapZoom=Math.max(.8,mapZoom-.1);mapCenter=v;}
    if(a==='home'){mapCenter='home';selected='home';}
    if(a==='station'){say('旗は駐屯地移動のボタンです。収穫は右上の稲穂から選べます。');return;}
    if(a==='guide'||a==='history')screen=a;
    if(a==='prepare'){selected=v;startForm('solo');return;}
    if(a==='board'){boardOrigin=v||group()?.origin||'home';screen='board';}
    if(a==='show'){active=Number(v);screen='status';}
    if(a==='join'){active=Number(v);if(group().phase!=='wait')return;selected=group().dest;startForm('join');return;}
    if(a==='mode'){mode=v;const list=candidates();if(!list.some(f=>f.id===draft.fairy))draft.fairy=list[0]?.id;}
    if(a==='fairy')draft.fairy=v;
    if(a==='minutes')draft.minutes=Number(v);
    if(a==='plus'||a==='minus'){
        if(screen!=='form')return;
        const i=Number(v);
        if(a==='plus'&&allowed(i))draft.items[i]++;
        if(a==='minus'&&draft.items[i])draft.items[i]--;
    }
    if(a==='submit'){if(screen==='form')submit();return;}
    if(a==='advance'){if(group().phase!=='done'){offset+=secondsLeft(group());tick();remember();}return;}
    if(a==='leave'&&group().phase==='wait'){group().members=group().members.filter(m=>m.fairy.id!==v);remember();}
    if(a==='cancel'&&['wait','prep'].includes(group().phase)){
        if(group().dayKey)localUses[group().dayKey]--;
        boardOrigin=group().origin;parties=parties.filter(p=>p.id!==active);active=null;screen='board';remember();
    }
    render(before!==screen);
});
reset();
try{
    const saved=JSON.parse(sessionStorage.getItem(cacheKey));
    if(saved){
        ({parties,serial,offset,stock,localUses}=saved);Object.assign(places,Object.fromEntries(saved.custom));tick();render();
    }
}catch{reset();}
new ResizeObserver(mapView).observe(mapEl);
setInterval(tick,500);
