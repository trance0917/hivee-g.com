import { cellToLatLng, isValidCell } from 'h3-js';
import type { RegisteredHex } from './registeredHexLayer';

// 静的ファイルに村の情報を入れない。座標は全クライアントで H3 の中心から復元する。
type Land = { hex_id: string; terrain_code: string };
type Rules = { can_pass: boolean; is_developable: boolean; is_territory_eligible: boolean };
type Terrain = Rules & { code: string; name: string; color: string; settlement_locked: boolean };
type Dynamic = Partial<Rules> & {
    hex_id: string; center_hex_id?: string; name?: string; level?: number; flag_url?: string;
    expired?: boolean; has_village_items?: boolean; can_found?: boolean;
};
type Bounds = { south: number; north: number; west: number; east: number };
type Entry = {
    type: 'terrains' | 'cells'; region: string; file: string; version: string; updated_at: string;
    size: number; raw_size: number; count: number; checksum: string;
};
export type Manifest = { schema: 1; version: string; updated_at: string; files: Entry[] };
export type Snapshot = { manifest: Manifest; checkedAt: number; parts: Record<string, ArrayBuffer> };

function ensure(value: unknown): asserts value {
    if (!value) throw new Error('地形データの形式またはチェックサムが不正です');
}

async function sha256(data: ArrayBuffer) {
    const hash = new Uint8Array(await crypto.subtle.digest('SHA-256', data));
    return Array.from(hash, byte => byte.toString(16).padStart(2, '0')).join('');
}

export async function validateManifest(manifest: Manifest) {
    // 保存データも再検証する。ファイル名は相対パスや任意のURLとして解釈させない。
    ensure(manifest.schema === 1 && Array.isArray(manifest.files) && Number.isFinite(Date.parse(manifest.updated_at)));
    const names = new Set<string>();
    for (const f of manifest.files) {
        ensure(f.type === 'terrains' ? f.region === 'global' : f.type === 'cells' && /^[a-z0-9-]+$/.test(f.region));
        ensure(/^[a-f0-9]{64}$/.test(f.version) && f.checksum === 'sha256:' + f.version);
        const name = f.type + '-' + f.region;
        ensure(!names.has(name) && f.file === name + '-' + f.version + '.json.gz');
        names.add(name);
        ensure(Number.isSafeInteger(f.size) && f.size > 0 && Number.isSafeInteger(f.raw_size) && f.raw_size > 0
            && Number.isSafeInteger(f.count) && f.count >= 0 && Number.isFinite(Date.parse(f.updated_at)));
    }
    const files = new TextEncoder().encode(JSON.stringify(manifest.files.map(f => f.file)));
    ensure(names.has('terrains-global') && await sha256(files.buffer) === manifest.version);
}

type Point = { id: string; lat: number; lng: number; terrain: Terrain };
export type Atlas = { bins: Map<number, Point[]>; points: Map<string, Point> };

// 約0.1度ごとの索引を一度だけ構築。画面移動のたびに全マスを走査・座標変換しない。
const bin = (value: number) => Math.floor(value * 10);
const key = (y: number, x: number) => y * 4000 + x;

export async function buildAtlas({ manifest, parts }: Snapshot): Promise<Atlas> {
    await validateManifest(manifest);
    const master = new Map<string, Terrain>();
    const bins = new Map<number, Point[]>();
    const points = new Map<string, Point>();
    const decoder = new TextDecoder('utf-8', { fatal: true });
    // manifest の並びによらずマスタを先に読み、県境の重複も全地域を通じて検出する。
    for (const f of [...manifest.files].sort((a, b) => Number(b.type === 'terrains') - Number(a.type === 'terrains'))) {
        const bytes = parts[f.file];
        ensure(bytes instanceof ArrayBuffer && bytes.byteLength === f.raw_size && await sha256(bytes) === f.version);
        const rows = JSON.parse(decoder.decode(bytes));
        ensure(Array.isArray(rows) && rows.length === f.count);
        if (f.type === 'terrains') {
            for (const t of rows as Terrain[]) {
                ensure(typeof t.code === 'string' && t.code && !master.has(t.code)
                    && typeof t.name === 'string' && typeof t.color === 'string'
                    && [t.can_pass, t.is_developable, t.is_territory_eligible, t.settlement_locked].every(v => typeof v === 'boolean'));
                master.set(t.code, t);
            }
            ensure(master.size);
            continue;
        }
        for (const row of rows as Land[]) {
            const id = row.hex_id;
            const terrain = master.get(row.terrain_code);
            ensure(terrain && typeof id === 'string' && /^88[0-9a-f]{13}$/.test(id) && isValidCell(id) && !points.has(id));
            const [latitude, longitude] = cellToLatLng(id);
            const point = { id, terrain, lat: +latitude.toFixed(7), lng: +longitude.toFixed(7) };
            points.set(id, point);
            const k = key(bin(point.lat), bin(point.lng));
            const bucket = bins.get(k) ?? [];
            bucket.push(point);
            bins.set(k, bucket);
        }
    }
    return { bins, points };
}

function inBounds(atlas: Atlas, { south, north, west, east }: Bounds): Point[] {
    const result: Point[] = [];
    const scan = (left: number, right: number) => {
        // 広域では空の区画を列挙するより、登録済みの地点だけ調べるほうが軽い。
        const add = (p: Point) => {
            if (p.lat >= south && p.lat <= north && p.lng >= left && p.lng <= right) result.push(p);
        };
        if ((bin(north) - bin(south) + 1) * (bin(right) - bin(left) + 1) > atlas.points.size) {
            atlas.points.forEach(add);
            return;
        }
        for (let y = bin(south); y <= bin(north); y++) {
            for (let x = bin(left); x <= bin(right); x++) atlas.bins.get(key(y, x))?.forEach(add);
        }
    };
    if (west <= east) scan(west, east);
    else {
        scan(west, 180);
        scan(-180, east);
    }
    return result;
}

function station(t: Terrain, d?: Dynamic) {
    return !t.settlement_locked && !d?.expired && (d?.is_developable ?? t.is_developable);
}

export function combineTerrain(atlas: Atlas, bounds: Bounds, payload: unknown, selecting: boolean): RegisteredHex[] {
    const cells = (payload as { cells?: Dynamic[] })?.cells;
    if (!Array.isArray(cells)) throw new Error('村の状態を取得できませんでした');
    // 毎回作り直し、消えた村・旗・在庫を前の応答から引き継がない。
    const changes = new Map(cells.map(cell => [cell.hex_id, cell]));
    return inBounds(atlas, bounds).map(({ id, terrain: t }) => {
        const d = changes.get(id);
        let center = d?.center_hex_id;
        if (!selecting && center) {
            const home = atlas.points.get(center);
            if (!home || !station(home.terrain, changes.get(center))) center = undefined;
        }
        return {
            hex_id: id, terrain_code: t.code, terrain_name: t.name, terrain_color: t.color,
            name: d?.name ?? '', level: d?.level ?? 1, is_developable: center === id,
            has_village_items: d?.has_village_items ?? false,
            ...(d?.flag_url && { flag_url: d.flag_url }),
            // 開村候補・既存村への入村可否は画面外の6マスを知るサーバーの結果だけを使う。
            ...(selecting ? { center_hex_id: center ?? null, can_found: d?.can_found === true } : {
                ...(center && { center_hex_id: center }),
                can_station: station(t, d), can_pass: d?.can_pass ?? t.can_pass,
                is_territory_eligible: !t.settlement_locked && (d?.is_territory_eligible ?? t.is_territory_eligible),
            }),
        };
    });
}
