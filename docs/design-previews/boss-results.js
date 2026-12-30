/* Web 版の素材とスタイルは共通資料から web/ を参照する。 */
// 画面検討用の架空データ。ゲーム本体への通信、報酬の付与、既読更新は行わない。
const $ = selector => document.querySelector(selector);
const icon = id => `<svg aria-hidden="true"><use href="#${id}"/></svg>`;
const assets = '../../web/public/assets/images/';
const num = value => value.toLocaleString('ja-JP');
const villages = ['ヒミツ村', '風見の村', '朝露の村', '木漏れ日村', '星降り村'];
const people = [
  // 名前、所属村、合計ダメージ、参加妖精数、仮のアバター
  ['こはる', 1, 21300, 3, 'chamomile_blossom'],
  ['はち', 0, 15800, 2, 'four_leaf_clover'],
  ['あーのるど', 0, 13600, 2, 'blue_flycatcher_feather'],
  ['なぎ', 2, 9800, 1, 'cloudberry'],
  ['すず', 3, 8700, 2, 'four_seasons_flower'],
  ['ほたる', 4, 7200, 1, 'snow_crystal'],
  ['まふぃあちゃん', 2, 6300, 2, 'white_strawberry'],
  ['かえで', 1, 5100, 1, 'mineral_blossom'],
  ['いろは', 4, 4800, 1, 'rainbow_coral'],
  ['つむぎ', 0, 3600, 1, 'stargrain_ear'],
  ['しずく', 3, 2300, 1, 'akoya_pearl'],
  ['あさぎ', 2, 1500, 1, 'lingonberry']
].map(([name, home, damage, count, avatar]) => ({name, home, damage, count, avatar, mine:name==='はち'}));
const records = [
  {date:'2026/12/15 20:00', won:true, duration:'1時間30分', maxHp:100000},
  {date:'2026/12/12 19:00', won:false, duration:'2時間', maxHp:125000}
];
// 同じ戦績でも、時間切れの回に討伐報酬や成功EXPが表示されないことを比較できる。
const fairies = [
  {name:'はち', job:'hunter', level:24, damage:9200, hits:14, exp:840},
  {name:'はっちゃん', job:'gatherer', level:19, damage:6600, hits:11, exp:660}
];
const grades = ['ノーマル','レア','スーパーレア','エピック'];
// 報酬名・画像・説明をひと組にして、一覧と詳細で同じヨイカガリの特徴を見せる。
// 各配列はノーマルからエピックの順に1種類ずつ。参加・貢献で通常素材を共有する。
const materials = [
  ['吸盤','cups','ヨイカガリが岩場にしがみつくときに使う吸盤。指先にくっつくと、なかなか離れない。'],
  ['夜光墨','ink','月のない夜にも淡く光る、深い藍色の墨。'],
  ['発光腺','gland','ヨイカガリの提灯に光を送る器官。透き通った膜の中で、金色の光が脈打っている。'],
  ['提灯','lantern','ヨイカガリの額で揺れていた小さな提灯。海から遠く離れても、潮の満ち引きに合わせて明滅する。']
];
// 霊的素材では深海の色や提灯の光でヨイカガリとのつながりを表す。
const spirits = [
  ['息吹','breath','深海から浮かび上がった、割れない泡。中の白い霧が、呼吸に合わせてゆらめく。'],
  ['残響','echo','ヨイカガリの呼び声を封じた蒼い結晶。耳を寄せると、二重の波紋が宙に広がる。'],
  ['魂火','flame','海の底でも燃え続ける紫の炎。その芯には、かつて提灯を灯した金の火種が残る。'],
  ['御魂','spirit','深海の闇が凝り固まった藍色の勾玉。金の亀裂から、潮の満ち引きに合わせて光が漏れる。']
];
// 抽選結果の見本。重複した素材でも、獲得した妖精や何回目の抽選かは枠ごとに示す。
const participation = {
  title:'参加報酬', pool:materials, draws:[0,1], unit:'個',
  reason:i=>`参加妖精　${fairies[i].name}（${num(fairies[i].damage)}ダメージ）`
};
const contribution = {
  title:'貢献報酬', pool:materials, draws:[0,1,2,3], unit:'回',
  reason:i=>`貢献率${percent(player.damage)}　全${contribution.draws.length}回のうち${i+1}回目の抽選で獲得。`
};
const guaranteed = {
  title:'討伐確定', pool:spirits, draws:[3], unit:'個',
  reason:()=> '討伐成功・貢献率1%以上で獲得しました。'
};
const rewardGroups = () => record.won ? [participation,contribution,guaranteed] : [participation];
let record = records[0];
const player = people.find(person => person.mine);
const playerRank = people.indexOf(player) + 1;
const total = (list, key) => list.reduce((sum, row) => sum + row[key], 0);
const percent = damage => (damage * 100 / record.maxHp).toFixed(2).replace(/0$/, '') + '%';
const result = $('#result'), sheet = $('#sheet');
const itemPicture = (pool,grade) =>
  `<span class="frame grade-${grade}"><i class="${pool[grade][1]}" aria-hidden="true"></i></span>`;
