/* Web 版の素材とスタイルは共通資料から web/ を参照する。 */
// ページ内だけで動く画面見本。討伐ごとに保存済みの上限と編集中の値を分離する。
const $=s=>document.querySelector(s);
const esc=v=>String(v).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;');
const num=n=>n.toLocaleString('ja-JP');
const src=key=>key;
const map=(a,fn)=>a.map(fn).join('');
const options=(a,current,label=n=>n)=>map(a,v=>`<option value="${v}" ${v===current?'selected':''}>${label(v)}</option>`);
const paths={
  chat:'M21 11a9 8 0 0 1-9 8q-2 0-4-.7L3 21l1-6A9 8 0 1 1 21 11ZM8 10h8m-8 4h4',
  pin:'M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 1 1 16 0ZM15 10a3 3 0 1 1-6 0 3 3 0 1 1 6 0',
  time:'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0ZM12 6v6l4 2',
  flag:'M5 21V3m0 1c6-4 9 4 15 0v10c-6 4-9-4-15 0',
  back:'M15 5l-7 7 7 7', close:'M5 5l14 14M19 5 5 19',
  help:'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0ZM12 11v6m0-10v.6',
  bag:'M8 9l-2-6 6 2 6-2-2 6m-8 0h8c12 14-1 12-4 12S-4 23 8 9Z'
};
const icon=k=>`<svg aria-hidden="true" viewBox="0 0 24 24"><path d="${paths[k]}"/></svg>`;
const button=(id,label,cls='btn',args='')=>`<button type="button" class="${cls}" data-act="${id}" ${args}>${label}</button>`;
const closeBtn=id=>button(id,icon('close'),'x','aria-label="閉じる"');
const section=(title,extra='')=>`<div class="section"><h2>${title}</h2><i></i>${extra}</div>`;
const clock=m=>new Date(m*60000).toISOString().slice(11,16);
const stamp=m=>{const d=new Date(m*60000);return `${d.getUTCMonth()+1}月${d.getUTCDate()}日 ${clock(m)}`};
const minute=v=>Date.parse(v+'Z')/60000;
const deadline=b=>minute(b.day+'T00:00')+60*b.end;
const names=['ボス詳細','派遣設定','現地待機','管理画面'];
const areas=bosses.map(b=>b.area);
function fresh(b) {
  const start=minute(b.start);
  return {hp:bossHP(b),next:start+b.period,party:[],draft:sortie(0), selected:0,
    limit:null,inventory:[3,3,2,1], messages:[['まふぃあちゃん','次の戦闘に間に合いそう！'],['あーのるど','回復してもう一度いこう。']],text:''};
}
const config=structuredClone(bosses);
const runs=config.map(fresh);
let index=0, page=0, admin=0, chatOpen=false, edit, timer;
const boss=()=>config[index], run=()=>runs[index];
const current=()=>run().party[run().selected];
const total=()=>run().party.reduce((n,f)=>n+f.damage,0);
const grade=['cups','ink','gland','lantern'], soul=['breath','echo','flame','spirit'];
function frame(i,spirit=false) {
  // 出現順やマスの変更で素材の絵が入れ替わらないよう、ボス固有の行を参照する。
  const row=boss().artRow;
  const tile=row===null ? (spirit?soul:grade)[i] : spirit?'essence':'atlas';
  return `<span class="frame g${i}"><i class="${tile}" style="--pos:${i*100/3}% ${row*50}%"></i></span>`;
}
const emblem=f=>`<img class="emblem" alt="${kinds[f.type]}" src="${src('../../web/public/assets/images/characters/emblem-'+(f.type?'gatherer':'hunter')+'-'+Math.ceil(f.lv/10)+'.png')}">`;
function note(msg) {
  $('#notice').textContent=msg;
  clearTimeout(timer);
  timer=setTimeout(()=>$('#notice').textContent='',2800);
}
function popup(title,body) {
  $('#popup').innerHTML=`<header><h2 id="title">${title}</h2>${closeBtn('dismiss')}</header><div class="inner">${body}</div>`;
  $('#popup').showModal();
}
function banner(compact=false){
  const r=run(), b=boss();
  return `<div class="art ${compact?'compact':''}" style="background-image:url(${src('boss-'+b.id+'.webp')})">
    <div><div class="place">${icon('pin')}${areas[b.cell]}　·　${r.ended||'出現中'}</div>
    <h2>${esc(b.title)}</h2>
    <div class="hp"><b>HP</b> ${num(r.hp)} / ${num(bossHP(b))}</div>
    <div class="bar"><i style="width:${100*r.hp/bossHP(b)}%"></i></div></div></div>`;
}
function timing(){
  const r=run(), b=boss();
  return `<div class="time">${icon('time')}${r.ended?'終了':'次の戦闘'} <b>${clock(r.endedAt??r.next)}</b><span>${b.period}分ごと</span><span>出現期限　${stamp(deadline(b))}</span></div>`;
}
function progress(){
  const b=boss(), dmg=total(), count=draws(dmg,b);
  const pct=Math.floor(10000*dmg/bossHP(b))/100;
  return `<div class="progress"><div>累積貢献率 <b>${pct}%</b>　<small>${num(dmg)} ダメージ</small></div>
    <div>${run().ended==='時間切れ'?'時間切れのため参加報酬のみ':`討伐成功時の追加抽選 <b>${count}回</b>${count?' ＋ 霊的素材1個':''}`}</div></div>
    <div class="steps">${map(cutoffs,(n,i)=>`<span class="${count>i?'on':''}">${n}% · ${i+1}回</span>`)}</div>`;
}
function guide(){
  const b=boss();
  popup('報酬とドロップ率',`<strong>${esc(b.title)}</strong>
    <p>1ダメージ以上で妖精ごとに参加抽選1回。貢献率は自分の全妖精の合計です。</p>
    ${progress()}
    <p>討伐成功かつ貢献率1%以上で霊的素材を1個獲得。報酬はすべて倉庫に届きます。</p>
    ${map([false,true],sp=>`<table><thead><tr><th>${sp?'霊的素材':'通常素材'}</th>${sp?'<th>確定枠</th>':'<th>参加</th><th>貢献</th>'}</tr></thead>
      <tbody>${map(sp?b.souls:b.drops,(name,i)=>`<tr><td><div class="line">${frame(i,sp)}<div>${esc(name)}<small>${ranks[i]}</small></div></div></td>${map(sp?[2]:[0,1],row=>`<td>${b.rates[row][i]}%</td>`)}</tr>`)}</tbody></table>`)}`);
}
function detail(){
  const b=boss(),r=run();
  return banner()+timing()+`<div class="stats">${map(['反撃ダメージ','攻撃ごとのEXP','狩猟系の攻撃','採集系の攻撃'],(name,i)=>
    `<div>${name}<b>${[counter(b),'＋'+b.exp,...b.affinity.map(n=>'×'+n/100)][i]}</b></div>`)}</div>
    ${section('討伐報酬',button('rates',icon('help')+'ドロップ率と条件','link'))}
    <div class="rewards">${map([false,true],sp=>`<div><strong>${sp?'霊的素材':'参加・貢献の共通素材'}</strong><div class="loot">${map(sp?b.souls:b.drops,(name,i)=>button('rates',frame(i,sp)+esc(name),'drop'))}</div></div>`)}</div>
    ${progress()}${button(r.party.length?'wait':'send',r.party.length?'討伐状況を見る':'派遣する妖精を選ぶ','main')}`;
}
function cap(f,val){
  const n=maxHits(f);
  return `<label class="cap">攻撃回数の上限 ${n===1?'<b>1回</b>':`<select id="limit">${options(Array.from({length:n},(_,i)=>i+1),val,i=>i+'回'+(i===n?'（最大）':''))}</select>`}</label>`;
}
function forecast(f,val){
  const b=boss(), p=predict(b,run().hp,f,val);
  return `<div class="forecast"><div>攻撃 <b>${p.hits}回</b></div><div>与ダメージ <b>${p.damage}</b></div><div>残りHP <b class="${!p.remaining?'red':''}">${p.remaining||'戦闘不能'}</b></div><div>獲得EXP <b>＋${p.hits*b.exp}</b></div></div>`;
}
function available(i){
  return fairies[i].hp*2>=maxHP(sortie(i)) && !run().party.some(f=>f.index===i);
}
// 同じ出現に別の妖精が持参した分を除く。戦闘をまたいでも1派遣につき1個。
function remaining(item){
  const used=run().party.filter(f=>f.buffs[item.group]===item.amount && (!f.left || f.xp>0));
  return item.stock-used.length;
}
function provisionCards(f){
  const owned=supplies.filter(item=>remaining(item)>0);
  if(!owned.length) return '<p>この討伐に持ち込めるアイテムを所持していません。</p>';
  return `<div class="buffs">${map(owned,item=>{
    const {group,tier,name,label,amount}=item;
    const selected=f.buffs[group]===amount;
    const art=`<span class="frame g${tier}"><i class="supply" style="--pos:${group*100/3}% ${tier*50}%"></i></span>`;
    return button('supply',`${art}<span><b>${name}</b><strong>${label}</strong><small>所持 ${remaining(item)}個</small></span>`,
      'pick supply-card',`data-key="${supplies.indexOf(item)}" aria-pressed="${selected}"`);
  })}</div>`;
}
function toggleSupply(item){
  if(!item || remaining(item)<=0) return;
  const f=run().draft;
  // 最大の選択は羽に追随する。抑えている回数は新しい上限内なら維持する。
  const full=f.limit===maxHits(f);
  f.buffs[item.group]=f.buffs[item.group]===item.amount?0:item.amount;
  f.limit=full?maxHits(f):Math.min(f.limit,maxHits(f));
}
function dispatch(){
  const r=run(), f=r.draft;
  return banner(true)+timing()+section('派遣する妖精','出発にはHPが50%以上必要です')+
    `<div class="grid">${map(fairies,(a,i)=>button('fairy',`${emblem(a)}<span>${a.name} <small>Lv ${a.lv}　HP ${a.hp}/${maxHP(sortie(i))}</small></span><small>${available(i)?a.road:r.party.some(t=>t.index===i)?'参加済み':'HP不足'}</small>`,'pick',`data-key="${i}" aria-pressed="${i===f.index}" ${available(i)?'':'disabled'}`))}</div>
    ${section('持ち込み品','効果ごとに1つまで。もう一度押すと解除')}
    ${provisionCards(f)}
    <p>選んだ品は1個ずつ使い、帰還または討伐終了まで効果が続きます。</p>
    ${section('次の戦闘の予測',cap(f,f.limit))}
    ${forecast(f,f.limit)}
    <p>HP ${f.hp} / ${maxHP(f)}　·　1撃 ${stats(boss(),f).hit}　·　反撃 ${stats(boss(),f).taken}　·　現地でも回数を変更できます。</p>
    ${f.bag?`<p class="warn">${icon('bag')}戦闘不能になると、50%の確率でバッグの中身をすべて失います。</p>`:''}
    ${button('depart',f.name+'を派遣する','main',available(f.index)?'':'disabled')}`;
}

