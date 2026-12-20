// 数字は調整用。画面見本の出現・妖精・在庫だけを保持し、ゲームのデータには接続しない。
const ranks = ['ノーマル','レア','スーパーレア','エピック'];
const cutoffs = [1,3,7,15,25];
const kinds = ['狩猟','採集'];
const fairies = [
  { name:'はち', lv:24, type:0, hp:280, bag:70, road:'4マス・38秒' },
  { name:'はっちゃん', lv:10, type:1, hp:190, bag:0, road:'6マス・56秒' },
  { name:'はぴこ', lv:48, type:1, hp:510, bag:20, road:'9マス・1分22秒' },
  { name:'とこはる', lv:18, type:0, hp:80, bag:0, road:'3マス・29秒' }
];
// この見本ではボス戦で使用可能な品だけを定義。回復品は現地で直接使うため候補に含めない。
const supplies = [
  ['攻撃力',    ['陽光の果実','紅蓮の果実','暁天の果実'], [10,30,50], [6,2,0]],
  ['攻撃回数',  ['そよ風の羽','疾風の羽','神風の羽'], [1,2,3], [4,0,1]],
  ['最大HP',    ['朝露の雫','清泉の雫','生命の雫'], [10,30,50], [3,2,0]],
  ['被ダメージ',['若葉の加護','古樹の加護','精霊の加護'], [20,40,60], [0,2,1]]
].flatMap(([effect,names,values,stock],group)=>names.map((name,tier)=>({
  group,tier,name,amount:values[tier],stock:stock[tier],
  label:effect+(group===3?' −':' ＋')+values[tier]+(group===1?'回':'%')
})));
const heals = [30,50,100,200];
const bosses = [
  { id:'tomori', artRow:null, title:'ヨイカガリ', area:'深海', hp:6000, counter:45, exp:60, affinity:[90,125],
    drops:['吸盤','夜光墨','発光腺','提灯'], rates:[[76,20,4,0],[45,35,17,3],[60,28,10,2]] },
  { id:'shio', artRow:0, title:'ベニガラ', area:'浅瀬', hp:1500, counter:20, exp:45, affinity:[100,125],
    drops:['巻き貝','大ばさみ','紅珊瑚','虹真珠'], rates:[[85,14,1,0],[58,30,11,1],[68,24,7,1]] },
  { id:'gonta', artRow:1, title:'ザンガ', area:'山', hp:3600, counter:32, exp:55, affinity:[125,100],
    drops:['革袋','赤鉢巻','紅葉の留め具','金印'], rates:[[80,17,3,0],[51,32,15,2],[65,25,9,1]] },
  { id:'yuki', artRow:2, title:'シラハヤテ', area:'高山', hp:9600, counter:60, exp:75, affinity:[125,85],
    drops:['綿毛','風切羽','紅羽','氷冠'], rates:[[70,24,6,0],[40,36,20,4],[55,30,12,3]] }
].map((b,i)=>{
  // 本体と同じ固有名から、初期素材名を一度だけ組み立てる。
  const prefix = b.title+'の';
  return {...b, drops:b.drops.map(n=>prefix+n), souls:['息吹','残響','魂火','御魂'].map(n=>prefix+n),
    cell:i, start:'2026-12-15T18:00', day:'2026-12-15', end:21, period:30,
    lead:[24,0,6,48][i], hpScale:100, atkScale:100};
});

function sortie(index) {
  const f=fairies[index];
  return {...f, index, buffs:[0,0,0,0], limit:1+Math.floor(f.lv/12), damage:0, xp:0, last:null};
}
const maxHits = f=>1+Math.floor(f.lv/12)+f.buffs[1];
const maxHP = f=>Math.floor((90+f.lv*10)*(100+f.buffs[2])/100);
const bossHP = b=>Math.floor(b.hp*b.hpScale/100);
const counter = b=>Math.floor(b.counter*b.atkScale/100);
const draws = (damage,b)=>cutoffs.filter(n=>damage*100>=bossHP(b)*n).length;

// 初期武器＋10%を仮装備。予測も戦闘も同じ整数式を使い、最後の一撃には反撃しない。
function stats(b,f) {
  return {
    hit:Math.floor((18+2*f.lv)*110*(100+f.buffs[0])*b.affinity[f.type]/1000000),
    taken:Math.floor(counter(b)*(100-f.buffs[3])/100)
  };
}
function strike(b,enemy,f) {
  const {hit,taken}=stats(b,f);
  const actual=Math.min(hit,enemy.hp);
  enemy.hp-=actual;
  f.damage+=actual;
  f.xp+=b.exp;
  if (enemy.hp) f.hp=Math.max(0,f.hp-taken);
}
function predict(b,hp,f,limit) {
  const copy={...f}, dummy={hp};
  let hits=0;
  while (hits<limit && dummy.hp && copy.hp) {
    strike(b,dummy,copy);
    hits++;
  }
  return {hits, damage:copy.damage-f.damage, remaining:copy.hp};
}

// 手動で時刻を進める試作。開始時の上限をコピーし、参加した妖精ごとに一巡一撃を守る。
function fight(b,battle) {
  const active=battle.party.filter(f=>!f.left);
  const turns=active.map(f=>({f,limit:f.limit,damage:f.damage,hits:0}));
  for(let i=0; i<Math.max(0,...turns.map(t=>t.limit)) && battle.hp; i++) {
    for (const t of turns) {
      if (!battle.hp) break;
      if (!t.f.hp || i>=t.limit) continue;
      strike(b,battle,t.f);
      t.hits++;
      if (!t.f.hp) t.f.left='戦闘不能';
    }
  }
  for (const {f,limit,damage,hits} of turns) {
    f.last={time:battle.next,limit,hits,damage:f.damage-damage};
  }
  battle.next+=b.period;
}