function showSheet(title, html) {
  $('#sheetTitle').textContent = title;
  $('.sheet-body').innerHTML = html;
  $('.sheet-body').scrollTop = 0;
  sheet.showModal();
}
function detail(group,index) {
  const {pool,draws,reason} = group;
  const earned = draws[index];
  const label = pool===spirits ? '討伐確定報酬の候補（いずれか1個）' : '参加・貢献報酬の共通素材';
  showSheet(group===guaranteed?'討伐確定報酬':group.title, `<div id="preview" aria-live="polite"></div>
    <div class="fine">${label}</div>
    <div class="choices" role="group" aria-label="${label}">${pool.map(([name],grade)=>
      `<button data-grade="${grade}" aria-label="ヨイカガリの${name}、${grades[grade]}${grade===earned?'、この枠で獲得':''}">
        ${itemPicture(pool,grade)}${name}</button>`).join('')}</div>
    <p class="fine"><b>獲得品　ヨイカガリの${pool[earned][0]} ×1</b><br>${reason(index)}</p>`);
  // 候補を選んでも実際の獲得品と抽選回数は変えない。フォーカスも選んだボタンに残す。
  function preview(grade) {
    const [name,,description] = pool[grade];
    $('#preview').innerHTML = `<div class="item-detail">${itemPicture(pool,grade)}<div>
      <h3>ヨイカガリの${name}</h3><span class="grade-${grade}">${grades[grade]}</span></div></div>
      <p>${description}</p>`;
    sheet.querySelectorAll('[data-grade]').forEach(button=>
      button.setAttribute('aria-pressed',String(Number(button.dataset.grade)===grade)));
  }
  $('.choices').onclick=e=>{
    const choice=e.target.closest('[data-grade]');
    if(choice)preview(Number(choice.dataset.grade));
  };
  preview(earned);
}
function lootGroup({title,draws,pool,unit},groupIndex) {
  return `<div class="loot-group"><div class="group-label">${title}<span>${draws.length}${unit}</span></div>
    <div class="loot-grid" style="--slots:${draws.length}">${draws.map((grade,i) =>
      `<button class="drop" data-group="${groupIndex}" data-item="${i}" aria-label="${title}、ヨイカガリの${pool[grade][0]}、${grades[grade]}、1個">
        ${itemPicture(pool,grade)}<span class="label">ヨイカガリの${pool[grade][0]}</span></button>`).join('')}</div></div>`;
}
function rewards() {
  const groups = rewardGroups();
  const count = groups.reduce((sum,group)=>sum+group.draws.length,0);
  const base = total(fairies,'exp'), bonus = record.won ? base / 5 : 0;
  const stats = [['個人順位',playerRank,'位'],['与ダメージ',num(player.damage),''],['貢献率',percent(player.damage).slice(0,-1),'%'],['獲得EXP','+'+num(base+bonus),'']];
  return `<dl class="stats">${stats.map(([label,value,unit])=>
    `<div><dt>${label}</dt><dd>${value}<small>${unit}</small></dd></div>`).join('')}</dl>
    <div class="section-title"><h2>獲得アイテム</h2><button class="info" id="explain" aria-label="報酬の条件">i</button><i></i><span>合計 ${count} 個</span></div>
    <div class="loot ${record.won?'':'partial'}">${groups.map(lootGroup).join('')}
    ${record.won ? '' :
      '<p>時間内に討伐できなかったため、今回は参加報酬のみです。<br>残りHP　25,000 / 125,000</p>'}</div>
    <div class="section-title"><h2>参加した妖精</h2><i></i>${record.won ? '<span class="bonus">討伐成功でEXP ＋20%</span>':''}</div>
    <div class="fairies">${fairies.map(f=>`<article>
      <header><img alt="${f.job==='hunter'?'狩猟':'採集'}系" src="${assets}characters/emblem-${f.job}-${Math.ceil(f.level/10)}.png">
      <h3>${f.name}</h3><small>Lv. ${f.level}</small><strong>+${num(f.exp * (record.won ? 1.2 : 1))} EXP</strong></header>
      <p>攻撃 ${f.hits}回　与ダメージ <b>${num(f.damage)}</b></p>
      </article>`).join('')}</div>`;
}
function ranking(byVillage) {
  const rows = byVillage ? villages.map((name,home)=>{
    const members = people.filter(row=>row.home===home);
    return {name, count:total(members,'count'), damage:total(members,'damage'), mine:player.home===home, home, members};
  }).sort((a,b)=>b.damage-a.damage) : people;
  return `<div class="standing">${byVillage?'所属村':'あなた'}の順位　<b>${rows.findIndex(r=>r.mine)+1}位</b> / ${rows.length}${byVillage?'村':'人'}<span>貢献率　${percent(rows.find(r=>r.mine).damage)}</span></div>
    <table><thead><tr><th>順位</th><th>${byVillage?'村名':'参加者'}</th><th class="count">妖精</th><th>与ダメージ</th><th>貢献率</th></tr></thead>
    <tbody>${rows.map((row,i)=>`<tr class="${row.mine?'mine':''}">
    <td><span class="rank r${i+1}">${i===0 ? icon('crown'):''}${i+1}</span></td>
    <td><div class="who"><img src="${assets}${byVillage?'trees/stage-'+[4,3,2,1,9][row.home]:'items/harvest/'+row.avatar}.webp" alt="">
    <div><b>${row.name}</b> ${row.mine?'<em>'+(byVillage?'所属村':'あなた')+'</em>':''}
    ${record.won && !byVillage && i===0 ? '<em class="mvp">MVP</em>' : ''}
    <small>${byVillage?row.members.length+'人':villages[row.home]}<span class="inline-count">・妖精${row.count}体</span></small></div></div></td>
    <td class="count">${row.count}体</td><td>${num(row.damage)}</td><td>${percent(row.damage)}<i style="--pct:${percent(row.damage)}"></i></td></tr>`).join('')}</tbody></table>`;
}
function page(key) {
  // 長い順位表の途中で切り替えても、次に選んだ内容を先頭から読めるようにする。
  document.querySelectorAll('[data-page]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.page===key)));
  $('#report').innerHTML = key==='rewards' ? rewards() : ranking(key==='villages');
  $('#scroll').scrollTop=0;
}
function loadRecord(entry) {
  record=entry;
  result.classList.toggle('timeout',!entry.won);
  $('#outcome').textContent = entry.won ? '討伐成功' : '時間切れ';
  $('#date').textContent = entry.date;
  $('#party').innerHTML = [['time',entry.won?'討伐時間':'経過時間',entry.duration],['users','参加者',people.length+'人'],
    ['fairy','妖精',total(people,'count')+'体'],['village','参加村',villages.length+'村']]
    .map(([symbol,label,value])=>`<span>${icon(symbol)}${label}<b>${value}</b></span>`).join('');
  page('rewards');
}
$('#tabs').onclick=e=>{const tab=e.target.closest('[data-page]'); if(tab)page(tab.dataset.page)};
$('#report').onclick=e=>{
  const item=e.target.closest('[data-item]');
  if(item)detail(rewardGroups()[item.dataset.group],Number(item.dataset.item));
  if(e.target.closest('#explain'))showSheet('報酬の条件',`<h3>参加報酬</h3><p>1ダメージ以上を与えた妖精1体につき、同じボスの出現中に1回もらえます。</p>
    <h3>貢献報酬</h3><p>討伐に成功すると、自分の妖精全員の貢献率に応じて追加で抽選されます。参加報酬と同じ4種類の素材が対象で、出現率は報酬ごとに異なります。</p>
    <div class="rates">${[1,3,7,15,25].map((rate,i)=>`<div class="${record.won&&i===3?'earned':''}">${rate}%〜<br><b>${i+1}回</b></div>`).join('')}</div>
    <h3>討伐確定報酬</h3><p>討伐成功時に貢献率が1%以上なら、ユーザーごとに霊的素材を1個もらえます。</p>`);
};
$('#showHistory').onclick=()=>showSheet('討伐履歴',records.map((r,i)=>`<button class="history-entry" data-record="${i}">
  <div><b>ヨイカガリ</b><small>${r.date}</small></div><span>${r.won?'討伐成功':'時間切れ'}</span>${icon('next')}</button>`).join(''));
sheet.onclick=e=>{const btn=e.target.closest('[data-record]');if(btn){sheet.close();loadRecord(records[btn.dataset.record])}};
for(const dialog of [result,sheet]){
  dialog.querySelector('.close').onclick=()=>dialog.close();
  dialog.addEventListener('click',e=>{
    const {left,top,right,bottom}=dialog.getBoundingClientRect();
    if(e.target===dialog && (e.clientX<left||e.clientX>right||e.clientY<top||e.clientY>bottom))dialog.close();
  });
}
$('#open').onclick=()=>result.showModal();
result.onclose=()=>$('#open').focus();
loadRecord(records[0]);
result.showModal();