function waiting(){
  const r=run(), f=current(), limit=r.limit??f.limit;
  const active=!f.left && !r.ended;
  const p=f.last;
  return banner(true)+timing()+
    section('参加した妖精',!r.ended&&fairies.some((a,i)=>available(i))?button('send','＋ 妖精を追加','link'):'')+
    `<div class="party">${map(r.party,(a,i)=>button('select',`${emblem(a)}${a.name} <small>${a.left|| (r.ended?'帰還中':'Lv '+a.lv)}</small>`,'pick',`data-key="${i}" aria-pressed="${i===r.selected}"`))}</div>
    ${active?`<div class="health"><div>HP　<b>${f.hp} / ${maxHP(f)}</b><div class="bar"><i style="width:${100*f.hp/maxHP(f)}%"></i></div></div>
      ${button('heal','HPを回復','btn',f.hp>=maxHP(f)?'disabled':'')}${button('recall','帰還する','link')}</div>`:''}
    ${p?`<p class="past">${clock(p.time)} 　上限${p.limit}回 ／ 攻撃${p.hits}回 ／ ${num(p.damage)}ダメージ</p>`:''}
    ${active?`<div class="plan">
      <div class="row"><h2>${clock(r.next)} の戦闘</h2><strong>現在の上限　${f.limit}回</strong></div>
      <div class="cap-actions">${cap(f,limit)}${maxHits(f)>1?button('saveCap','回数を変更','btn gold',limit===f.limit?'disabled':''):''}</div>
      ${forecast(f,limit)}
      <p class="${limit===f.limit?'':'red'}">${limit!==f.limit?'「回数を変更」を押すと、次の戦闘から反映します。':'予測値です。設定した上限は帰還まで有効です。'}</p>
      ${!predict(boss(),r.hp,f,limit).remaining?'<p class="red">戦闘不能の見込みです。HPの回復か帰還も選べます。</p>':''}
    </div>`:`<p>${f.left||r.ended}　·　累計 ${f.damage} ダメージ　·　EXP ＋${f.xp}${r.ended==='討伐成功'?'（成功分 ＋'+Math.floor(f.xp/5)+'）':''}</p>`}
    ${section('あなたの貢献',button('rates',icon('help')+'報酬の内訳','link'))}${progress()}
    <div class="demo"><small>操作見本</small>${r.ended?button('reset','最初に戻す'):button('tick','次の戦闘へ')+button('finish','討伐成功の例','link')+button('timeout','時間切れの例','link')}</div>`;
}

