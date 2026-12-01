-- 地形別エピック初期値。items.description と terrains.epic_item_id の追加後に実行する。
-- 手動実行時は全体を1トランザクションで実行する。登録済みの品目と割当は保持する。

-- 平地
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'windbound_susuki', '風結びのススキ', '穂を振ると、拾った日の風がひと吹きだけ戻ってくる。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'windbound_susuki');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'windbound_susuki')
WHERE code = 'plain' AND epic_item_id IS NULL;

-- 農地
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'stargrain_ear', '星粒稲の黄金穂', '籾の一粒一粒に、小さな星が透けて見える稲穂。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'stargrain_ear');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'stargrain_ear')
WHERE code = 'farmland' AND epic_item_id IS NULL;

-- 公園・緑地
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'four_seasons_flower', '四季咲きの押し花', '春は桜、夏はアジサイ、秋はキンモクセイ、冬はツバキに姿を変える。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'four_seasons_flower');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'four_seasons_flower')
WHERE code = 'park' AND epic_item_id IS NULL;

-- ショッピングモール
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'after_hours_carousel', '閉店後の回転飾り', '閉店の音楽が流れると、ガラスケースの中の小さな店が一軒ずつ灯る。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'after_hours_carousel');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'after_hours_carousel')
WHERE code = 'mall' AND epic_item_id IS NULL;

-- 大都市
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'citylight_glass', '夜景を封じた窓硝子', '指先ほどの窓の向こうで、無数のビルの明かりが瞬く。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'citylight_glass');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'citylight_glass')
WHERE code = 'metropolis' AND epic_item_id IS NULL;

-- 沿岸
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'tidal_conch', '潮鳴りの巻貝', '耳に当てると、拾った海岸に打ち寄せる今の波が聞こえる。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'tidal_conch');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'tidal_conch')
WHERE code = 'coast' AND epic_item_id IS NULL;

-- 川
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'river_dragon_scale', '川龍の水晶鱗', '水をかけると、透明な鱗の中に川を遡る龍の影が走る。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'river_dragon_scale');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'river_dragon_scale')
WHERE code = 'river' AND epic_item_id IS NULL;

-- 神社
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'white_fox_bell_rope', '白狐の鈴緒', '風もないのにひとりでに揺れ、白狐が通ったときだけ鈴の音がする。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'white_fox_bell_rope');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'white_fox_bell_rope')
WHERE code = 'shrine' AND epic_item_id IS NULL;

-- 寺院
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'dawn_bell_lotus_seed', '朝鐘を宿す蓮の種', '夜明けに殻の内側から、遠くの鐘を打つ音が一度だけ響く。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'dawn_bell_lotus_seed');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'dawn_bell_lotus_seed')
WHERE code = 'temple' AND epic_item_id IS NULL;

-- ランドマーク
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'sunset_kaleidoscope', '夕映えの万華鏡', 'のぞくたび、その場所から見える夕焼けが模様になる。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'sunset_kaleidoscope');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'sunset_kaleidoscope')
WHERE code = 'landmark' AND epic_item_id IS NULL;

-- 川沿い
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'firefly_reed_flute', '蛍火を編んだ葦笛', '吹くと音の代わりに蛍のような光がこぼれ、岸辺を照らす。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'firefly_reed_flute');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'firefly_reed_flute')
WHERE code = 'riverside' AND epic_item_id IS NULL;

-- 温泉地
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'spring_keeper_agate', '湯守の瑪瑙', '湯気を閉じ込めた縞模様の石。雪の中でも手のひらほどの温かさがある。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'spring_keeper_agate');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'spring_keeper_agate')
WHERE code = 'hotspring' AND epic_item_id IS NULL;

-- 遊園地
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'starlit_ferris_wheel', '星巡りの観覧車模型', '夜になると小さなゴンドラが回り、窓にその季節の星座が映る。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'starlit_ferris_wheel');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'starlit_ferris_wheel')
WHERE code = 'amusement' AND epic_item_id IS NULL;

