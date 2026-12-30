# Hivee 仕様と実装の整合性点検

2026年12月20日。初回点検後、API制限、村チャット、奉納案内、貢献率表示、回復後の派遣、注文照会の6件を修正。旧経験値の扱い、マス削除、通行の3件は[運用方針](DECISIONS.md)を確認した。実データの更新は行っていない。本番反映・実環境での再現は未確認。

この点検の38地形は当時の初期マスタを指す。12月22日の[14地形の廃止](ARCHITECTURE.md#terrain-retirement)、[6地形の追加](ARCHITECTURE.md#fantasy-terrains)、[湖の追加](ARCHITECTURE.md#lake-terrain)、[墓地の追加](ARCHITECTURE.md#cemetery-terrain)後の構成は、[32地形の通常品](terrain_resources_proposal.md)と[共通エピック](TERRAIN_EPICS.md)を参照。

## データと回数制限

<a id="exp-migration"></a>
### 1. 旧経験値表のLvと累計EXPが食い違う

[新しい表](../web/config/progression.php)は[決定した計算式](GAME_RULES.md#精霊樹と妖精の必要exp)と一致する。変更前の表（Git `9b30a7a`）で育てたデータが残る場合、次の加算で結果が変わる。

| 対象 | 旧データでの確認例 | 現行処理 |
| --- | --- | --- |
| 妖精 | Lv30、累計24,650 EXPに1 EXP加算 | [経験値付与](../web/app/Services/ExperienceService.php)の59〜60行で累計から再計算する。新Lv18は22,800、新Lv19は26,000なのでLv18に下がる。新Lv30は81,200。 |
| 精霊樹 | Lv100、累計534,600 EXPに好み以外のノーマル収穫物を1個奉納 | [確認時](../web/app/Services/SpiritTreeOffering.php)はLv上限のため残り0。[確定時](../web/app/Services/SpiritTreeGrowth.php)は新上限15,786,100まで余地があり、樹の累計が534,610になる。功績だけを増やす仕様と合わない。 |

[旧村の初期化](ARCHITECTURE.md#既存の村の移行とテスト用の初期化)でも妖精のLv・EXPは残る。今回はリリース前のテストデータだけなので旧Lvの維持・変換は行わない。上記は旧表で作ったデータを使うときの注意点。

<a id="request-limits"></a>
### 2. 村候補の閲覧と所属確定の回数を分離

修正前は同じ認証ユーザーの閲覧と確定がカウンターを共有し、候補を15回見ると開村や入村が429になり得た。14回の閲覧でも開村直後の妖精作成が止まる場合があった。

[ルート](../web/routes/api.php)で用途別の接頭辞を指定した。候補閲覧は毎分60回から120回。開村と入村は合わせて毎分15回。妖精作成・チャット送信はそれぞれ毎分15回で独立する。[APIの回数制限](API.md)

[回帰テスト](../web/tests/Feature/VillageFoundingScenarios.php)に、候補閲覧120回成功・121回目429の直後でも開村・初回妖精作成が成功し、別ユーザーは入村できるケースを追加。

<a id="map-delete"></a>
### 3. 未開村の狩場を削除したときに履歴の扱いが異なる

[管理画面の削除処理](../web/app/Http/Controllers/Api/VillageController.php)の237〜252行は、開村済みの土地、村人、駐屯中の妖精を確認する。狩場として使われた未開村マスはこの条件だけでは保護されない。

| 削除前の記録 | [外部キー](../web/database/schema/current_schema.sql)による結果 |
| --- | --- |
| GPS収穫だけで他の削除制約がない | 対象マスの個人・村の理解度が連鎖削除される。別の所属村に記録した[貢献](../web/app/Services/HuntingMastery.php)は残る。 |
| 妖精の遠征先として履歴がある | `harvest_expeditions.target_id` の参照で削除を拒否する。事前の業務判定で理由を案内できない。 |

未開村マス削除時の扱いは上表のまま維持する。今回、マスや履歴の削除は実施していない。

## 操作やタイミングによる差と対応

<a id="village-chat"></a>
### 移籍後の村チャットと妖精の回復

- **村チャット（修正済み）**　[保存時の候補](../web/app/Http/Controllers/Api/ChatController.php)を[配信時の住民](../web/app/Events/ChatMessage.php)で絞り、転出者に新着を配信しない。[村ID](../web/app/Models/ChatMessage.php)を[画面](../web/resources/js/pages/world/components/panels/ChatPanel.tsx)でも照合し、移籍前の履歴・送信応答・新着を新村に混ぜない。配信保留中に転出・転入した場合を[回帰テスト](../web/tests/Feature/ChatDisplayNameTest.php)に追加。
- **討伐帰着の遅延（修正済み）**　[移籍処理](../web/app/Http/Controllers/Api/VillageTransferController.php)で帰着済みの討伐を精算してから所属を変える。所属村AにHP40/100で帰着予定、5分後にBへ移籍し、さらに1分後に状態を確認するテストで、レベル変動なしなら40＋5×3＋1＝56となることを確認した。[帰着処理と移籍](WORLD_BOSSES.md#帰着処理と移籍)

### 開村条件と移動経路

- **通行不可の中心**　全マス通行可が原則で、初期38地形もすべて通行可。[開村条件](../web/app/Services/VillageFounding.php)は維持する。[経路探索](../web/app/Services/VillageTravelRoutes.php)は通行不可の起点を除外するため、通行不可を例外設定する際は孤立に注意する。
- **隣接表のずれ**　新村の[強調表示](../web/resources/js/pages/world/map/villageSelection.ts)はH3の `gridDisk(center, 1)` を使う。[登録処理](../web/app/Http/Controllers/Api/VillageController.php)はペアの実在を確認し、開村は隣接表の6件を使う。実在する別のマスが混じっても6件なら、光る土地と確保する土地・ボーナスがずれうる。実データの誤りは未確認。H3の集合と登録済みの集合を比較する。

### 画面を開いたまま状態が変わる場面

| 画面 | 確認すること |
| --- | --- |
| [精霊樹](../web/resources/js/pages/world/components/tree/SpiritTreeDialog.tsx) | Lv4で2,600 EXPに達した後、Lv5の条件を解除・緩和して不足が解消したら、次の奉納で昇格と案内する。不足が残れば条件を案内する。 |
| [ボス討伐](WORLD_BOSSES.md) | [自然回復](../web/tests/Feature/WorldBossTest.php)でHP49から52になると候補を更新し、他の条件も満たせば派遣できる。最大HP10万で999ダメージは本人・個人順位・村別順位とも0.99%、1,000で1.00%になる。 |
| [ショップ](SHOP.md#注文履歴復帰) | 404なら同じ番号での再試行を見送って一覧に戻れる。通信不明なら一覧に戻っても番号を保持し、再購入前に照会する。 |

## 運用前の確認

- [管理者の代理ログイン](ARCHITECTURE.md#管理用の設定画面)は一般ユーザーでも更新を伴う。退会・SNSログインには制限がある。動作確認にはテスト用アカウントを使う。旧村初期化コマンドの対象はテスト用アカウントに限定されない。
- 保存済みDDLは81テーブル。領域・村長・通常チャット・テスト区分の定義を確認。列コメントと地図の応答の違いは[DBと整合性](ARCHITECTURE.md#5-dbと整合性)に記載。実際の接続先での移行・並行開村は未確認。
- 点検時のローカル `public/build` のJSには旧入村処理があり、新しい開村・候補確認のパスが見当たらない。`public/hot` も存在するため、開発画面や本番の配信内容とは区別する。配信用ビルドで初回登録から開村・入村の両方を確認する。

## 検証の範囲

| 確認方法 | 結果 |
| --- | --- |
| ドキュメントとルート定義の静的照合 | ゲーム用91件と管理用JSON API 4件の計95件。管理画面の通常のWebルートは別扱い。 |
| 初期マスタと成長表の独立照合 | 38地形の通常品228枠・共通エピック38枠、精霊樹100行・妖精50行が一致。実DBの編集済みマスタは対象外。 |
| 確率の独立計算 | 妖精Lv1〜50・採集0〜3体・周囲0〜6マスの1,400通りと現地収穫7通りで合計100%、負の枠なし。PHPの抽選処理の実行とは分けて確認。 |
| Nodeのテスト | `node --test "tests/*.test.mjs"` で51件合格。今回追加した村発言の判別、奉納案内、貢献率の境界、回復タイマー、注文照会の復帰を含む。 |
| 型検査 | プロジェクト外のTypeScript 6.0.3で25件。[FairyDock](../web/resources/js/pages/world/components/panels/FairyDock.tsx)の待機中に `end` がない型の参照が3件。ほか22件はThree.jsを使う地図側で型宣言・追加モジュールの解決や引数の型など。 |
| 未確認 | WSLでコマンド実行が拒否され、Windows側にPHPがないため、PHPUnitと実DB照合は未実施。Windows版RolldownのバインディングがなくViteビルドは起動時に失敗。実ブラウザ・スマホでの再現は未実施。 |