// ボス単位の独立した小窓。閉じても下書きは消さず、通常チャットには送らない。
function showChat(){
  const r=run(), b=boss(), c=$('#chat');
  c.hidden=!chatOpen;
  if(!chatOpen) return;
  c.innerHTML=`<header><h2>${icon('chat')} 討伐チャット</h2>${closeBtn('chat')}</header>
    <div class="topic">${esc(b.title)}　·　${areas[b.cell]}<small>${r.closed?'閉室しました':r.ended?stamp(r.endedAt+360)+'（日本時間）まで利用できます':'次の戦闘　'+clock(r.next)}</small></div>
    ${r.closed?'<p>終了から6時間が経過したため、閲覧・送信はできません。</p>':`<div id="messages">${map(r.messages,([name,text])=>`<div class="${name==='はち1'?'mine':name?'':'system'}"><small>${name}</small><p>${esc(text)}</p></div>`)}</div>
      <form id="say"><input name="text" aria-label="討伐チャットの本文" value="${esc(r.text)}" placeholder="メッセージを入力" required maxlength="100" autocomplete="off"><button class="btn gold">送信</button></form>
      ${r.ended?button('expire','6時間後の見本を見る','link'):''}`}`;
  if($('#messages')) $('#messages').scrollTop=$('#messages').scrollHeight;
}
function end(reason,time){
  const r=run();
  if (r.ended) return;
  r.ended=reason;
  r.endedAt=time;
  if(reason==='討伐成功') r.hp=0;
  r.messages.push(['',`討伐が終了しました。6時間後の${stamp(time+360)}（日本時間）に、このチャットは閉じます。閉室後は閲覧・送信できません。`]);
  r.limit=null;
  chatOpen=true;
}
function advance(){
  const r=run(), b=boss(), at=r.next;
  if(r.ended) return;
  fight(b,r);
  if(!r.hp) end('討伐成功',at);
  else if (r.next>deadline(b)) end('時間切れ',deadline(b));
  r.limit=null;
}
function join(f){
  const r=run();
  r.party.push(structuredClone(f));
  r.selected=r.party.length-1;
  r.limit=null;
}
function recovery(){
  const f=current();
  popup('インベントリから回復',`<p>${f.name}　HP ${f.hp} / ${maxHP(f)}</p><div class="grid">${map(heals,(n,i)=>button('use',`HP ＋${n} <small>所持 ${run().inventory[i]}</small>`,'btn',`data-key="${i}" ${run().inventory[i]?'':'disabled'}`))}</div>`);
}