-- 森
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'ancient_tree_bud', '千年樹の眠り芽', '古木の根元で拾える芽。耳を寄せると、葉ずれの音がする。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'ancient_tree_bud');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'ancient_tree_bud')
WHERE code = 'forest' AND epic_item_id IS NULL;

-- 山
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'thunder_peak_crystal', '雷を抱く山晶', '稲妻の形の亀裂が入った石。嵐の前には亀裂の奥が青白く光る。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'thunder_peak_crystal');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'thunder_peak_crystal')
WHERE code = 'mountain' AND epic_item_id IS NULL;

-- 高山
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'cloudsea_fleece', '雲海の羊毛', '雲の上を渡る白い獣の毛。手を離すとゆっくり空へ浮く。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'cloudsea_fleece');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'cloudsea_fleece')
WHERE code = 'high_mountain' AND epic_item_id IS NULL;

-- 港
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'lighthouse_keeper_lantern', '灯台守の光彩堂', '消えかけた灯台の光を一筋だけ閉じ込めた、小さなガラスの灯籠。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'lighthouse_keeper_lantern');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'lighthouse_keeper_lantern')
WHERE code = 'port' AND epic_item_id IS NULL;

-- 鉱山
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'star_vein_ore', '星脈鉱', '割れ目に星空のような鉱脈が走る。暗いほど粒が鮮やかに光る。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'star_vein_ore');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'star_vein_ore')
WHERE code = 'mine' AND epic_item_id IS NULL;

-- 浅瀬
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'rainbow_coral', '虹を編む珊瑚片', '波が引いたあと、水滴の間に虹を何本も張る小さな枝珊瑚。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'rainbow_coral');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'rainbow_coral')
WHERE code = 'shallow_sea' AND epic_item_id IS NULL;

-- 海
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'tide_whale_songstone', '潮鯨の歌石', '大海を巡る鯨の歌を覚えた丸い石。水に沈めると低い声が響く。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'tide_whale_songstone');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'tide_whale_songstone')
WHERE code = 'sea' AND epic_item_id IS NULL;

-- 深海
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'abyss_light_pearl', '深淵灯の真珠', '真珠の芯で青い光が点滅する。深海生物の灯りに似ている。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'abyss_light_pearl');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'abyss_light_pearl')
WHERE code = 'deepsea' AND epic_item_id IS NULL;

-- 工業地帯
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'spark_bloom_spring', '火の粉を咲かせるゼンマイ', '巻いて放すと、回転に合わせて火の粉が花びらの形に散る。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'spark_bloom_spring');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'spark_bloom_spring')
WHERE code = 'industrial' AND epic_item_id IS NULL;

-- 大学・研究所
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'unknown_constellation_plate', '未知の星座の乾板', '研究用の古い写真乾板。既知の星図にない星の並びが写っている。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'unknown_constellation_plate');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'unknown_constellation_plate')
WHERE code = 'university' AND epic_item_id IS NULL;

-- 病院
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'sunwarm_glass_bead', 'ぬくもりを宿す硝子玉', '日の当たる病室の窓辺で生まれる。握ると、日だまりの温かさが戻る。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'sunwarm_glass_bead');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'sunwarm_glass_bead')
WHERE code = 'hospital' AND epic_item_id IS NULL;

-- ターミナル駅
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'last_train_ticket', '終電の銀切符', '終電が出たあと、行き先の欄にその夜の月の名前が浮かぶ。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'last_train_ticket');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'last_train_ticket')
WHERE code = 'station' AND epic_item_id IS NULL;

-- 湿地
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'mistweaver_wing', '霧織りイトトンボの翅', '露が付くと翅脈の間に白い霧がたまり、翅の輪郭が消える。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'mistweaver_wing');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'mistweaver_wing')
WHERE code = 'wetland' AND epic_item_id IS NULL;

