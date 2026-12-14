# Hivee — 技術構成・ソースコード案内

各APIの入力・成功応答・認証条件・エラーと通信例は [APIリファレンス](API.md) を参照。

> 初回調査日: 2026-11-15。初回プレイと通信表示は2026-11-24の作業ツリーで更新。  
> 調査対象: `project-dump_20261115_144614.zip`。今回のコード変更後の差分も併記。  
> この文書は**コードから確認した事実**を中心とする。推奨・改善案は区別して記す。  
> 注意: ランタイム起動や実DB接続の動作検証は実施していない。

## 1. 技術スタック（依存宣言）

### PHP / Laravel (`composer.json`)

- PHP `^8.5`、Laravel Framework `^13.17`
- Sanctum `^4.0`、Socialite `^5.31`、Reverb `^1.12`、Horizon `^5.48`
- `socialiteproviders/line`、`socialiteproviders/twitter`、Google API/Auth
- Intervention Image 4、AWS S3用Flysystem、Spatie Backupなど
- 開発依存: PHPUnit 12、Larastan 3、Pint 1、Telescope、Pail など

### React / TypeScript (`package.json` + ソース)

- React 19、React Router 7、Vite 8、Tailwind CSS 4
- Zustand 5、TanStack React Query 5、Axios
- MapLibre GL 6、h3-js 4
- Laravel Echo 2、Pusher JS、React Echo連携パッケージ
- フロントソースは `resources/js/**/*.ts` / `*.tsx` として実装されている。

**重要:** これは`^`で指定された依存制約。調査ZIPに `composer.lock` と `package-lock.json` は含まれておらず、正確な導入版は不明。

## 2. 画面・通信の全体像

```text
routes/web.php
  └─ Laravel Blade: resources/views/app.blade.php
      └─ Vite: resources/js/main.tsx
          └─ App.tsx (React Router / 初期化 / スプラッシュ)
              ├─ /              → pages/Index.tsx
              ├─ /world         → pages/world/Index.tsx
              └─ /test/chat     → ChatTest.tsx [試作用]

React → fetch / Axios → Laravel routes/api.php → Controller / FormRequest → Models / DB
React ← Reverb/Echo ← Laravel Broadcast Event
```

### 認証・初期データ

ユーザーを削除すると、所有妖精・SNS連携・通知・対象ユーザーの茶禁に加え、本人が送信したチャットと本人宛てのDMも外部キーで連動削除する。他ユーザーの茶禁に管理者として記録されている場合は管理者IDをNULLにする。チャットの外部キーは `2026_11_29_000002_cascade_user_deletion_to_chat_messages` を適用すると切り替わる。

#### 管理用の設定画面

設定トップから `/settings/spirit-tree-sizes` を開くと、大阪市内のH3セルで精霊樹のサイズを比較できる。ワールドと比較ページは同じ成長表からモデルと寸法を選び、同じ3Dレイヤーで描画する。表示サイズの調整は成長表の `sizes` にあるメートル値を編集する。比較ページ固有の処理は見本の配置と操作で、村データの読み書きは行わない。[共通の成長表](../resources/js/pages/world/map/spiritTreeGrowth.ts)・[見本の配置](../resources/js/settings/spiritTreeSamples.ts)

2026-12-05の確認では、成長表のLv4（発芽・大）とLv5（双葉・小）はどちらも350 m。既存テストは段階をまたいでも寸法が毎回増えることを期待しており、この検査が1件失敗している。[サイズ比較テスト](../tests/spiritTreeSamples.test.mjs)

`/settings` はゲームSPAから独立したBladeの設定トップ。村の入村設定・登録・削除は `/settings/villages` で行い、従来案の `/settings/map-setting` はそこへ転送する。地図エディターは `setting.hivee-g.com` の `MapSample2.tsx` を移植し、専用のReactエントリーポイントから起動する。

初期モードは「入村設定」。登録済みの村を選ぶと、地形の既定値 `terrain_is_developable`、村の保存値 `is_developable_override`、実効値 `is_developable` を表示する。前2項目は管理用の一覧だけに追加する。操作は1つだけ表示し、継承中は地形と逆の可否（1 または 0）、上書き中は「地形に戻す」（null）を `PATCH /settings/api/villages/{hex}/developability` の `is_developable` に送って即時保存する。サーバーは地形の既定値と一致する場合も村の値を NULL に戻す。地形の変更・登録・削除は「登録・削除」に切り替えて複数マスを選ぶ。

管理用の一覧は村詳細と同じ `residents` と `stationedCharacters` の有無を `withExists` で一括取得し、`disable_reason` で制限理由を返す。画面では実効値が可から不可になる操作を無効にする。[VillageController](../app/Http/Controllers/Api/VillageController.php) は保存時に対象の村行をロックしてから `loadExists` で再判定し、制限に該当すれば409を返す。地形の一括変更では上書きのない既存村を保存前に調べ、1件でも該当したら全件の保存を中止する。

`routes/settings.php` にこの配下の画面とAPIを追加する。管理画面を使う環境の `.env` に `SETTINGS_BASIC_USERNAME` と `SETTINGS_BASIC_PASSWORD` を設定し、HTTPSで開く。設定をキャッシュしている環境ではキャッシュを作り直す。村の読み込みと登録・削除は `/settings/api/villages` を使い、書き込みはBasic認証とCSRFトークンを検証する。

- 設定トップの「チャット禁止の管理」から `/settings/chat-control` を開く。名前・公開ID（`users.text_id`）の部分一致でユーザーを検索し、ID順に50人ずつ表示する。ページを移動しても検索語を保持する。各行で分・時間・日を指定してチャット禁止を設定・変更でき、禁止中は期限と解除ボタンを表示する。
- 各行には期間の単位、数値、管理用の禁止理由、設定ボタンが並ぶ。禁止理由は任意で500文字まで。空欄は `chat_bans.reason` に NULL として保存する。期間変更時は現在の理由をフォームに表示し、変更前の理由は元の禁止履歴に残す。
- 一覧の取得は `GET /settings/chat-control`、設定・変更は `PUT /settings/chat-control/{user}`、解除は `DELETE /settings/chat-control/{user}` を使う。すべてBasic認証の対象で、書き込み時はフォームのCSRFトークンも検証する。期間を変更すると、操作時点から入力した期間で期限を設定する。