// ボス基本値と今回の出現補正を別々に編集し、保存時だけ見本の戦闘を作り直す。
function input(key,name,type='number',min=1,max=1000000,step=1) {
  const value=key.split('.').reduce((o,k)=>o[k],edit);
  return `<input aria-label="${name}" data-field="${key}" type="${type}" value="${esc(value)}" required ${type==='number'?`min="${min}" max="${max}" step="${step}"`:type==='text'?'maxlength="20"':''}>`;
}
const field=(key,name,...args)=>`<label>${name}${input(key,name,...args)}</label>`;
const select=(key,name,values,label)=>`<label>${name}<select data-field="${key}">${options(values,edit[key],label)}</select></label>`;
const sequence=(n,from=0)=>Array.from({length:n},(_,i)=>i+from);
function adminPage(){
  const tabs=['ボス基本設定','出現設定','報酬設定'];
  const panels=[
    ()=>`<div class="fields">
      ${field('title','ボス名','text')}${field('hp','基礎HP')}
      ${field('counter','反撃ダメージ')}${field('exp','攻撃1回のEXP')}
      ${field('affinity.0','狩猟系からのダメージ（%）','number',1,500)}
      ${field('affinity.1','採集系からのダメージ（%）','number',1,500)}
    </div><p>100%が等倍。125%なら、その系統の妖精が与えるダメージが25%増えます。</p>`,
    ()=>`<div class="fields">
      ${select('cell','出現マス（見本）',sequence(4),v=>areas[v]+'　·　マス '+(v+1))}
      ${field('start','出現開始（日本時間）','datetime-local')}
      ${field('day','終了日（日本時間）','date')}
      ${select('end','終了時刻（日本時間）',sequence(24),v=>v+':00')}
      ${select('period','戦闘間隔',[15,30,60],v=>v+'分')}
      ${select('lead','出現予告',[0,...sequence(21,3),...sequence(7,1).map(v=>24*v)],v=>!v?'なし（ゲリラ）':v<24?v+'時間前':v/24+'日前')}
      ${field('hpScale','今回のHP倍率（%）','number',1,1000)}${field('atkScale','今回の反撃倍率（%）','number',1,1000)}
    </div><p>初戦は出現から指定した間隔が経過した時点です。</p>`,
    // 本体と同じく、素材名は固定表示し、提供割合だけを入力する。
    ()=>map([false,true],sp=>`<table class="rates"><thead><tr><th>${sp?'霊的素材':'通常素材'}</th>${sp?'<th>確定枠 %</th>':'<th>参加 %</th><th>貢献 %</th>'}</tr></thead>
      <tbody>${map(ranks,(rank,i)=>`<tr><td><div class="line">${frame(i,sp)}${esc((sp?edit.souls:edit.drops)[i])}</div></td>
        ${map(sp?[2]:[0,1],j=>`<td>${input('rates.'+j+'.'+i,rank+['参加','貢献','確定'][j]+'率','number',0,100,0.1)}</td>`)}</tr>`)}</tbody>
      <tfoot><tr><td>合計</td>${map(sp?[2]:[0,1],j=>`<td data-sum="${j}"></td>`)}</tr></tfoot></table>`)
  ];
  // この切り替えは管理画面の見本専用。プレイヤーには地図で選んだ出現だけを見せる。
  return `<label class="admin-boss">編集するボス<select id="edit-boss">${options(sequence(config.length),index,i=>esc(config[i].title)+'（'+areas[config[i].cell]+'）')}</select></label>
    <div class="tabs">${map(tabs,(t,i)=>button('tab',t,'',`aria-pressed="${i===admin}" data-key="${i}"`))}</div>
    <form id="settings">${panels[admin]()}<div id="check" role="status"></div><div class="row"><small>反映するとこのボスの戦闘をリセットします。再読み込みで初期設定に戻ります。</small>
    <button class="btn gold">見本に反映</button></div></form>`;
}
function validate(){
  const r=edit;
  // 本体と同じく、0.1%単位の整数で合計してから表示用の百分率に戻す。
  const totals=r.rates.map(a=>a.reduce((n,v)=>n+Math.round(v*10),0)/10);
  document.querySelectorAll('[data-sum]').forEach(el=>{
    const v=totals[el.dataset.sum]; el.textContent=v+'%'; el.classList.toggle('red',v!==100);
  });
  const error=r.rates.flat().some(v=>v<0||v>100||!Number.isInteger(v*10))?'提供割合は0〜100%の範囲で0.1%単位で入力してください。':
    totals.some(n=>n!==100)?'報酬設定の各列を合計100%にしてください。':
    !r.title?'ボス名を入力してください。':
    !r.day||!r.start||minute(r.start)+r.period>deadline(r)?'出現期間に戦闘が1回以上入るように設定してください。':
    bossHP(r)<1||counter(r)<1?'出現時のHPと反撃は1以上にしてください。':'';
  $('#settings button').disabled=!!error;
  $('#check').classList.toggle('red',!!error);
  $('#check').textContent=error||`今回の出現　HP ${num(bossHP(r))}　反撃 ${counter(r)}　初戦 ${stamp(minute(r.start)+r.period)}`;
}
function navigate(to){
  note("");
  const r=run();
  r.limit=null;
  if(to===1){
    const first=fairies.findIndex((a,i)=>available(i));
    if(first<0||r.ended) {note('追加で派遣できる妖精がいません。');to=2;}
    else if(!available(r.draft.index)) r.draft=sortie(first);
  }
  // 直接「現地待機」を選んだ場合のみサンプルの妖精を配置。
  if(to===2 && !r.party.length) join(sortie(0));
  if(to===3){edit=structuredClone(boss());chatOpen=false;}
  page=to;
  $('#book').hidden=false;
  render(true);
}
function render(top=false){
  const scroll=$('#scroll'), pos=scroll.scrollTop, r=run();
  $('#nav').innerHTML='<strong>Hivee <small>画面見本</small></strong>'+map(names,(n,i)=>button('nav',n,'',`aria-pressed="${page===i}" data-key="${i}"`));
  $('#head').innerHTML=(page===1||page===2?button('home',icon('back'),'x','aria-label="詳細に戻る"'):'')+
    `<h1>${['ボス討伐','討伐に派遣',r.ended||'現地待機','討伐の管理'][page]}</h1>`+
    (page!==3&&r.party.length?button('chat',icon('chat')+'討伐チャット','link'):'')+closeBtn('hide');
  scroll.innerHTML=[detail,dispatch,waiting,adminPage][page]();
  if(page===3) validate();
  scroll.scrollTop=top?0:pos;
  showChat();
}
document.addEventListener('submit',e=>{
  e.preventDefault();
  if(e.target.id==='say'){
    const r=run();
    if(!r.closed&&r.text.trim()){
      r.messages.push(['はち1',r.text.trim()]);
      r.text='';showChat();$('#say input').focus();
    }
  }else if(e.target.id==='settings'){
    if($('#settings button').disabled) return;
    config[index]=structuredClone(edit);
    runs[index]=fresh(boss());
    navigate(0);note('見本に反映しました。');
  }
});
document.addEventListener('input',e=>{
  const el=e.target, r=run();
  if(el.name==='text') r.text=el.value;
  if(el.dataset.field){
    const keys=el.dataset.field.split('.'), k=keys.pop();
    const obj=keys.reduce((o,p)=>o[p],edit);
    obj[k]=typeof obj[k]==='number'?Number(el.value):el.value.trim();
    validate();
  }
});
document.addEventListener('change',e=>{
  const el=e.target, r=run(), f=r.draft;
  if(el.id==='limit'){
    if(page===1) f.limit=+el.value;
    else r.limit=+el.value;
  }else if(el.id==='edit-boss' && page===3){
    index=+el.value;
    return navigate(3);
  }else return;
  render();
  $('#limit')?.focus({preventScroll:true});
});
document.addEventListener('click',e=>{
  const el=e.target.closest('[data-act]');
  if(!el) return;
  const r=run(), f=current(), i=+el.dataset.key, pop=$('#popup');
  switch(el.dataset.act){
    case 'nav':return navigate(i);
    case 'hide':$('#book').hidden=true; $('#chat').hidden=true; chatOpen=false;return;
    case 'home':return navigate(0);
    case 'tab':if(!$('#settings').reportValidity()) return;admin=i;break;
    case 'supply':
      toggleSupply(supplies[i]);
      render();
      $(`[data-act="supply"][data-key="${i}"]`)?.focus({preventScroll:true});
      return;
    case 'rates':return guide();
    case 'send':return navigate(1);
    case 'wait':return navigate(2);
    case 'fairy':if(r.draft.index!==i) r.draft=sortie(i);break;
    case 'depart':if(available(r.draft.index)&&!r.ended) join(r.draft);return navigate(2);
    case 'select':r.selected=i;r.limit=null;break;
    case 'saveCap':
      if(!r.ended&&!f.left&&Number.isInteger(r.limit)&&r.limit>=1&&r.limit<=maxHits(f)){
        f.limit=r.limit;r.limit=null;note(`${f.name}は${clock(r.next)}から最大${f.limit}回攻撃します。`);
      }
      break;
    case 'chat':chatOpen=!chatOpen;return showChat();
    case 'dismiss':return pop.close();
    case 'heal':return recovery();
    case 'use':
      if(!r.ended&&!f.left&&f.hp<maxHP(f)&&r.inventory[i]>0){
        f.hp=Math.min(maxHP(f),f.hp+heals[i]);r.inventory[i]--;
      }
      pop.close();break;
    case 'recall':return popup('駐屯地へ帰還',`<p>${f.name}を帰還させますか？　累積ダメージは残り、持ち込み品の効果は終了します。</p>${button('return','帰還する','main')}`);
    case 'return':pop.close();f.left='手動帰還';r.limit=null;break;
    case 'tick':note('');advance();break;
    case 'timeout':end('時間切れ',deadline(boss()));break;
    case 'finish':end('討伐成功',r.next);break;
    case 'expire':r.closed=true;r.text='';break;
    case 'reset':runs[index]=fresh(boss());chatOpen=false;return navigate(0);
  }
  render();
});
render();
