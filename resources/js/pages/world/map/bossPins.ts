import {Marker,type Map as WorldMap} from 'maplibre-gl';
import axios from 'axios';
import {path,useBossBoard,type Pin} from '../components/bosses/state';
import {cellToLatLng,isValidCell} from 'h3-js';
import {MAP_ZOOM,BG_GRID_MIN_ZOOM} from './config';

export type BossMarker={
    marker:Marker;button:HTMLButtonElement;pin:Pin;bar?:HTMLElement;
    hasParty?:boolean;
    motion?:{start:number|null;duration:number};
};

// 地図の移動が止まった時にまとめて取得。移動前の通信や遅れて解決したモジュールは破棄する。
export function attachBossPins(map:WorldMap, markers:Map<number,BossMarker>){
    let request:AbortController|undefined, timer=0, closed=false, finish=0;
    let animating:BossMarker|undefined;
    const reduced=matchMedia('(prefers-reduced-motion: reduce)');
    function motionChanged(){map.triggerRepaint();}
    reduced.addEventListener('change',motionChanged);

    // 六角形の白線が薄れ始めたら出現中も紋章で示す。開催状態とタップ先は変えない。
    function resizeBosses(){
        const zoom=map.getZoom();
        // 初期倍率で予告は48px。広域では紋章の縮小を緩める。
        const iconSize=Math.max(14,Math.min(48,48*2**((zoom-MAP_ZOOM)/2)));
        for(const {pin,button} of markers.values()){
            const symbol=pin.preview || zoom<BG_GRID_MIN_ZOOM;
            button.classList.toggle('world-boss-symbol',symbol);
            if(symbol)button.style.setProperty('--boss-icon-size',iconSize+'px');
        }
    }

    function select(row:BossMarker){
        // 地図に本体がある出現中の個体だけ威嚇する。広域の紋章からは直接詳細を開く。
        if(animating===row)return;
        clearTimeout(finish);
        if(animating?.motion)animating.motion.start=null;
        animating=undefined;
        const open=()=>{
            animating=undefined;
            if(closed || markers.get(row.pin.id)!==row)return;
            if(row.motion)row.motion.start=null;
            map.triggerRepaint();
            useBossBoard.getState().open(row.pin);
        };
        if(row.motion && !reduced.matches && map.getZoom()>=BG_GRID_MIN_ZOOM){
            animating=row;
            row.motion.start=performance.now();
            map.triggerRepaint();
            finish=window.setTimeout(open,row.motion.duration);
        }else open();
    }

    // 自分の討伐隊がいるときは手前を妖精に空け、到着数は本人だけに表示する。
    function alignParty(){
        const active=useBossBoard.getState().active;
        for(const [id,row] of markers){
            const {button,pin}=row;
            if(pin.preview)continue;
            const party=active.filter(row=>row.event_id===id);
            const waiting=party.filter(row=>row.phase==='bossWaiting').length;
            row.hasParty=party.length>0;
            if(waiting)button.dataset.arrived=waiting+'体到着';
            else delete button.dataset.arrived;
            button.setAttribute('aria-label',button.title+(waiting?' 自分の妖精'+waiting+'体到着':''));
        }
        resizeBosses();
        if(!closed)map.triggerRepaint();
    }
    const unsubscribe=useBossBoard.subscribe((state,previous)=>{
        if(state.active!==previous.active)alignParty();
    });
    function draw(pins:Pin[]){
        const ids=new Set(pins.map(p=>p.id));
        for(const [id,m] of markers)if(!ids.has(id)){m.marker.remove();markers.delete(id);}
        for(const p of pins){
            let row=markers.get(p.id);
            if(row && (row.pin.preview!==p.preview || row.pin.code!==p.code)){row.marker.remove();markers.delete(p.id);row=undefined;}
            if(!row){
                const button=document.createElement('button');
                button.type='button';button.className='world-boss-pin';
                let bar:HTMLSpanElement|undefined;
                if(p.preview){
                    // 予告は全ボス共通の紋章。HPバーとモデルは出現してから用意する。
                    button.classList.add('world-boss-preview');
                }else{
                    bar=document.createElement('span');
                    const track=document.createElement('div');track.append(bar);button.append(track);
                    // モデルの準備中もHPと操作を保つ。
                    const label=document.createElement('span');
                    label.textContent=p.name;
                    button.append(label);
                }
                button.onclick=e=>{
                    e.stopPropagation();
                    const current=markers.get(p.id);
                    if(current?.button===button)select(current);
                };
                // 登録時の代表緯度・経度に丸めがあっても、マスと精霊樹と同じH3中心を使う。
                const [lat,lng]=isValidCell(p.hex)?cellToLatLng(p.hex):[p.lat,p.lng];
                const marker=new Marker({element:button}).setLngLat([lng,lat]).addTo(map);
                row={marker,button,pin:p,bar};markers.set(p.id,row);
            }
            row.pin=p;
            if(row.bar)row.bar.style.width=(100*p.hp/p.max)+'%';
            // 表示は絵だけにし、キーボード操作と読み上げでも予告中と分かる名前を付ける。
            row.button.title=p.preview?p.name+'の出現情報を見る':p.name+' HP '+p.hp+' / '+p.max;
            row.button.setAttribute('aria-label',p.preview?p.name+'の出現予告':row.button.title);
        }
        alignParty();
        useBossBoard.setState({pins});
    }
    async function refresh(){
        if(document.hidden || closed || map.isMoving())return;
        request?.abort();
        const controller=request=new AbortController();
        const b=map.getBounds();
        const params={west:b.getWest(),east:b.getEast(),south:b.getSouth(),north:b.getNorth()};
        try{
            const {data}=await axios.get<Pin[]>(path+'/map',{params,signal:controller.signal,loadingScope:false});
            if(!controller.signal.aborted && !closed)draw(data);
        }catch{if(!controller.signal.aborted && !closed)draw([]);}
    }
    function queue(){clearTimeout(timer);timer=window.setTimeout(refresh,350);}
    function stop(){request?.abort();clearTimeout(timer);}
    const interval=window.setInterval(refresh,30000);
    // ズームによる紋章への切替は開催情報の再取得を待たずに反映する。
    map.on('zoom',resizeBosses);
    map.on('movestart',stop);map.on('moveend',queue);map.on('resize',queue);
    document.addEventListener('visibilitychange',queue);
    queue();
    return ()=>{
        closed=true;unsubscribe();stop();clearInterval(interval);clearTimeout(finish);
        reduced.removeEventListener('change',motionChanged);
        map.off('zoom',resizeBosses);
        map.off('movestart',stop);map.off('moveend',queue);map.off('resize',queue);
        document.removeEventListener('visibilitychange',queue);draw([]);
        // 目的地選択に切り替えた場合も、モデルを次の描画で取り除く。
        if(map.getCanvas().isConnected)map.triggerRepaint();
    };
}