- 「アイテムマスタ管理」から `/settings/items` を開く。全品目をID順に表示し、カテゴリと表示件数（既定50件、100件、500件）で絞り込める。収穫物には収穫できる地形名を併記し、全カテゴリでグレード名を色分けする。販売品のコイン単価は各行から更新できる。[価格設定と購入時の扱い](SHOP.md#販売商品)
- 「連続ログインボーナス」から `/settings/login-bonuses` を開く。`login_bonus_rewards` は日数別の報酬を保持し、0日を既定設定に使う。認証済みの `POST /api/world/login-bonus` はユーザー行をロックし、倉庫更新と `login_bonus_claims` の受取明細を同時に確定する。ユーザーと日本時間の日付の組を一意とする。[配布条件と報酬表](VILLAGE_PROGRESSION.md#daily-login-bonus)
- 「地形別の収穫時間」（`/settings/terrain-harvest`）で地形ごとの遠征滞在秒数を変更する。受付済みの遠征は予約時の秒数で進行する。[遠征の状態と確定タイミング](HARVEST_EXPEDITIONS.md#遠征の状態と確定タイミング)
- 茶禁は既存の `chat_bans` を使う。設定・変更時は有効な旧記録に終了日時を入れて新しい1件を登録し、解除時は有効な全記録に終了日時を入れる。Basic認証の管理者にはゲームアカウントIDがないため `moderator_user_id` はNULLになる。

- `routes/web.php`: Google / X（twitter-oauth-2）/ LINEのSocialiteログイン・callbackを定義。
- `app/Http/Controllers/LoginController.php`: SNSログイン後にユーザー・連携アカウントを取得／作成し、Laravel認証ログインする。
- `app/Services/UserService.php`: SNS新規アカウントの生成、アバター保存の処理。
- `GET /api/initial-data` は `user` と枠順の所有妖精一覧 `characters[]` を返す。所属村があれば `User::village()` から `user.village` に `id`、`hex_id`、`latitude`、`longitude` を含める。ゲストの場合は `user: null` と空の一覧を返す。
- `resources/js/stores/useInitialDataStore.ts` の `fetchInitialData()` は初回取得を担当する。同時に呼ばれても進行中のリクエストを共有する。`setInitialData(data)` は取得済みの応答を受け取り、全体の `initData` と画面が読む `user`・`characters` を一度に更新する。入村・妖精作成でも同じ関数を使うため、保存成功後に初期データをGETし直す必要はない。
- `resources/js/App.tsx`: 初期データ取得完了まで画面遷移先の描画を待ち、スプラッシュを表示。

#### 初回プロフィール設定

- 初めてSNSで作成するユーザーは空の `users.name` とNULLの `users.text_id` で保存し、`/profile/setup` に進む。両方が未設定なら次回ログインでも設定画面から再開する。既存アカウントへのSNS追加連携時は既存の表示名と公開IDを使う。
- 表示名は妖精と共通の `DisplayName` で検証する。公開IDは半角英数字・ハイフン・アンダースコアで3〜16文字。入力中は `GET /api/profile/setup/text-id` で空き状況を確認し、保存時は `POST /api/profile/setup` が小文字にそろえて検証する。保存先の既存ユニーク制約で同時登録の重複も防ぐ。
- 未完了の間は初期データの `user.profile_setup_required` が真になり、ゲーム画面はプロフィール設定に誘導する。入村・妖精作成・チャット送信APIでも完了を確認する。保存成功時は初期データ形式の応答をストアに反映して村選択へ進む。

#### ワールドの個人設定と通知

トップパネル右端の歯車から開く。ユーザー名と公開IDは `PUT /api/world/settings/profile`、所有妖精の名前は `PUT /api/world/settings/fairies` で更新する。妖精の一括変更は、対象がすべて本人の妖精であることを確認してから一度のトランザクションで保存する。

プッシュとメールの配信設定は `users.notification_preferences` に保存し、`/api/world/settings/notifications` のGETで取得、PATCHで変更する。ブラウザごとの許可とテスト送信も歯車の通知設定にある。ベルはゲーム内のお知らせを確認する入口。端末通知は、同じブラウザで本人のワールドが手前にあるかを確認してから表示する。[通知の種類と表示先](VILLAGE_PROGRESSION.md#ブラウザ通知)

個人チャットの受信者が該当行を画面に表示すると、`PUT /api/chat/messages/read` が `chat_messages.recipient_read_at` を記録してメールの送信予定を取り消す。毎分の `world:send-notification-emails` は送信直前にも受信設定を確認し、30分未読の個人チャットと配信対象のお知らせを共通のHTMLメールで届ける。[メールの配信条件](VILLAGE_PROGRESSION.md#ワールド設定とメール通知)

帰着通知は `notifications.related_id` に遠征ID、`return_details.member_id` に当該妖精の遠征参加IDを保存する。満杯・超過時の重量と上限も帰着時点の値を保持する。帰着メールを希望した人は通知作成時点の10分後に配信対象となり、送信時に通知の `read_at` と参加者の `result_read_at` を確認する。手帳からの既読要求には、開いた明細に含まれる本人の妖精IDを渡す。

#### 精霊樹と妖精の経験値

- 下部パネルは精霊樹のゲージを妖精より先に表示する。見出しの `user.village.display_name` は村選択画面と同じモデルのアクセサを使い、村名が未設定なら地形名を返す。

- 初期データの `user.village` と `characters[]` の各要素は `level`、累計 `exp`、現在レベル内の進捗率 `exp_progress_percent` を返す。進捗率はモデルの読み取り用アクセサで算出する。必要EXPの仮表と表示例は [ゲームルール](GAME_RULES.md#精霊樹の成長段階) を参照。
- 今後の目標達成・奉納処理は、サーバーで達成条件と未受領を確認し、報酬の受領記録と同じトランザクションで `ExperienceService::award($target, $amount)` を呼ぶ。対象には妖精または村を渡す。サービスは対象行をロックして累計EXPとレベルを一緒に保存する。個別目標の達成条件・報酬額・二重受領防止は目標側が担当する。
- 保存確定後、`experience.updated` を妖精の所有者または所属村の住民にプライベート配信する。ワールド画面は通知・再接続・タブ復帰時に初期データをバックグラウンドで再取得する。下部パネルを閉じている間も購読を維持する。

**実装上の注意:** `resources/js/hooks/useInitialData.ts` にReact Queryを使う別フックが残っているが、`resources/js/main.tsx` の `QueryClientProvider` はコメントアウトされている。**React Queryがアプリ全体ですでに稼働しているとは言わないこと。**

### SNS連携・退会・プロフィール設定

- ログインはSNSの識別子から本人を判定する。初めてのSNS連携は確認済みメールを正規化し、同じメールの現役アカウントに紐付ける。SNSから確認の証明を取得できない場合は10分有効のメールコードを使用する。メールのないSNSは識別子で登録する。
- 現役の空でないメールには `users.active_email` の一意制約を使う。将来のメール登録はメール確認後、トランザクション内で `AccountIdentity::resolveVerifiedEmail` を共用し、パスワード設定時に `email_login_enabled_at` を記録する。メール・パスワードでの登録とログインは今後の機能。
- `/account/withdraw` の確認画面からPOSTすると、SNS連携と認証資格を解除し、ユーザーを論理削除する。同じSNSやメールで再登録すると新しいユーザーIDが発行され、購入・妖精・個人チャットは以前のIDに残る。退会時点の公開ID（`text_id`）は旧アカウントに予約される。
- プロフィール画像と村旗は「画像を変更」から画像の選択・削除ができる。未設定なら直接ファイル選択を開き、削除時は確認を挟む。プロフィール画像は本人が選んだ範囲を256×256のPNGで保存し、画面では丸く表示する。削除後は既定アイコンに戻る。
- 設定で変更したユーザー名は14日、公開IDは30日後に再変更できる。初回登録・導入前のアカウントは最初の編集が可能。変更時刻を項目ごとに記録し、保存時にユーザー行をロックして判定する。公開IDは大文字と小文字を区別しない。

### 初回入村と妖精作成

プロフィール設定が完了していて所属村が未設定なら、`/world` へ進む。所属済みなら通常のログイン後の遷移先を使う。ワールドを開いたときの表示は [ワールド画面](../resources/js/pages/world/Index.tsx) と [妖精作成モーダル](../resources/js/pages/world/components/panels/CharacterCreationModal.tsx) が初期データから決める。

| ワールドを開いたユーザー | 表示 |
|---|---|
| ゲスト | 地図。入村と妖精作成の案内は表示しない |
| ログイン済み・所属村なし | 妖精の所有数にかかわらず、村選択の案内 → マス選択 → 入村確認 |
| 所属村あり・命名待ち | 村の命名を先に表示する。決定または「今は決めない」の確定後に通常の手順へ進む |
| 所属村あり・妖精0体 | 最初の妖精を選択し、名前を入力するモーダル |
| 所属村あり・購入済みの選択待ち枠あり | 追加した妖精の選択を再開。初期データの `pending_character` が対象のIDと枠番号を示す |
| 所属村あり・妖精1体以上・選択待ちなし | 所属村を中心に通常のワールドを表示 |

| 認証が必要なAPI | サーバーの処理 |
|---|---|
| `GET /api/villages/{hex_id}` | [VillageMembershipController](../app/Http/Controllers/Api/VillageMembershipController.php) が候補の名前・所属する村人数・村のレベルなどを返す。`villages.name` がNULLなら `Village::terrain()`（`villages.terrain_code → terrains.code`）を経由して `terrains.name` を使う。未登録セルは404 |
| `POST /api/villages/{hex_id}/join` | 認証ユーザーの行をロックし、所属村IDと初回入村日時（`users.village_joined_at`）を同時に保存する。同じ村への再送は日時を保持して成功扱い。別の村に所属済みなら409。導入前の入村日時はNULL |
| `POST / DELETE /api/villages/{hex_id}/flag` | 所属村の村旗を設定・削除する。ユーザーと村をロックして所属と表示時の画像の版を照合し、村詳細で公開する256pxのPNGを更新する |
| `PUT /api/villages/{hex_id}/name` | 初入村者が見送ると所属村メニューの歯車から全住民が命名できる。改名時は確認時の更新日時と照合する。本人と村をロックし、在籍30日と村全体の改名間隔14日を再検証して、変更と全住民の通知を同時に保存する |
| `POST /api/characters` | [CreateCharacterController](../app/Http/Controllers/Api/CreateCharacterController.php) が名前と系統を検証し、ユーザー行をロックする。IDを省略すると入村済みユーザーの最初の妖精を作成する。`character_id` がある場合は本人の購入済みの枠を確定する。どちらも再送で妖精は増えない |

両方のPOSTは保存後に [InitialDataController](../app/Http/Controllers/Api/InitialDataController.php) を呼ぶ。フロントが応答を `setInitialData` に渡すと、同じ `/world` 上で所属村・所有数の条件が再評価されて次の画面に切り替わる。

[村選択パネル](../resources/js/pages/world/components/panels/VillageSelectionPanel.tsx) は案内と確認の両方に `PanelFrame` を使う。「了解」で地図を操作可能にし、候補を閉じる「×」では所属を保存しない。背面はログイン画面と同じ白25%・ぼかし4px。

「了解」「入村する」「このキャラクターで始める」「出発する」とプロフィールの「登録」は、金縁と茶色のグラデーションを持つ `.world-primary-button` を共用する。文字は16px、上下の余白は各9px、枠線は1pxで、1行のボタンは高さ44pxになる。角丸はTailwindの `rounded`（4px）。[共通ボタンのCSS](../resources/css/app.css)

妖精作成画面には外枠やロゴを置かず、見出しを上部、選択した系統の説明、名前欄、確定ボタンを紋章の下に置く。素材は `public/assets/images/characters/` の `select-hunter-3.png`・`select-gatherer-3.png`（立ち絵）と `select-emblem-hunter.png`・`select-emblem-gatherer.png`（選択用の紋章）。中央の紋章はラジオボタンとして操作でき、対応する立ち絵と選択状態を共有する。[専用CSS](../resources/js/pages/world/components/panels/CharacterCreationModal.css) が未選択時の彩度30%、選択時の発色、名前欄、狭い画面での配置を担当する。表示時のフェードは600msで、端末の「動きを減らす」設定時は省略する。

### シーンのBGMとクリック効果音

- ワールド画面は `useSceneBgm('bgm-2')` でBGMをループ再生する。シーンを管理するコンポーネントでこのフックに渡す曲名を変えると切り替わり、`null` または画面離脱で停止する。自動再生が制限されたときは次のクリック・キー操作で開始する。[BGMの登録・再生処理](../resources/js/audio/useSceneBgm.ts)
- BGMは `public/assets/sound/bgm/{曲名}.mp3` に置く。`bgm-1` から `bgm-5` を指定でき、再生する曲だけを取得する。音源は `bgm-1`、`bgm-2`、`bgm-3` の3曲。`bgm-3` は探索用に作曲した「星露の精霊樹」（60秒ループ）。
- 効果音は `public/assets/sound/effect/` にMP3を置き、ファイル名から拡張子を除いた名前を `effectNames` に追加する。ゲーム起動時に登録音を読み込み・デコードし、例えば `<button sound-effect="click-1">` のクリックで再生する。同じ音の再生中は連打を無視する。[効果音の登録・再生処理](../resources/js/audio/soundEffects.ts)
- BottomPanelの開閉・拡大縮小は `click-1`。地図のH3セルは個別のHTML要素を持たないため、MapLibreがマスのクリックを判定したときに `playSoundEffect('click-2')` を呼ぶ。

### API通信中の表示

Axiosの送信処理を [bootstrap.ts](../resources/js/bootstrap.ts) で包み、[useApiLoading.ts](../resources/js/stores/useApiLoading.ts) が表示先ごとの通信件数を管理する。同じ表示先で並行した通信がある間はスピナーを保ち、エラーやキャンセルでも終了した通信の分だけ件数を戻す。

| Axiosの `loadingScope` | 表示と利用箇所 |
|---|---|
| フレームのID | [PanelFrame](../resources/js/pages/world/components/panels/PanelFrame.tsx) 自身が枠内だけを覆い、内容を不透明度0.8にして操作を止める。村の確認・入村は親から同じIDを渡し、チャットの履歴取得・送信はフレームのContextからIDを受け取る |
| 指定なし | `App.tsx` に1つ置いた [ScreenLoading](../resources/js/components/ApiLoading.tsx) が全画面を白25%・ぼかし4pxで覆う。妖精の作成送信が該当する。スピナーはパネルと共通 |
| `false` | 起動時の `/api/initial-data` と、地図の登録済みマスを取得する `/api/world/villages` で使用。前者はHiveeロゴを表示し、後者は地図の上に全画面スピナーを重ねない |

2026-11-24の [public/index.php](../public/index.php) に、動作確認用の固定遅延（0.5秒）は入っていない。

### ワールドショップ

`/world` のトップパネルからショップを開く。購入依頼は送信前にユーザー別の `sessionStorage` に保存し、応答が途切れた場合も同じ取引番号で照会・再試行する。明細の戻りURLを開く操作は読み取り専用。ショップの通信は共通の `PanelFrame` にローディングを表示する。[ShopModal.tsx](../resources/js/pages/world/components/shop/ShopModal.tsx)

| 担当 | 確認する箇所 |
|---|---|
| 商品・プラン | [shop.php](../config/shop.php) に販売候補・絞り込み・コイン購入プランを設定する。[ShopCatalog](../app/Services/ShopCatalog.php) は価格が設定された品目を `items.shop_price_coins` の単価で掲載する。 |
| 注文・履歴API | [ShopController](../app/Http/Controllers/Api/ShopController.php) が購入依頼を検証し、ログインユーザー本人の残高・履歴・明細を返す。 |
| 取引の確定 | [ShopCheckout](../app/Services/ShopCheckout.php) が購入者の行をロックして取引番号を照合し、注文・コイン仕訳・商品購入時の倉庫加算を一括で確定する。 |

価格表、履歴の調査手順、並列テストの実行方法は[ショップ仕様](SHOP.md)を参照。

## 3. マップ機能の構造

| ファイル | 役割（コードから確認） |
|---|---|
| `resources/js/pages/world/Index.tsx` | ワールド画面のレイアウト・パネル構成 |
| `resources/js/pages/world/components/WorldMap.tsx` | 地図コンテナ |
| `resources/js/pages/world/components/MapActionMenu.tsx` | 登録済みのマスまたは駐屯中の妖精を選ぶと、0度に駐屯、45度に採集を表示する。妖精は足元に名前、90度に収穫バッグ、所属村以外なら135度に帰還ボタンも表示する。地図移動、外側のタップ、Escで閉じる。初回入村中は村選択を優先する。 |
| `resources/js/pages/world/components/guides/` | ワールドの画面ガイド。地図右上の説明本文は `WorldMapGuide.tsx`。新しいガイドは画面別のTSXで `<GuideModal title="…">` に本文を渡す。段落の間に `figure`・`img`（代替テキスト付き）・`figcaption` を置ける。アイコン、開閉、スクロールは共通。 |
| `resources/js/pages/world/hooks/useWorldMap.ts` | MapLibreの生成、イベント、H3セルクリック、破棄 |
| `resources/js/pages/world/context/WorldMapContext.tsx` | ズーム、視点リセット等のマップ操作API |
| `resources/js/pages/world/map/config.ts` | 地図中心・ズーム・H3解像度・スタイルURL |
| `resources/js/pages/world/map/h3Grid.ts` | 選択セルをH3境界からGeoJSONへ変換、描画更新 |
| `resources/js/pages/world/map/villageMenuLayout.ts` | 初期表示用の地図余白を考慮して選択村を画面中央へ移す。到着時にH3セルの頂点を画面に投影し、表示幅をメニューに渡す。 |
| `resources/js/pages/world/map/registeredHexLayer.ts` | 登録済みセルをAPI取得し、地形色で描画 |
| `resources/js/pages/world/stores/useWorldStore.ts` | ワールドで選択中のセルIDを1件保持。未選択時は `null` |
| `resources/js/pages/world/stores/useWorldUIStore.ts` | パネルの開閉状態 |
| `resources/js/pages/world/components/panels/HexInfoPanel.tsx` | 選択した村の名前・精霊樹画像とLvを表示。地図と同じ成長段階を使い、画像は `public/assets/images/trees/stage-{段階}.webp` に配置する。村人・妖精の件数と一覧の切り替えは `VillageStats`、通常収穫枠と村独自アイテムの表示は `VillageHarvestItems` が担当 |

### 観測済みの挙動

- トップパネルの「所属村」は「村民手帳」の左に表示する。地図の視点は保ったまま所属村を選択し、下部パネルを閉じていた場合も開いて村の詳細を表示する。
- 村の詳細は最初に件数・収穫品を取得する。村人か妖精を開いた時だけ `GET /api/villages/{hex}/residents` または `GET /api/villages/{hex}/fairies` を呼ぶ。応答は `data` と `next_cursor`。「もっと見る」は `next_cursor` を次のリクエストの `cursor` に渡す。1回50件で、末尾では `next_cursor` がNULLになる。[一覧API](../app/Http/Controllers/Api/VillageRosterController.php)・[一覧の画面部品](../resources/js/pages/world/components/panels/VillageRoster.tsx)
- 入村・駐屯できないマス（`can_join: false`）では「村人」「駐屯中の妖精」の件数・一覧と妖精の名前プレビューをまとめて非表示にする。収穫品は引き続き表示する。入村できる村は0人・0体でも両方の欄を表示する。
- 村人は入村日順に名前・サムネイル・入村日を表示する。妖精は駐屯開始順に系統アイコン・名前・Lv・所有者の所属村を表示する。所属村から駐屯地までの距離は、移動候補と同じ通行可能な最小コスト経路の歩数。同じ村か経路不明なら村名だけを表示する。どちらの一覧も同じ日時はID順、日時不明は末尾とする。
- 妖精は初回作成、購入後の選択確定、移動の到着時に `characters.stationed_at` を記録する。出発と同時に駐屯を解除し、移動中と購入後の未選択枠はどちらの村にも数えない。村詳細・妖精一覧の取得でもその村への期限済み移動を確定し、予定到着時刻を記録する。移行前の駐屯日時は推定しない。
- 村詳細の回帰テストは、移動中の両村の件数、遅れて到着処理した場合の駐屯日時、迂回経路の歩数、同日時・日時不明を含む52件のページ境界を検証する。[機能テスト](../tests/Feature/CreateCharacterTest.php)・[駐屯開始日時のマイグレーション](../database/migrations/2026_12_05_040000_add_stationed_at_to_characters.php)
- 表示範囲の村一覧には `has_village_items` を含める。[村独自アイテムの目印](../resources/js/pages/world/map/villageCrystals.ts) は精霊樹と地図座標を共有し、該当セルの左下に赤いGLBを配置する。品目の一覧と地図の判定は `Village::availableSpecialDropItems()` を共用する。[画像・テスト村](INVENTORY.md#村独自アイテム)
- 持ち主の初期データに含まれる `characters[].destination_village.hex_id` から、移動先のセルに紫の破線を1本ずつ描画する。選択村の詳細には、その村へ移動中の所有妖精の名前をすべて表示する。到着後は更新された初期データでマークと名前を切り替え、開いている村の駐屯数も再取得する。
- マス選択時は青い塗りが中心から外周へ約0.5秒で広がる。別のマスを選ぶと演出も切り替わる。移動先は紫の破線に沿う光が約3秒周期で明滅する。端末で「動きを減らす」を設定している場合はどちらも静止表示になる。

- 村を選ぶとマスを中央に寄せ、到着後にその村へ向かう駐屯・収穫の操作を表示する。妖精を直接選ぶとその妖精の周囲に行き先を選ぶ操作を表示する。遠征中・移動中は活動の吹き出しを表示する。
- 移動の小窓は `GET /api/villages/{hex}/travel` で所有妖精の候補と経路を読み、確定時の `POST /api/villages/{hex}/travel/{character}` で出発する。扇形メニューの旗は常に12時の位置に表示し、実効 `is_developable` が偽のマスではグレーアウトして操作を無効にする。両APIも精霊樹と同じ基準で目的地を検証し、村のないマスならHTTP 422を返す。出発時は妖精を行ロックし、村・地形の設定を再読込して見積もりを照合する。確認した経路が変わった場合は、所要時間が同じでもHTTP 409を返す。成功時の応答は初期データと同じ形式。
- 妖精の候補一覧から出発確認まで、小窓の外ではドラッグ・スワイプで地図を移動し、ホイール・ピンチで拡縮できる。この間は目的村を固定し、別のマスをタップしても村の選択・詳細・操作メニューは切り替わらない。小窓を閉じるとマスを再び選べる。
- 候補取得と出発はどちらも `VillageTravelRoutes::toDestination()` を使う。`village_neighbors` の通行可能な辺を目的村から逆向きに探索し、出発村ごとに経路を復元する。経路上のH3セル列を `path`、その区間数（`count($path) - 1`）を `steps`、地形係数から求めた所要秒数を `seconds` として返す。候補APIは `steps` の昇順で「○マス先・所要時間」を表示できるように値を渡す。[経路選択と迂回時の表示例](GAME_RULES.md#2-マップ開拓移動)
- 妖精を選ぶと、`travelRoutePreview.ts` が候補の `path` に沿って、出発地・通過マス・目的地の中心に淡いピンクの光点を描く。光点の基準直径はマス幅の約17.6%で、各中心をズームに応じて幅3〜5pxの同色の線で結ぶ。点と線にはぼかしをかける。
- 出発確認では背景のぼかしを4pxから0.5pxに弱める。小窓は幅36rem以上の横画面で右側、それ以外では下部に配置する。`travelRouteCamera.ts` は小窓の実寸から地図の空き領域を求め、選択時の傾きと方角を保って経路を収める。その倍率で収まらないときだけ引き、選び直し・終了時に元の視点へ戻す。
- 経路の光点は芯と線を静止させ、外側の光だけが約3.2秒周期でゆっくり膨らんで淡くなる。端末で「動きを減らす」を選んでいる間は静止表示にし、タブが非表示の間はアニメーションを休止する。
- 移動中は出発村を `characters.village_id` に保ち、目的村・出発時刻・到着予定を保存する。`CharacterArrivals::settle()` は期限到来分の駐屯地を更新して移動情報をクリアする。運用環境ではLaravelスケジューラを起動する（cronで毎分 `php artisan schedule:run`、または `php artisan schedule:work`）。到着タスクは毎秒実行される。初期データ取得・候補取得・出発時にも本人の期限済み移動を確定する。
- 出発時の最小コスト経路をH3 IDの配列として `characters.travel_path` に保存し、初期データにも含める。GLBは出発・到着の駐屯位置と途中のセル中心を順に結ぶ。表示上の各区間には総所要時間を均等配分し、進行方向に合わせてモデルを回転する。再表示時は出発時刻と到着予定から位置を復元し、到着処理で経路もNULLに戻す。
- 地図の妖精モデルは4つのアニメーションを内蔵する。駐屯中は `idle`、移動中は `walk` を再生する。遠征の出発待ちの `hand-up` は、弓・杖を掲げたまま膝を曲げ、両足で跳んで着地する1.65秒のループ。収穫中の `pick-up` は、立った姿勢からしゃがんで手を伸ばし、採ったものを引き寄せて立ち上がる2.6秒のループ。GLBビューアでも各動作を個別に選べる。[狩猟系モデル](../public/assets/images/characters/map-hunter-elf.glb)・[採集系モデル](../public/assets/images/characters/map-gatherer-elf.glb)
- 歩行中は足元を経路上に保って、その妖精を駐屯時の1.8倍で表示する。到着予定時刻に達した時点で通常サイズに戻り、待機動作に切り替わる。倍率を調整する箇所は `WALKING_SCALE`。[地図の妖精モデル描画](../resources/js/pages/world/map/worldModelLayer.ts)
- 村詳細は `with_stationed_preview` を指定し、駐屯数と同じ条件で系統・名前を最大10体まで表示する。所有妖精を優先し、同じ優先度では駐屯日時順。駐屯数を押すと全員の一覧を開ける。
- 村詳細は同じリクエストに `with_hunting_mastery=1` を付け、選択した狩場に対する本人と現在の所属村の理解度を取得する。遠征出発時と同じ `HuntingMastery::forTarget` で読み、100 bps を1%として表示する。所属村や初回入村前は応答の `hunting_mastery` がNULLになる。[理解度の表示・蓄積・抽選](VILLAGE_PROGRESSION.md)
- 下部パネルの妖精から行き先を選ぶと、`GET /api/characters/{character}/destinations?mode=harvest|station` が本人の妖精の状態と経路を確認し、候補のH3セルを返す。地図は表示範囲の候補に色を重ねる。タップ後は既存の遠征設定または駐屯移動の確認画面に妖精IDを渡し、出発時にサーバーが経路と出発条件を再確認する。[行き先選択の操作](HARVEST_EXPEDITIONS.md)
- 地図の妖精はモデルの頭部と足元を画面に投影してタップ範囲を決める。収穫遠征では選んだ妖精の名前と残り時間を吹き出しに表示し、その妖精の保存済み経路を重ねる。往路は赤、各自の駐屯地への復路は青。詳細や中止操作は遠征手帳から開ける。
- 村と駐屯中の妖精のメニューは [MapActionMenu](../resources/js/pages/world/components/MapActionMenu.tsx) を共用する。ボタンの直径は対象セルの画面上の幅の32%（24〜44 CSS px）。タッチ端末では44 CSS pxのタップ範囲を確保する。地図右上のガイドは直径28 CSS pxの丸に18 CSS pxの「？」を表示し、44 CSS pxの範囲で開ける。

- 現在のH3解像度設定は `8`（`config.ts`）。
- 所属村がなければ梅田（緯度 `34.699549`、経度 `135.486715`）を中心に開く。所属村は画面中央から100 CSS px上（初期ズームで約1マス）に表示する。入村直後・視点リセットも同じ配置。下部パネルの開閉・拡大・縮小では地図の視点を維持する。
- 初回は未選択。所属村は明るい緑、妖精の滞在セルは明るい青で、縁に近い範囲にグラデーションを重ねる。同じセルが両方に該当する場合は緑の縁から内側の青へつなげて表示する。クリック座標からH3セルIDを求め、初回入村中は確認用の候補、通常時は独立した選択レイヤーで扱う。
- 所有妖精の `characters[].stay_village` に滞在村のH3 IDと座標を含める。狩猟・採集に対応するGLBはセルの南東側から配置し、精霊樹を置く中央を空ける。同じセルの追加個体は東側で北へずらして描画する。下部パネルの各ボタンは妖精の滞在村またはユーザーの所属村へ地図の視点を移動する。
- 自分の所属村では精霊樹の手前に普段着の村人モデル `map-villager-girl.glb` を1人、基準サイズの1.2倍で表示する。移籍時にはユーザーの所属村に追従する。妖精の駐屯数・操作対象には含めない。
- 村旗があるマスは範囲取得APIの `flag_url` を使い、[村旗の描画処理](../resources/js/pages/world/map/villageFlags.ts)で中心から下端までの45%の位置に表示する。マスの表示サイズから求めた基準幅に、初期ズーム13では1.3倍（最大42px）、ズーム12以下では1.5倍の補正をかける。最小サイズは18px。ズーム11以上で左下のクリスタルが近い場合は右へ寄せる。村旗の保存・削除に成功したら表示範囲を再取得する。
- ズーム11から10に引くと、[登録済みマスの白い境界線](../resources/js/pages/world/map/registeredHexLayer.ts)が徐々に薄くなり、10で消える。村旗は10まで表示し、10未満で隠す。地形色、所属村・駐屯地の縁取りは維持する。
- インベントリ・お知らせなど閉じられるモーダルは背景をタップしても閉じられる。Escと同じキャンセル処理を通し、送信中や初回命名など各画面の制限を適用する。
- 長いモーダルでは見出しと閉じるボタンを上部に残し、装飾枠の内側で本文をスクロールする。共通枠を使う画面では [PanelFrame](../resources/js/pages/world/components/panels/PanelFrame.tsx) の `scrollBody` を指定する。
- 取得した村一覧のうち、実効 `is_developable` が真のセルの中央に精霊樹を配置する。地図のズーム11以上で表示し、GLBは段階ごとに1回読み込む。所属村のレベルは経験値通知で更新された初期データを反映する。
- `/world` のマスは第1段階（種）が0m、第2段階（発芽）が50m。以降は精霊樹の成長表に従って1段階ごとに25m上がり、第3段階は75m、第4段階は100m、第10段階は250m。精霊樹のないマスは0mのまま。同じ段階内のサイズ変更や代用GLBには左右されない。精霊樹・妖精・村旗もこの高さに合わせる。表示専用で距離や移動時間には影響しない。
- 第一段階（村Lv1〜2）の種が見えているとき、その村をクリックまたはタップすると金色の筋が一度光って元に戻る。地図の描画側で村ごとに再生し、成長度や経験値には影響しない。
- ワールドでは最後にクリックしたセル1件をGeoJSONソース `hex-grid`、レイヤー `hex-fill` で強調し、村情報も同じセルを参照する。別のセルをクリックすると選択が入れ替わり、同じセルを押し直すと選択を維持する。
- ワールドは初回と `moveend` で `GET /api/world/villages` を呼ぶ。必須の `south`・`north`・`west`・`east` で村の中心座標を絞り込み、取得した一覧をソース `registered-hex` の塗り・輪郭と精霊樹で共用する。セル境界用の余白に加え、表示範囲の各辺に約20%の余白を先読みする。読み込み済みの範囲内なら再取得せず、移動で不要になったリクエストは中断する。既存の `GET /api/get-registed-villages` と管理用 `GET /settings/api/villages` は従来の一覧を返す。
- 緯度・経度の範囲検索を支える複合インデックスは `2026_11_29_000001_add_coordinates_index_to_villages_table` で追加する。
- 地図が破棄されるときにイベント解除・API abort・`map.remove()` の処理がある。
- `h3Grid.ts` の**背景全面グリッド生成処理はコメントアウトされている**。地図の見た目だけで全面グリッド機能が完成していると判定しない。
- MapLibreスタイルは `VITE_MAPTILER_KEY` があればMapTiler、なければMapLibreデモスタイルを利用する分岐がある（キーの値は文書化しない）。

### 単独・合同の収穫遠征

遠征の帰着時に、荷下ろしを実行したかを `harvest_expedition_members.unloaded_at_return` に保存する。結果APIは本人の帰着済みの明細にこの値を含める。導入前に帰着した行はNULLのまま扱う。

バッグからの帰還は駐屯移動APIに `return_home: true` を送る。出発処理では所有者行をロックして所属村と目的地を照合し、通常移動と同じ経路・時刻を記録する。到着時は `CharacterArrivals` が現在の所属村に応じて荷下ろしする。

ワールドの稲穂ボタンから遠征を作成する。狩場の募集印から参加し、トップパネルの「遠征手帳」で本人の進行状況と結果を確認できる。結果の展開時に `PUT /api/expeditions/{id}/result/read` が所有者の参加記録へ既読日時を保存する。古い結果は `GET /api/expeditions/results?before={id}` で帰着順に追加取得する。[画面と抽選の仕様](HARVEST_EXPEDITIONS.md)

| API | 用途 |
|---|---|
| GET /api/villages/{hex}/expeditions | 実経路順の候補・往復時間・使用できる倉庫在庫 |
| POST /api/villages/{hex}/expeditions | 妖精を確保し、募集または単独準備を開始 |
| POST /api/expeditions/{id}/members | 募集時の主催到着予定に間に合う妖精が便乗。最後の枠の確保と待機中の主催の出発を同一取引で確定 |
| PUT /api/expeditions/{id}/members/{fairy} | 出発前に自分の持ち込み品を再予約 |
| DELETE /api/expeditions/{id}/members/{fairy} | 全員が出発前の募集を取り消す |
| GET /api/expeditions | 期限を処理して参加中・募集中・本人の直近20遠征を取得 |

[受付](../app/Services/ExpeditionBooking.php)と[進行](../app/Services/ExpeditionClock.php)は同じ遠征行をロックする。毎秒のスケジューラと画面からの照会は共通の進行処理を使う。各段階は予定時刻を起点に進み、終了時に予約・収穫明細・EXP付与元を照合できる。従来の即時収穫履歴は旧テーブルに残る。

### アイテム図鑑と村詳細の収穫枠

`GET /api/world/harvest-collection` はログイン中のユーザーの図鑑を返す。`terrain` は地形別の全枠、`village` は入手済みの村独自品。村詳細の `GET /api/villages/{hex_id}?with_harvest_items=true` も地形枠の判定を共有する。未発見の地形枠には系統とレア度を返し、品目コード・品名・説明・重量は送らない。村独自枠のプレビューは入手前から品名と重量を返す。[図鑑の取得処理](../app/Services/HarvestCollection.php)・[村詳細の取得処理](../app/Http/Controllers/Api/VillageMembershipController.php)

図鑑を読むときは品目マスタと `user_harvest_collection` を照合する。たとえば、村独自枠にもある弓をショップで買うと、そのユーザーの弓に累計収穫0個の行ができる。同じ弓を遠征で1個持ち帰ると1個になる。後日に別の村でもう1個収穫すると、同じ行が2個になる。[入手実績の更新](../app/Services/WarehouseStock.php)・[図鑑の掲載条件と過去分の移行](VILLAGE_PROGRESSION.md#アイテム図鑑とサイドクエスト)

### DBとの関係

- `terrains` が地形コード・色・移動コスト等を保持。
- 地形別の収穫品は `Terrain::harvestSlots()` から品目を参照する。マイグレーションは旧JSONの全件移行後に `terrains.default_resources` を削除する。[登録・移行ルール](INVENTORY.md)
- `villages` がH3の `hex_id`、緯度経度、地形コード、精霊樹の `level` と累計 `exp` を保持する。
- `village_neighbors` がセル間の隣接ペアを保持。
- `VillageController::getRegistedVillages()` が登録済みマスを描画用JSONに整形して返す。
- 村の登録・削除は管理画面の `POST /settings/api/villages` を使う。

H3セル1個を村1つの単位とする。通過可否 `can_pass` と入村可否 `is_developable` は `Village` のアクセサで村の設定を優先し、NULLのときだけ地形を参照する。候補取得APIは実効 `is_developable` が真のときだけ `can_join: true` を返す。入村APIも保存前に再判定し、入村不可なら422を返す。

### 所属・駐屯の確定時に確認する条件

画面の表示状態にかかわらず、各POSTはトランザクション内で対象の村と地形をロックして読み直す。[Village](../app/Models/Village.php) の `allowsInitialMembership()` は `hasSpiritTree()` と同じ判定で、実効値が真のときだけ許可する。

| 処理 | 確定時の確認 |
| --- | --- |
| [初回入村](../app/Http/Controllers/Api/VillageMembershipController.php) | ユーザー行をロックする。所属済みの同じ村への再送は変更なしで成功し、別の村への初回入村は409。未所属なら入村可否を確認する。 |
| [移籍](../app/Http/Controllers/Api/VillageTransferController.php) | 本人の現在の所属・移籍トークン・待機条件を照合し、移籍先の精霊樹の有無を再確認する。 |
| [駐屯地変更](../app/Http/Controllers/Api/CharacterTravelController.php) | 本人の所有妖精に限定してロックし、出発元・移動状態・目的地・経路・所要時間を確認する。帰還では現在の所属村も照合する。[到着時](../app/Services/CharacterArrivals.php)にも目的地を再確認する。 |

管理画面では[村人・駐屯中の妖精がいる村の入村不可への変更を禁止する](DECISIONS.md#village-disable)。既存の所属・駐屯を自動解除する処理はない。[初回妖精の作成・購入枠の確定](../app/Http/Controllers/Api/CreateCharacterController.php)と[追加枠の確保](../app/Services/ShopFairies.php)では駐屯可否を再判定していない。初回作成・枠確保時は所有者の所属村、購入枠の確定時は確保済みの村を使う。

## 4. チャット機能の構造

| ファイル | 役割 |
|---|---|
| `app/Enums/ChatMessageType.php` | チャット8区分を整数で定義 |
| `app/Models/ChatMessage.php` | チャット履歴モデル、soft delete、公開除外属性 |
| `app/Models/ChatBan.php` | ユーザー単位の茶禁モデル、期限内の判定 |
| `app/Http/Requests/Api/StoreChatMessageRequest.php` | 送信種別と本文、宛先フィールドを検証 |
| `app/Http/Middleware/EnsureChatAllowed.php` | 連投判定前に茶禁の残り時間を通知。保存時にも管理操作と同じ送信者行をロックして再確認する |
| `app/Http/Controllers/Api/ChatController.php` | 履歴取得、公開IDの宛先確認、所属村・DM相手の再確認、保存と配信 |
| `app/Events/ChatMessage.php` | Reverb向けブロードキャストイベント、イベント名 `chat-message` |
| `routes/channels.php` | DMの非公開チャネル購読権限 |
| `resources/js/pages/world/components/panels/ChatPanel.tsx` | 履歴・フィルタ・リアルタイム受信・送信UI |
| `resources/js/pages/world/components/panels/BottomPanel.tsx` | 左にチャット、右にコントローラ用領域を3対1で配置。右下でパネル全体を開閉し、通常の高さと画面高の約80%を切り替える。閉じている間も受信・下書き・フィルターを保持する |
| `resources/js/bootstrap.ts` | AxiosとLaravel Echoの初期化 |
| `resources/js/ChatTest.tsx` | 試作用の画面。ワールドと同じ ChatPanel を使用 |

### ワールドの通知とフォロー

`user_follows` は送信側と受信側の組み合わせを一意にし、解除時に論理削除する。`PUT /api/world/users/{user}/follow` は初回だけ相手の通知を作成する。`DELETE` は解除、再度の `PUT` は既存行の復元となる。

`notifications` の種類は100が歓迎、200がフォロー、300が妖精の帰着。初回フォロー・帰着の取引が確定すると、`WorldNotificationCreated` が受信者専用の `notifications.user.{id}` に配信する。`WorldSocialProvider` が表示中に受け取った新着だけを `ChatPanel` に渡す。ベルの履歴と未読は `/api/world/notifications`・`/unread`・`/read` で本人の行だけを扱う。チャットへの一時表示は `chat_messages` の行を作らない。[通知の画面仕様](VILLAGE_PROGRESSION.md#follow-notifications)

「全て既読にする」は `PUT /api/world/notifications/read-all` を呼び、未表示のページも含めて本人の未読通知に既読日時を付ける。遠征手帳の収穫結果には、明細を開いた時点で別途既読を記録する。

### 今回変更したチャットAPI（コード上の状態）

| Method / Path | 認証 | 処理 |
|---|---|---|
| `GET /api/chat/messages` | ルート自体は非認証 | 全体。ログイン時はユーザー所属村の履歴、送受信DM、閲覧可能なシャウトを含む |
| `GET /api/chat/recipient?text_id=...` | 認証・プロフィール設定済み、60回/分 | 公開ID完全一致で宛先の `id`, `name`, `text_id` を返す |
| `GET /api/chat/send-permission` | 認証・プロフィール設定済み、60回/分 | シャウトの測位前に送信可否を確認。送信可なら204、茶禁中なら422と残り時間を返す |
| `POST /api/chat/send` | 認証・プロフィール設定済み、15回/分 | `type`（`village`, `global`, `direct`, `shout_3`, `shout_6`）と `message`。個人宛は `recipient_text_id` と `recipient_user_id` を照合。叫ぶ場合は `origin_h3` を検証 |

- DMの宛先検索は **`users.text_id`** で行い、DBの `chat_messages.recipient_user_id` に保存。**キャラクターは送信に不要**。
- DMの購読先は **`chat.user.{userId}`**（PrivateChannel、本人のみ購読可能）。従来の `chat.character.{id}` は使用しない。
- 村チャットは**`users.village_id`** から現在の住民を求め、各人の `chat.user.{userId}` に配信。キャラクターの滞在村とは独立。
- 新しいメッセージは `sender_user_text_id` / `recipient_user_text_id` をスナップショット保存。今回の新migrationで旧キャラクター送受信4カラムを削除する。旧DMの送受信ユーザーIDは維持する。
- 過去のDMは `user_id` / `recipient_user_id` で閲覧でき、旧ユーザー公開IDスナップショットは復元されない。APIレスポンスは現在のユーザー公開IDを補完する。
- ChatPanelはユーザー単位のDMチャンネルを1つ購読する。履歴・送信結果・リアルタイム配信では `users.name` を表示し、名前をタップすると相手を選択済みの個人チャットに切り替える。送信済みDMには受信者名、受信DMには送信者名を表示する。
- `GET /api/initial-data` に `user.text_id` / `user.village_id` を追加。旧ユーザー所属村の一括移行は実施せず、未設定ユーザーは村チャット不可。
- DB/enumには8区分が存在するが、**未対応の種類を実装済みとは扱わない**。
- 下書きは画面内で村・全体・DM相手・シャウトの範囲ごとに保持する。配信範囲と履歴の隔離は Laravel の機能テスト、下書きの切替は `node --test tests/chatComposer.test.mjs` で確認できる。

#### 叫ぶ（3マス／6マス）

- 送信時にブラウザで測位し、緯度・経度をH3解像度8のセルへ変換する。ブラウザは最大30秒前の測位結果を再利用できる。測位の拒否・失敗時と配信対象がゼロの場合は下書きを維持する。測位にはHTTPSなどの安全なオリジンが必要。
- `ShoutChat` は PHP の実行環境から Node.js と既存の npm 依存 `h3-js` を使う。現在地を1段目とし、H3の移動回数を2または5に設定する。登録済みの村の住民に個人チャンネルで配信し、本文と `origin_h3` を `chat_messages` に1件保存する。緯度・経度はサーバーへ送らず、発信元セルは履歴APIと配信データに含めない。
- 履歴は所属村を中心としたH3範囲と発信元セルで照合する。所属村ごとの範囲計算結果は1日キャッシュする。送信者は範囲外に所属していても自分のシャウトを読める。関連テーブルのmigrationは不要。

## 5. 主なLaravelモデルと関係

| Model | 主要な役割・確認した関連 |
|---|---|
| `User` | アカウント、Socialite連携、**所属村ID**、複数妖精の所有者、アバター、公開ID |
| `UserSocialAccount` | SNSプロバイダーと外部IDの紐付け |
| `Character` | ユーザー所有の妖精、枠番号、狩猟/採集、暫定 `village_id`（滞在村として扱う） |
| `Village` | H3セルID、地形、座標、精霊樹のレベル（`level`）と累計経験値（`exp`）、隣接セル |
| `Terrain` | 地形コード・色・移動コスト・通行/開拓可否等 |
| `Prefecture` | 都道府県マスタ（soft delete・表示順） |
| `VillageNeighbor` | H3セル同士の隣接レコード |
| `ChatMessage` | チャット履歴、配信区分、送受信ユーザーと公開IDのスナップショット。妖精への参照は持たない |
| `ChatBan` | 発言禁止、管理者、理由、期限 |
| `Notification` | ユーザー通知（Model・migrationあり） |

### 主なDBスキーマ

#### 接続先のDDLを取得する

プロジェクト直下で `php artisan schema:export` を実行すると、Laravelのデフォルト接続からテーブル定義を取得し、[database/schema/current_schema.sql](../database/schema/current_schema.sql) に保存する。local・testing・production のどの環境でも手動で実行できる。調査時には、このSQLがどの接続先で最後に生成されたかを確認する。

既存DBの空欄コメントは `2026_11_30_000000_add_missing_schema_comments` で補う。MySQL／MariaDBのテーブルと列を対象とし、設定済みのコメントは保持する。適用後に `php artisan schema:export` を実行すると、コメントを含む現行スキーマを確認できる。

- HiveeのMySQL／MariaDB接続では `SHOW CREATE TABLE` を使用する。カラム、主キー・外部キー、インデックス、カラムコメント、テーブルコメントがDBの定義どおりに入る。
- テスト用SQLite接続ではテーブルと明示的なインデックスのDDLを取得する。SQLiteにMySQL形式のカラムコメント・テーブルコメントはない。
- 出力対象はテーブル構造で、レコード（migration履歴を含む）、ビュー、トリガー、ストアドルーチンは含まない。コマンドが接続先で行うのは定義の読み取りだけ。
- 定義取得と一時ファイルへの書き込みが完了した時点で既存のSQLを置き換える。エラー時は失敗の終了コードを返し、前回のファイルを保持する。

#### 主なテーブル

- `characters`: `id`（内部ID）、`user_id`、`slot`（ユーザー×枠にunique）、`specialty`、`village_id`（妖精の**滞在村**）。今回の差分migrationで旧 `text_id` を削除する。`village_id` の列名・FK・現行のNULL可否は維持し、DBコメントを「滞在村」に変更する。
- `users`: **今回追加 `village_id`（nullable、villages参照）**。`users.text_id` は既存の公開IDでDMの宛先となる。旧 `active_character_id` は今回の差分migrationでFKごと削除する。
- `villages`: `hex_id` unique、`terrain_code`、座標、精霊樹の現在レベル `level` と累計経験値 `exp`、都道府県ID。
- `terrains` は地形コード、移動コスト、通過・入村フラグなどを持つ。`terrain_harvest_items` が系統・レアリティ別に `items` を参照する。
- `chat_messages`: `user_id`、`recipient_user_id`、`type`、`target_id`、`origin_h3`、本文、削除日時、`sender_user_text_id`、`recipient_user_text_id`。今回、旧 `character_id` / `recipient_character_id` / `sender_character_text_id` / `recipient_character_text_id` を関連FKごと削除する。
- `chat_bans`: ユーザー・理由・期限。

**未実行の差分migrationの順番:** `2026_11_15_200000_add_village_id_to_users_table.php` → `200100_add_user_public_ids_to_chat_messages_table.php` → `200200_remove_character_chat_identity_columns.php` → `200300_update_character_village_comment.php`。元の2026-11-01～11-05のmigrationを修正しても適用済みDBの列は変化しないため、削除は必ず差分migrationで実行する。旧DMのユーザー宛先欠損をチェックしてから削除する。`down()` は削除した過去値を復元できない。

**重要:** migrationの宣言だけでは本番DBの適用済み状態や実際の値は確定できない。DB情報が必要な回答ではmigration、現在のDBスキーマ、既存データの差異を確認する。

## 6. ソースの位置案内

```text
app/
  Console/Commands/ProjectDump.php     # ZIP作成コマンド（共有安全性を要改善）
  Enums/                               # ChatMessageType, CharacterSpecialty
  Events/ChatMessage.php                # ブロードキャストイベント
  Http/Controllers/Api/                # InitialData, Village, Chat
  Http/Requests/Api/                   # StoreChatMessageRequest
  Models/                              # User, Character, Village, Terrain, Chat*
  Services/UserService.php              # ユーザー生成・アバター
bootstrap/app.php                       # ルーティング / statefulApi 等
config/                                 # Laravel構成
routes/api.php                          # APIルート
routes/web.php                          # Socialite + SPAフォールバック
routes/channels.php                     # ブロードキャスト認可
database/migrations/                    # スキーマ変遷
database/seeders/                       # Seeder
resources/js/main.tsx                   # React entry
resources/js/App.tsx                    # Router / 初期化
resources/js/pages/world/              # ワールド・MapLibre・H3・パネル
resources/js/components/               # 共通UI
resources/js/stores/                   # 初期データなど
resources/views/app.blade.php           # SPA用Blade
resources/css/app.css                   # スタイル
vite.config.js                          # Vite / alias @ / TLS等
```

## 所属村の移籍

村詳細の `VillageTransferDialog` は `GET /api/villages/{hex_id}/transfer` で移籍前の所属・待機時間・前回の操作番号を取得する。確認後に同じURLへPOSTする。`VillageTransferController` は所有者行をロックし、対象村の入村可否、所属、待機期限、確認時の条件を再検証する。成功時は初期データ形式で新しい所属を返す。

`users.village_joined_at` は現在の村に入った日時、`village_transfer_available_at` は次回の移籍解禁日時、`village_transfer_token` は最後の移籍操作番号。既存ユーザーにも初回移籍の制限はかからない。環境設定と帰還時の処理は[ゲームルール](GAME_RULES.md#2-マップ開拓移動)を参照。

## 妖精の武器と製作

ワールド上部の「インベントリ」は `GET /api/inventory` でログインユーザーの倉庫と装着中の現物を取得する。`POST /api/inventory/uses` は品目IDと操作UUIDを受け、1個の消費と付与を同じ取引で確定し最新の一覧を返す。[倉庫からのアイテム使用](INVENTORY.md#倉庫からのアイテム使用)

トップパネルの倉庫超過マークには `GET /api/inventory?usage_only=1` で本人の使用数と上限だけを取得する。インベントリ表示中は明細取得・使用・廃棄の応答をゲージとマークで共有する。[倉庫の表示条件](INVENTORY.md#ユーザーのインベントリ)

トップパネルの「妖精」は、1体なら詳細、複数なら一覧を開く。初期データの `characters[]` に `CharacterBag` が重量 `bag_weight`、装備補正込みの上限 `bag_capacity`、満杯判定 `bag_full` を一括で付ける。重量にはスタック品と運搬中の装備個体を含める。バッグの中身は詳細を開いた妖精だけ `GET /api/characters/{character}/details` で取得する。移動・遠征の状態が変わると開いている詳細も再取得する。[妖精の詳細とバッグ](INVENTORY.md#妖精の詳細とバッグ)

装備・製作・手動荷下ろしの旧画面は撤去済み。妖精手帳に装備変更を追加するときは、既存の `GET /api/characters/{character}/weapons` で倉庫の武器、現在の装備、レシピ、帰還状態を取得できる。同じURLへのPUTには変更前と次の品目ID・装備個体IDを送る。`POST /api/characters/{character}/unload` は所属村での一括回収、`POST /api/workshop/crafts` は倉庫材料によるユーザー単位の製作を担当する。[武器と効果](INVENTORY.md#武器)

## 7. 現時点で未確認の重要機能

下記は企画に存在するが、**今回のZIP内の関連API・モデル・画面からは完成実装を確認できていない**。

- キャラクターの枠課金・決済、体力・移動距離の消費式
- 行軍値・開拓度の算定／永続化
- 防具の付け替え・共同収集。
- 手動奉納、精霊樹の成長
- 通貨、アイテム取引、サブスク制限
- 祭り・討伐・財宝・装備・お守り
- チャットの村／都道府県／同盟／周辺セルへの配信

「未確認」は「他のブランチや非同梱ファイルにも存在しない」という意味ではない。

### 今回のゲーム設計と現行データ構造の差分（2026-11-15）

**11月15日時点のパッチの範囲:** `users.village_id`、`chat_messages` ユーザー公開ID控え、ユーザー主体の送受信・Channel/UI、旧キャラクター主体列の削除、`characters.village_id` コメント変更、初期データの `characters[]` 返却、Zustandの複数妖精保持。当時は所属村の登録・変更、移動、倉庫、採集、奉納、購入のUI・APIは未実装だった。その後、初回の所属村登録を実装した。

- **ユーザーの所属村:** `users.village_id`。`villages.id` に外部キー。既存レコードはNULLで開始し、ユーザーの意思確認なしの自動割当はしない。
- **妖精の滞在村:** 11月15日時点では `characters.village_id` を滞在村として扱い、`Character::stayVillage()` を追加した。その後、駐屯地への移動を実装し、到着時にこの列を目的村のIDに更新するようになった。
- **収穫品**は妖精の `character_items` に保管し、所属村への帰還後に `user_items` へ回収する設計。倉庫は初期200個、妖精のカバンは重量制。帰還後の手動回収は実装済み。奉納処理は未実装。
- **倉庫と村移籍**　`user_items.user_id` が倉庫の所有者を示す。所属村が変わっても同じユーザーの在庫を参照する。
- **回収**　到着予定時刻の所属村に帰還すると `CharacterArrivals` が `WarehouseStock::unload` で全量を回収する。移籍は所有者をロックして到着済みの移動を先に処理する。手動回収も同じ倉庫処理を使う。
- **奉納:** ユーザー**倉庫**から現在のユーザー所属村へだけ手動で行う。導入時は倉庫所有・在庫・所属村・量・評価期間を検証し、倉庫在庫減算と村への寄与を同一DBトランザクション等で安全に扱う。
- **有償廃棄:** 遠征先での廃棄権を購入可能にする方針。具体的な課金／権限／ログ／返金処理は未定。
- **チャット履歴互換:** ユーザー主体に統一するため旧行のキャラクター紐付けは削除する。新規・旧DMとも `user_id` / `recipient_user_id` を使用する。旧 `recipient_user_id` がNULLのDMがあればmigrationを停止し補正を促す。**キャラクター単位の送信者・宛先履歴は消えるためバックアップ必須**。

**運用時の注意:** 所属村変更を実装する際、村チャット購読の解除・再購読、切替中の権限競合、履歴をどこまで閲覧可能にするかを必ず設計する。

## 8. 実装時に優先して確認したい具体箇所

1. **今回対応済み（コード上）** — 未対応チャット形式をエラーにする、本文上限を100文字へ統一、都道府県記号コメントを `*` へ整理。
2. 初回の所属登録と所属村の移籍は実装済み。倉庫の所有者はユーザーのため、移籍時に在庫の付け替えは発生しない。
3. **要確認** — 旧 `users.village_id` 欠損データの設定方法、データ移行後の村チャット利用可否。
4. `app/Http/Controllers/Api/VillageController.php` — `saveVillages()` 内でtransaction外とtransaction内の**2回のupsert**があるように見える。保存API登録の有無も確認。
5. `resources/js/main.tsx` — React QueryのProviderがコメントアウト。`useInitialData` とZustand初期データ取得の二重系統を整理する余地。
6. `resources/js/ChatTest.tsx` — 今回 `chat.global` 購読に合わせたが、試作画面としての位置付けは継続。
7. `app/Console/Commands/ProjectDump.php` — `.env` / `database/` / `public/storage` 同梱、出力に `chmod(0777)`。**共有用ZIPとしては安全性の改善を優先。**

この節は**検討候補**であり、今回の依頼と無関係な修正をAIが勝手に実施してよいという意味ではない。

## 9. ソース受け渡し・環境

- 調査したZIPには`.env`、`database/database.sqlite`、`public/storage/users`、ビルド済み`public/build`が存在。
- **秘密値そのものはこの文書に記載しない。**
- ZIP作成スクリプトの現状は `.env` を明示的に同梱する。今後は安全な共有対象だけを収集するように改善する。
- 本番のDBエンジン、キュー接続、キャッシュ接続、Vite開発ドメイン等は実際の環境で確認する。`database.sqlite` がZIPにあるだけで本番DBがSQLiteと決めつけない。
- ZIP中に `tests/` やlockファイルが**同梱されていなかった**。プロジェクト外・別ブランチに存在しないことを意味しない。
