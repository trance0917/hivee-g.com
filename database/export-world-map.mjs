// 本番へ渡すのは地図だけ。開村情報・ユーザー名・村旗・成長・独自品は取得しない。
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseEnv } from 'node:util';
import { createHash } from 'node:crypto';
import { isValidCell, getResolution, gridDisk } from 'h3-js';
import mysql from 'mysql2/promise';

const root = fileURLToPath(new URL('../', import.meta.url));
// 本番へ旧地図を転送しないよう、取込側と同じ廃止一覧を出力前に確認する。
// 初回の移行だけを済ませたDBからサービスエリアを書き出さない。
const retiredTerrains = new Set(['2026_12_22_retired_terrains.json', '2026_12_22_retired_service_area.json']
    .flatMap(file => Object.keys(JSON.parse(readFileSync(new URL('./data/' + file, import.meta.url), 'utf8')))));
const fixedTerrains = new Set(Object.keys(JSON.parse(readFileSync(new URL('./data/2026_12_22_fantasy_terrains.json', import.meta.url), 'utf8'))));

// 取込側で拒否される設定は出力時にも通知する。マスのNULLは地形の設定を継承する。
function checkSettlementFlags(code, row, cell) {
    if (!fixedTerrains.has(code.trim().toLowerCase())) return;
    for (const [field, required] of [['can_pass', true], ['is_developable', false], ['is_territory_eligible', false]]) {
        const value = row[field];
        if (cell && value === null) continue;
        if (![required, Number(required), String(Number(required))].includes(value)) {
            throw Error(code + ' は通行可・中心不可・周囲不可の固定地形です。');
        }
    }
}
const terrainFields = ['code','name','movement_cost','can_pass','is_developable','is_territory_eligible',
    'color','sort_order','harvest_seconds','created_at','updated_at'];
const cellFields = ['id','hex_id','terrain_code','latitude','longitude','prefecture_id','can_pass',
    'is_developable','is_territory_eligible','created_at','updated_at'];

export function mapPayload(terrains, villages, prefectures) {
    // 許可列だけをシリアライズし、村名や所属などの列が将来追加されても転送しない。
    const pick = (row, keys) => Object.fromEntries(keys.map(key => [key, row[key]]));
    const cells = new Set(villages.map(row => row.hex_id));
    const codes = new Set(terrains.map(row => row.code));
    const regions = new Map(prefectures.map(row => [String(row.id), row.name]));
    if (!codes.size || !cells.size || cells.size !== villages.length) throw Error('地形・マスが空または重複しています。');
    for (const terrain of terrains) {
        const code = terrain.code.trim().toLowerCase();
        if (retiredTerrains.has(code) || (code === 'park' && terrain.name === '公園・緑地')) {
            throw Error('廃止前の地形があります。マイグレーション後に地図を再出力してください。');
        }
        checkSettlementFlags(code, terrain, false);
    }
    const result = {format:'hivee-map-v1', terrains:terrains.map(row => pick(row, terrainFields)), villages:[]};
    for (const row of villages) {
        const hex = row.hex_id;
        if (!isValidCell(hex) || getResolution(hex) !== 8 || !codes.has(row.terrain_code)
            || (row.prefecture_id != null && !regions.has(String(row.prefecture_id)))) {
            throw Error('マスの地形・都道府県・H3を確認してください。' + hex);
        }
        checkSettlementFlags(row.terrain_code, row, true);
        // 開村と経路探索で参照する双方向の隣接表を、実在する解像度8のセルから再構築する。
        result.villages.push({...pick(row, cellFields), prefecture_name:regions.get(String(row.prefecture_id)) ?? null,
            neighbors:gridDisk(hex, 1).filter(id => id !== hex && cells.has(id)).sort()});
    }
    return result;
}

async function main() {
    const env = parseEnv(readFileSync(resolve(root, '.env'), 'utf8'));
    const expected = {APP_ENV:'local', APP_URL:'https://local.hivee-g.com:8081/', DB_CONNECTION:'mysql',
        DB_HOST:'host.docker.internal', DB_DATABASE:'hivee', DB_PORT:'3306'};
    if (process.argv.length !== 2 || Object.entries(expected).some(([k,v]) =>
        env[k] !== v || (process.env[k] !== undefined && process.env[k] !== v))
        || [env,process.env].some(e => e.DB_URL || e.DB_SOCKET || e.DATABASE_URL || e.APP_CONFIG_CACHE
            || (e.NODE_ENV !== undefined && !['development','local'].includes(e.NODE_ENV)))
        || existsSync(resolve(root,'bootstrap/cache/config.php'))) throw Error('ローカルの開発DB専用です。');

    const db = await mysql.createConnection({host:env.DB_HOST,port:3306,user:env.DB_USERNAME,password:env.DB_PASSWORD,
        database:env.DB_DATABASE,dateStrings:true,supportBigNumbers:true,bigNumberStrings:true,connectTimeout:5000});
    try {
        // 管理画面での地形変更中でも、3つの参照結果を同一時点に揃える。
        await db.query("SET time_zone = '+00:00'");
        await db.query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        await db.query('START TRANSACTION READ ONLY');
        const [terrains] = await db.query('SELECT ?? FROM terrains ORDER BY code', [terrainFields]);
        const [villages] = await db.query('SELECT ?? FROM villages ORDER BY id', [cellFields]);
        const [prefectures] = await db.query('SELECT id, name FROM prefectures');
        await db.commit();
        const payload = mapPayload(terrains, villages, prefectures);
        const json = JSON.stringify(payload);
        const dir = resolve(root, 'storage/app/private');
        mkdirSync(dir, {recursive:true});
        const file = resolve(dir, 'world-map.json');
        writeFileSync(file, json, {mode:0o600, flush:true});
        console.log(file, '地形', terrains.length, 'マス', villages.length,
            '隣接', payload.villages.reduce((n,cell)=>n+cell.neighbors.length,0));
        console.log('SHA256', createHash('sha256').update(json).digest('hex'));
    } finally {
        await db.end();
    }
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    main().catch(error => { console.error('地図の出力失敗', error.code ?? error.message); process.exitCode = 1; });
}
