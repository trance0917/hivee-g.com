/* Web 版の素材とスタイルは共通資料から web/ を参照する。 */
// ブラウザー内だけで操作する画面見本。プロフィールと装備・勲章の内容はサンプル。
const el = id => document.getElementById(id);
const images = '../../web/public/assets/images/';
const imageFor = code => images + 'items/' + code + '.webp';
const people = {
  other: { id: 21, name: 'こはる', textId: 'koharu', avatar: 'harvest/chamomile_blossom', village: '風見の村',
    visited: 24, mastery: 386, mastered: 2, contribution: 82.4, rare: 128, super: 31, epic: 4, medals: [0, 1, 2, 3], fairies: [0, 1, 2] },
  self: { id: 32, name: 'すず', textId: 'suzu', avatar: null, village: '朝露の村',
    visited: 15, mastery: 212, mastered: 1, contribution: 34.6, rare: 46, super: 12, epic: 1, medals: [0, 2], fairies: [1] }
};
const viewer = people.self;
// フォロー関係は画面見本の中でだけ変更する。
const villagers = [
  viewer, people.other,
  {id: 40, name: 'ひなた', avatar: 'harvest/rice'},
  {id: 41, name: 'なぎ', avatar: 'harvest/snow_crystal'},
  {id: 42, name: '灯', avatar: 'harvest/fossil_amber'}
];
const follows = new Map([
  [viewer.id, new Set([40])], [people.other.id, new Set([viewer.id, 40, 41])],
  [40, new Set([people.other.id])], [41, new Set()], [42, new Set([people.other.id])]
]);
let visibleList = 'out';
function renderConnections() {
  const outgoing = follows.get(person.id);
  const incoming = villagers.filter(villager => follows.get(villager.id).has(person.id));
  const toggle = el('follow-toggle');
  toggle.hidden = viewer.id === person.id;
  const isFollowing = follows.get(viewer.id).has(person.id);
  toggle.setAttribute('aria-pressed', String(isFollowing));
  toggle.textContent = isFollowing ? 'フォロー中' : 'フォローする';
  el('out-count').textContent = outgoing.size.toLocaleString('ja-JP');
  el('in-count').textContent = incoming.length.toLocaleString('ja-JP');
  document.querySelectorAll('[data-list]').forEach(button => {
    button.setAttribute('aria-pressed', String(button.dataset.list === visibleList));
  });
  const members = visibleList === 'out' ? villagers.filter(villager => outgoing.has(villager.id)) : incoming;
  const list = el('connection-list');
  list.replaceChildren();
  for (const member of members) {
    const row = document.createElement('li');
    const icon = document.createElement('span');
    icon.className = 'contact-icon';
    icon.setAttribute('aria-hidden','true');
    if (member.avatar) icon.append(imageTag(imageFor(member.avatar)));
    else icon.textContent = member.name[0];
    row.append(icon, member.name);
    list.append(row);
  }
  if (!members.length) {
    const empty = document.createElement('li');
    empty.textContent = visibleList === 'out' ? 'まだフォローしていません' : 'フォロワーはまだいません';
    list.append(empty);
  }
}
el('follow-toggle').addEventListener('click', () => {
  if (viewer.id === person.id) return;
  const myFollows = follows.get(viewer.id);
  if (myFollows.has(person.id)) myFollows.delete(person.id);
  else myFollows.add(person.id);
  renderConnections();
});
document.querySelectorAll('[data-list]').forEach(button => button.addEventListener('click', () => {
  visibleList = button.dataset.list;
  renderConnections();
}));
const fairies = [
  // 真珠の見本にはアコヤ真珠の移動先である浅瀬の採集レアの画像を使う。
  { name: 'つむぎ', level: 18, grade: 3, kind: 'gatherer', gear: {
    weapon: ['芽吹きの杖', 'equipment/bud_staff'], amulet: ['真珠のお守り', 'harvest/hijiki'] } },
  { name: 'あかね', level: 12, grade: 3, kind: 'hunter', gear: { weapon: ['若枝の弓', 'equipment/twig_bow'] } },
  { name: 'みどり', level: 5, grade: 1, kind: 'gatherer', gear: { weapon: ['若葉の鎌', 'equipment/leaf_sickle'] } }
];
const medals = [
  { name: '森の案内人', pin: 'forest', detail: '森の狩場で熟練度100%を達成した勲章。' },
  { name: '稲穂の守り手', pin: 'rice', detail: '農地での収穫クエストを達成した勲章。' },
  { name: '旅の道しるべ', pin: 'travel', detail: '異なる10か所の狩場で収穫した勲章。' },
  { name: '集いの証', pin: 'gather', detail: '仲間との合同収穫クエストを達成した勲章。' }
];
const slots = [
  ['head', '頭', 33, 9], ['amulet', 'お守り', 81, 19], ['body', '服', 51, 28],
  ['weapon', '武器', 18, 45], ['arms', '腕', 82, 48], ['belt', 'ベルト', 51, 52], ['feet', '靴', 49, 81]
];
let person, fairyIndex = 0, expandedMedal = null;
const dialog = el('profile');
function imageTag(src) {
  const img = document.createElement('img');
  img.alt = '';
  img.src = src;
  return img;
}
function renderFairy() {
  const f = fairies[person.fairies[fairyIndex]];
  el('portrait').src = images + 'characters/select-' + f.kind + '-' + f.grade + '.png';
  el('portrait').alt = f.name + 'の立ち絵';
  // 系統を示す基本紋章はグレード1の画像を使う。
  el('emblem').src = images + 'characters/emblem-' + f.kind + '-1.png';
  el('emblem').alt = f.kind === 'hunter' ? '狩猟系' : '採集系';
  el('fairy-name').textContent = f.name;
  el('fairy-level').textContent = 'Lv. ' + f.level;
  el('page').textContent = (fairyIndex + 1) + ' / ' + person.fairies.length;
  document.querySelector('.pager').hidden = person.fairies.length < 2;
  el('equipment-info').hidden = true;
  el('slots').replaceChildren(...slots.map(([type, label, x, y]) => {
    const item = f.gear[type];
    const button = document.createElement('button');
    button.className = item ? 'slot filled' : 'slot';
    const mirror = f.kind === 'hunter' && (type === 'weapon' || type === 'arms');
    button.style.left = (mirror ? 100 - x : x) + '%';
    button.style.top = y + '%';
    const info = label + ' · ' + (item ? item[0] : '未装備');
    button.setAttribute('aria-label', info);
    button.setAttribute('aria-pressed', 'false');
    if (item) button.append(imageTag(imageFor(item[1])));
    else {
      const text = document.createElement('small');
      text.textContent = label;
      button.append(text);
    }
    button.addEventListener('click', () => {
      const show = button.getAttribute('aria-pressed') === 'false';
      el('slots').querySelector('[aria-pressed=true]')?.setAttribute('aria-pressed', 'false');
      button.setAttribute('aria-pressed', String(show));
      el('equipment-info').textContent = info;
      el('equipment-info').hidden = !show;
    });
    return button;
  }));
}
function hideMedal() {
  expandedMedal?.setAttribute('aria-expanded', 'false');
  expandedMedal = null;
  el('medal-info').hidden = true;
}
function positionBubble() {
  if (!expandedMedal) return;
  const parent = document.querySelector('.honors').getBoundingClientRect();
  const button = expandedMedal.getBoundingClientRect();
  const bubble = el('medal-info');
  const center = button.left + button.width / 2 - parent.left;
  const left = Math.max(0, Math.min(parent.width - bubble.offsetWidth, center - bubble.offsetWidth / 2));
  bubble.style.left = left + 'px';
  bubble.style.top = (button.top - parent.top - bubble.offsetHeight - 7) + 'px';
  bubble.style.setProperty('--pointer', (center - left - 4) + 'px');
}
function renderMedals() {
  hideMedal();
  el('medals').replaceChildren(...person.medals.map(index => {
    const m = medals[index], button = document.createElement('button');
    button.className = 'medal ' + m.pin;
    button.setAttribute('aria-label', m.name);
    button.setAttribute('aria-controls', 'medal-info');
    button.setAttribute('aria-expanded', 'false');
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox','0 0 28 32');
    svg.setAttribute('aria-hidden','true');
    const use = document.createElementNS(svg.namespaceURI, 'use');
    use.setAttribute('href', '#pin-' + m.pin);
    svg.append(use);
    button.append(svg);
    button.addEventListener('click', () => {
      const alreadyOpen = expandedMedal === button;
      hideMedal();
      if (alreadyOpen) return;
      expandedMedal = button;
      button.setAttribute('aria-expanded', 'true');
      const box = el('medal-info');
      box.querySelector('b').textContent = m.name;
      box.querySelector('p').textContent = m.detail;
      box.hidden = false;
      positionBubble();
    });
    return button;
  }));
}
function resetComposer() {
  el('message').value = '';
  el('send').disabled = true;
  el('feedback').hidden = true;
}
function openProfile(key) {
  person = people[key];
  fairyIndex = 0;
  el('username').textContent = person.name;
  el('handle').textContent = '@' + person.textId;
  el('avatar').hidden = !person.avatar;
  if (person.avatar) el('avatar').src = imageFor(person.avatar);
  el('initial').textContent = person.name.slice(0,1);
  el('initial').hidden = !!person.avatar;
  el('village').textContent = person.village;
  for (const key of ['visited', 'mastery', 'mastered', 'rare', 'super', 'epic']) {
    el(key).textContent = person[key].toLocaleString('ja-JP');
  }
  el('contribution').textContent = person.contribution + ' pt';
  visibleList = 'out';
  renderConnections();
  renderMedals();
  renderFairy();
  resetComposer();
  el('composer').hidden = person.id === viewer.id;
  el('message').disabled = person.id === viewer.id;
  el('recipient').textContent = person.name + '（@' + person.textId + '）';
  dialog.showModal();
  dialog.scrollTop = 0;
}
document.querySelectorAll('[data-profile]').forEach(button => button.addEventListener('click', () => openProfile(button.dataset.profile)));
el('close').addEventListener('click', () => dialog.close());
el('locate').addEventListener('click', () => {
  el('marker').textContent = person.village;
  el('marker').hidden = false;
  document.body.classList.add('located');
  dialog.close();
});
function switchFairy(delta) {
  const size = person.fairies.length;
  fairyIndex = (fairyIndex + delta + size) % size;
  renderFairy();
}
el('prev').addEventListener('click', () => switchFairy(-1));
el('next').addEventListener('click', () => switchFairy(1));
document.addEventListener('click', event => {
  if (!event.target.closest('.medal, .bubble')) hideMedal();
});
dialog.addEventListener('cancel', event => {
  if (expandedMedal) { event.preventDefault(); hideMedal(); }
});
window.addEventListener('resize', positionBubble);
el('message').addEventListener('input', () => {
  el('send').disabled = !el('message').value.trim() || person.id === viewer.id;
  el('feedback').hidden = true;
});
el('composer').addEventListener('submit', event => {
  event.preventDefault();
  const message = el('message').value.trim();
  if (person.id === viewer.id || !message || Array.from(message).length > 100) return;
  const entry = document.createElement('p');
  entry.className = 'direct';
  entry.textContent = '［個人］' + person.name + '（@' + person.textId + '）へ：' + message;
  el('log').append(entry);
  el('log').scrollTop = el('log').scrollHeight;
  resetComposer();
  el('feedback').hidden = false;
});
el('view-log').addEventListener('click', () => dialog.close());
openProfile(new URLSearchParams(location.search).get('view') === 'self' ? 'self' : 'other');