-- スタジアム
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'cheering_leather_ball', '歓声を宿す革球', '両手で包むと、試合が決まった瞬間の歓声がかすかに聞こえる。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'cheering_leather_ball');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'cheering_leather_ball')
WHERE code = 'stadium' AND epic_item_id IS NULL;

-- 空港
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'cloudtop_wind_vane', '雲上の風向計', '滑走路の形をした台に載った風向計。風のない室内でも、上空の風を指す。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'cloudtop_wind_vane');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'cloudtop_wind_vane')
WHERE code = 'airport' AND epic_item_id IS NULL;

-- 遺跡
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'dawn_star_chart', '夜明けの星盤', '朝日にかざすと、欠けた盤面に古い星図の続きが浮かぶ。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'dawn_star_chart');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'dawn_star_chart')
WHERE code = 'ruin' AND epic_item_id IS NULL;

-- 橋
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'bridge_shadow_thread', '橋影を渡る銀糸', '橋の影の両端に張る銀色の繊維。水に触れると弦のように鳴る。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'bridge_shadow_thread');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'bridge_shadow_thread')
WHERE code = 'bridge' AND epic_item_id IS NULL;

-- ダム
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'lakebed_treering_stone', '湖底の年輪石', '水没した森の年輪を宿した石。濡らすと輪の奥に木立の影が映る。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'lakebed_treering_stone');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'lakebed_treering_stone')
WHERE code = 'dam' AND epic_item_id IS NULL;

-- 城
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'moon_turret_tile', '月見櫓の銀瓦', '月明かりの下で、瓦の表面にかつての天守の影が映る。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'moon_turret_tile');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'moon_turret_tile')
WHERE code = 'castle' AND epic_item_id IS NULL;

-- 駐屯地・基地
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'beacon_lens', '烽火灯のレンズ', '古い見張り台の信号灯に使われた硝子。夕日を通すと遠くに赤い点を結ぶ。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'beacon_lens');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'beacon_lens')
WHERE code = 'base' AND epic_item_id IS NULL;

-- 砂漠
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'mirage_glass_rose', '蜃気楼の硝子薔薇', '熱い砂の上でだけ、透明な花びらの中にオアシスが見える。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'mirage_glass_rose');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'mirage_glass_rose')
WHERE code = 'desert' AND epic_item_id IS NULL;

-- 廃村
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'homecoming_lamp', '帰りを待つ軒灯', '住む人が去った家の小さな灯り。日暮れに、誰かを迎えるように灯る。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'homecoming_lamp');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'homecoming_lamp')
WHERE code = 'abandoned' AND epic_item_id IS NULL;

-- サービスエリア
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'journey_amber_candy', '旅路の琥珀糖', '割ると断面に、旅人が通ってきた道が細い金の線で現れる。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'journey_amber_candy');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'journey_amber_candy')
WHERE code = 'service-area' AND epic_item_id IS NULL;

-- 渓谷
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'waterfall_rainbow_geode', '滝虹を抱く晶洞', '割れた石の内側に、滝にかかった虹が小さく残っている。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'waterfall_rainbow_geode');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'waterfall_rainbow_geode')
WHERE code = 'valley' AND epic_item_id IS NULL;

-- 雪原
INSERT INTO items (code, name, description, category_id, unit_weight)
SELECT 'winter_star_snowflake', '冬星の永久雪華', '手のひらに乗せても溶けず、六つの枝先に冬の星がまたたく雪の結晶。', (SELECT id FROM item_categories WHERE code = 'harvest'), 10
WHERE NOT EXISTS (SELECT 1 FROM items WHERE code = 'winter_star_snowflake');
UPDATE terrains SET epic_item_id = (SELECT id FROM items WHERE code = 'winter_star_snowflake')
WHERE code = 'snowfield' AND epic_item_id IS NULL;
