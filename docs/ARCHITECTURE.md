# Hivee — アーキテクチャ

Web アプリの基準ディレクトリは `web/`。以下のコードパスと Artisan・npm コマンドはこれを基準とする。Web の公開先は `web/public/` に限定し、共通資料の `docs/` とモバイルの `ios/`・`android/` を公開領域から分離する。[Docker と本番環境の移行手順](DEPLOYMENT.md)

ゲームの操作と仕様は[概要](GAME_SPEC.md)と[ルール](GAME_RULES.md)、HTTPの認証・入力・応答・例外は[APIリファレンス](API.md)を参照。以下はリポジトリ内の実装を説明する。接続先ごとの適用状況は[DBの確認手順](#database)で判定する。

| 調べたい処理 | 入口 | 主な処理・保存先 |
| --- | --- | --- |
| ゲーム起動・ログイン | [Webルート](../web/routes/web.php)・[App](../web/resources/js/App.tsx) | [認証とプロフィール](#sns連携退会プロフィール設定)、初期データ、入村と妖精作成 |
| 地図の表示・移動 | [ワールド](../web/resources/js/pages/world/Index.tsx)・[useWorldMap](../web/resources/js/pages/world/hooks/useWorldMap.ts) | [地図](#map)、村と地形の実効値、経路と到着処理 |
| 遠征と現地収穫 | [APIルート](../web/routes/api.php) | [遠征](#単独合同の収穫遠征)・[GPS](#gpsによる現地収穫)・[理解度の共通処理](#mastery) |
| 定時戦闘 | [BossController](../web/app/Http/Controllers/Api/BossController.php) | [派遣・戦闘・精算](#ワールドボスの進行)、地図と3D表示 |
| 所持品・村の成長 | [倉庫](../web/app/Services/WarehouseStock.php)・[奉納](../web/app/Services/SpiritTreeOffering.php) | [在庫と装備](#妖精の武器と製作)・[精霊樹](#精霊樹の詳細奉納歴史) |
| チャット・通知 | [配信チャンネル](../web/routes/channels.php) | [配信と閲覧権限](#chat)、ミュート、通報、既読と通知 |
| 運営・保守 | [設定ルート](../web/routes/settings.php)・[スケジュール](../web/routes/console.php) | [管理画面](#管理用の設定画面)・[定期処理](#schedule)・[検証](#verification) |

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

依存バージョンの範囲は [composer.json](../web/composer.json) と [package.json](../web/package.json)、解決済みの版は [composer.lock](../web/composer.lock) と [package-lock.json](../web/package-lock.json) を確認する。ゲーム側はZustandと画面内の状態を使う。React Queryは依存にあるが、[起動処理](../web/resources/js/main.tsx)にProviderは置いていない。

## 2. 画面・通信の全体像

```text
routes/web.php
  └─ Laravel Blade: resources/views/app.blade.php
      └─ Vite: resources/js/main.tsx
          └─ App.tsx (React Router / 初期化 / スプラッシュ)
              ├─ /              → pages/Index.tsx
              ├─ /world         → pages/world/Index.tsx
              └─ /profile/setup → pages/profile/Setup.tsx

React → fetch / Axios → Laravel routes/api.php → Controller / FormRequest → Models / DB
React ← Reverb/Echo ← Laravel Broadcast Event
```

### トップページとお知らせ

公開の `/guide` は `routes/web.php` の固定ルートから `resources/views/guide.blade.php` を返す。専用のViteエントリー `resources/js/pages/PlayGuide.tsx` で検索と項目の展開を行い、ゲームの初期化・音声・ログイン報酬を起動しない。トップからは同じタブ、ワールドからは別タブで開く。

解説の本文は `resources/js/pages/world/components/guides/playGuide.ts` に集約し、ページと小窓の両方で `GuideAnswer.tsx` を表示する。項目IDは `/guide#storage` などのリンクにも使う。各小窓は `PanelGuide` に主題の `topic` と補足の `related` を指定する。`GuideModal` は本文をポータルに出し、Esc・閉じる操作を元の小窓に伝播させない。

- [トップ](../web/resources/js/pages/Index.tsx) は横画面に `valley.webp`、縦画面に `valley-mobile.webp` を使う。ロゴは `hivee.webp`、プレイボタンは `journey.webp` にログイン状態に応じた文字を重ねる。画像は `public/assets/images/index/` に置く。
- [お知らせ欄](../web/resources/js/pages/Announcements.tsx) は[公開API](API.md#initial)から記事を取得する。取得失敗時はこの欄だけ再読み込みでき、ログインやゲーム紹介はそのまま使える。
- 管理画面の「イベント・報酬」→「トップのお知らせ」→「新規投稿」で種類、タイトル（100文字以内）、本文（プレーンテキストで5,000文字以内）を入力する。日時を空にして公開すると即時公開。未来の日本時間を指定すると公開予約になる。編集画面で下書きに戻すと公開や予約を取り下げられる。
- [管理用コントローラー](../web/app/Http/Controllers/Settings/AnnouncementController.php) は管理認証下の `/settings/announcements` に対するPOSTで作成し、`/settings/announcements/{announcement}` へのPUTまたはPATCHで更新する。更新系にはCSRFトークンが必要。`announcements.published_at` は下書きならNULL。公開側は取得時刻以下の行のみを読み、定期処理を必要としない。

### 認証・初期データ

- `routes/web.php`: Google / X（twitter-oauth-2）/ LINEのSocialiteログイン・callbackを定義。
- `app/Http/Controllers/LoginController.php`: SNSログイン後にユーザー・連携アカウントを取得／作成し、Laravel認証ログインする。
- [AccountIdentity](../web/app/Services/AccountIdentity.php) はSNSの識別子や確認済みメールからユーザーを特定し、新規作成時に歓迎通知を登録する。[UserService](../web/app/Services/UserService.php) はSNSの画像の取り込みとユーザー・妖精の画像の差し替えを扱う。
- [初期データ](../web/app/Http/Controllers/Api/InitialDataController.php) の `GET /api/initial-data` は `user` と、系統が確定した所有妖精を枠順に並べた `characters[]` を返す。系統の選択待ちの枠は `pending_character` に `id`・`slot` だけを分けて返す。所属村があれば `user.village` に `id`、`hex_id`、`latitude`、`longitude` を含める。ゲストは `user` と `pending_character` がNULLで、妖精一覧は空。
- `resources/js/stores/useInitialDataStore.ts` の `fetchInitialData()` は初回取得を担当する。同時に呼ばれても進行中のリクエストを共有する。`setInitialData(data)` は取得済みの応答を受け取り、全体の `initData` と画面が読む `user`・`characters` を一度に更新する。入村・妖精作成でも同じ関数を使うため、保存成功後に初期データをGETし直す必要はない。
- `resources/js/App.tsx`: 初期データ取得完了まで画面遷移先の描画を待ち、スプラッシュを表示。

#### 初回プロフィール設定

- [初回設定](../web/resources/js/pages/profile/Setup.tsx)の操作は「登録」と「ログアウト」。退会手続きへのリンクはワールドの「設定」→「プロフィール」に表示する。
- 初めてSNSで作成するユーザーは空の `users.name` とNULLの `users.text_id` で保存し、`/profile/setup` に進む。両方が未設定なら次回ログインでも設定画面から再開する。既存アカウントへのSNS追加連携時は既存の表示名と公開IDを使う。
- 表示名は妖精と共通の `DisplayName` で検証する。公開IDは半角英数字・ハイフン・アンダースコアで3〜16文字。入力中は `GET /api/profile/setup/text-id` で空き状況を確認し、保存時は `POST /api/profile/setup` が小文字にそろえて検証する。保存先の既存ユニーク制約で同時登録の重複も防ぐ。
- 未完了の間は初期データの `user.profile_setup_required` が真になり、ゲーム画面はプロフィール設定に誘導する。開村・入村・妖精作成・チャット送信APIでも完了を確認する。保存成功時は初期データ形式の応答をストアに反映して妖精の仮選択へ進む。

### 公開文書

- 事業者の氏名が載る3ページには[共通レイアウト](../web/resources/views/legal/layout.blade.php)で `noindex` を指定する。Googleがこの指定を読み取れるよう、[robots.txt](../web/public/robots.txt)ではクロールを制限しない。トップページの検索設定は維持する。[Googleの説明](https://developers.google.com/search/docs/crawling-indexing/block-indexing?hl=ja)
- [Webルート](../web/routes/web.php)の `/terms`（利用規約）、`/privacy`（プライバシーポリシー）、`/tokushoho`（特定商取引法に基づく表記）は、未ログインでも[Blade](../web/resources/views/legal/)が全文を返す。ゲームの起動、外部フォント、初期データAPIは不要。[専用CSS](../web/public/assets/css/legal.css)を使用する。
- [共通リンク](../web/resources/js/components/LegalLinks.tsx)はトップ下部とSNSログインに表示する。ショップは商品一覧とコイン購入に限り、同ファイルの `SalesDisclosureLink` で特商法表記だけを表示する。[メール確認](../web/resources/views/login-verify.blade.php)は同じ名前付きルートを使う。ログイン・購入の途中から開いたときは元の画面を残す。
- 公開する事業者情報は[事業者設定](../web/config/legal.php)、購入分とボーナスの有効期限の文面は[共通の記載](../web/resources/views/legal/coin-validity.blade.php)、価格表は [ShopCatalog::packs()](../web/app/Services/ShopCatalog.php) に集約。[公開ページのテスト](../web/tests/Feature/LegalPageTest.php)と[販売開始前の残作業](ROADMAP.md#ショップのstripe決済接続)を参照する。

### SNS連携・退会・プロフィール設定

- [SNSログイン](../web/app/Http/Controllers/LoginController.php)では登録済みのSNS識別子を優先する。初めての連携は確認済みメールを正規化し、同じメールの現役アカウントに紐付ける。メールを取得できても確認済みと判定できない場合は、10分有効の6桁のコードをメールで送り、5回間違えると再ログインを求める。メールのないSNSは識別子で登録する。
- メール登録・再設定は `/login/email`。送信時のユーザーと変更前の認証情報に結び付けた10分間の確認コードを同じセッションで照合する。現役の `users.active_email` の一意制約と `AccountIdentity::resolveVerifiedEmail` をSNSと共用する。設定時に `email_login_enabled_at` を記録。退会前の確認コードを再登録には使えない。
- `/account/withdraw` の確認画面からPOSTすると、SNS連携と認証資格を解除し、ユーザーを論理削除する。同じSNSやメールで再登録すると新しいユーザーIDが発行され、購入・妖精・個人チャットは以前のIDに残る。退会時点の公開ID（`text_id`）は旧アカウントに予約される。村長の退会時は[後任を決める](VILLAGE_PROGRESSION.md#village-mayor)。
- プロフィール画像と村旗は「画像を変更」から画像の選択・削除ができる。未設定なら直接ファイル選択を開き、削除時は確認を挟む。プロフィール画像は本人が選んだ範囲を256×256のPNGで保存し、画面では丸く表示する。削除後は既定アイコンに戻る。
- 設定で変更したユーザー名は14日、公開IDは30日後に再変更できる。初回登録・導入前のアカウントは最初の編集が可能。変更時刻を項目ごとに記録し、保存時にユーザー行をロックして判定する。公開IDは大文字と小文字を区別しない。

### 初回入村と妖精作成

プロフィール設定が完了していて所属村が未設定なら、`/world` へ進む。所属済みなら通常のログイン後の遷移先を使う。ワールドを開いたときの表示は [ワールド画面](../web/resources/js/pages/world/Index.tsx) と [妖精作成モーダル](../web/resources/js/pages/world/components/panels/CharacterCreationModal.tsx) が初期データから決める。

| ワールドを開いたユーザー | 表示 |
|---|---|
| ゲスト | 地図。入村と妖精作成の案内は表示しない |
| ログイン済み・所属村なし | 最初の妖精が必要な場合は系統と名前の仮入力 → 遊び方の案内 → 1枚の地図で開村・入村を選択 → 確認 |
| 所属村あり・命名待ち | 村の命名を先に表示する。決定または「今は決めない」の確定後に通常の手順へ進む |
| 所属村あり・妖精0体 | 最初の妖精の作成。所属確定後に作成が中断された場合もここで再開する |
| 所属村あり・購入済みの選択待ち枠あり | 追加した妖精の選択を再開。初期データの `pending_character` が対象のIDと枠番号を示す |
| 所属村あり・妖精1体以上・選択待ちなし | 所属村を中心に通常のワールドを表示 |

| 認証が必要なAPI | サーバーの処理 |
|---|---|
| `GET /api/villages/{hex_id}` | [VillageMembershipController](../web/app/Http/Controllers/Api/VillageMembershipController.php) が村の名前・現村長・地形ボーナス・所属する村人数・村のレベルなどを返す。`villages.name` がNULLなら `Village::terrain()`（`villages.terrain_code → terrains.code`）を経由して `terrains.name` を使う。未登録セルは404 |
| `GET /api/world/villages?layer=dynamic&selection=1` | [VillageFounding](../web/app/Services/VillageFounding.php) が中心拠点と開村可能な候補を返す。隣接する6マスは表示範囲外も調べる。範囲指定は[通常の地図](API.md#map)と同じ |
| `GET /api/villages/{hex_id}/selection` | 既存村なら周囲のマスも中心に結び付ける。候補の範囲、地形ボーナス、開村時に照合する `version` を返す。選択だけでは土地を確保しない |
| `POST /api/villages/{hex_id}/found` | [開村処理](#village-territory)で中心と周囲6マスを確保し、開村したユーザーを村長にする |
| `POST /api/villages/{hex_id}/join` | 開村済みの中心に入村する。認証ユーザーの行をロックし、所属村IDと初回入村日時（`users.village_joined_at`）を同時に保存する。同じ村への再送は日時を保持して成功扱い。別の村に所属済みなら409。導入前の入村日時はNULL |
| `POST / DELETE /api/villages/{hex_id}/flag` | 所属村の村旗を設定・削除する。ユーザーと村をロックして所属と表示時の画像の版を照合し、村詳細で公開する256pxのPNGを更新する |
| `PUT /api/villages/{hex_id}/name` | 初入村者が見送ると所属村メニューの歯車から全住民が命名できる。改名時は確認時の更新日時と照合する。本人と村をロックし、在籍30日と村全体の改名間隔14日を再検証して、変更と全住民の通知を同時に保存する |
| `POST /api/characters` | [CreateCharacterController](../web/app/Http/Controllers/Api/CreateCharacterController.php) が名前と系統を検証し、ユーザー行をロックする。IDを省略すると入村済みユーザーの最初の妖精を作成する。`character_id` がある場合は本人の購入済みの枠を確定する。どちらも再送で妖精は増えない |

開村・入村・妖精作成のPOSTは保存後に [InitialDataController](../web/app/Http/Controllers/Api/InitialDataController.php) を呼ぶ。フロントが応答を `setInitialData` に渡すと、同じ `/world` 上で所属村・所有数の条件が再評価されて次の画面に切り替わる。

[村選択パネル](../web/resources/js/pages/world/components/panels/VillageSelectionPanel.tsx) は新しく開村する場合と既存村に入村する場合の遊び方を案内する。どちらも同じ地図で選び、確認を閉じても所属は変わらない。所属確定後、妖精も購入済みの選択待ち枠もなければ仮入力の系統と名前を `POST /api/characters` へ送る。通常はこの応答を反映してから命名案内に進む。妖精作成だけ失敗した場合は所属確定時の応答を反映する。[画面の判定順](../web/resources/js/pages/world/Index.tsx)に従い、命名待ちなら命名または見送りを済ませてから妖精作成を再開する。

「ここに開村する」「この村に入村する」「このキャラクターで始める」「出発する」とプロフィールの「登録」は、金縁と茶色のグラデーションを持つ `.world-primary-button` を共用する。文字は16px、上下の余白は各9px、枠線は1pxで、1行のボタンは高さ44pxになる。角丸はTailwindの `rounded`（4px）。[共通ボタンのCSS](../web/resources/css/app.css)

妖精作成画面には外枠やロゴを置かず、見出しを上部、選択した系統の説明、名前欄、確定ボタンを紋章の下に置く。素材は `public/assets/images/characters/` の `select-hunter-3.png`・`select-gatherer-3.png`（立ち絵）と `select-emblem-hunter.png`・`select-emblem-gatherer.png`（選択用の紋章）。中央の紋章はラジオボタンとして操作でき、対応する立ち絵と選択状態を共有する。[専用CSS](../web/resources/js/pages/world/components/panels/CharacterCreationModal.css) が未選択時の彩度30%、選択時の発色、名前欄、狭い画面での配置を担当する。表示時のフェードは600msで、端末の「動きを減らす」設定時は省略する。

#### ワールドの個人設定と通知

右上のメニューから「設定」を開く。ユーザー名・公開ID・自己紹介は `PUT /api/world/settings/profile`、所有妖精の名前は `PUT /api/world/settings/fairies` で更新する。自己紹介は `users.bio` に150文字まで保存でき、初期データの本人と村民手帳のプロフィールに含める。空欄はNULLで、再変更の待ち時間はない。妖精の一括変更は、対象がすべて本人の妖精であることを確認してから一度のトランザクションで保存する。

プッシュとメールの配信設定は `users.notification_preferences` に保存し、`/api/world/settings/notifications` のGETで取得、PATCHで変更する。ブラウザごとの許可とテスト送信は右上のメニュー →「設定」→「通知設定」にある。ベルはゲーム内のお知らせを確認する入口。端末通知は、同じブラウザで本人のワールドが手前にあるかを確認してから表示する。[通知の種類と表示先](VILLAGE_PROGRESSION.md#ブラウザ通知)

個人チャットの受信者が該当行を画面に表示すると、`PUT /api/chat/messages/read` が `chat_messages.recipient_read_at` を記録してメールの送信予定を取り消す。毎分の `world:send-notification-emails` は送信直前にも受信設定を確認し、30分未読の個人チャットと配信対象のお知らせを共通のHTMLメールで届ける。[メールの配信条件](VILLAGE_PROGRESSION.md#ワールド設定とメール通知)

帰着通知は `notifications.related_id` に遠征ID、`return_details.member_id` に当該妖精の遠征参加IDを保存する。満杯・超過時の重量と上限も帰着時点の値を保持する。帰着メールを希望した人は通知作成時点の10分後に配信対象となり、送信時に通知の `read_at` と参加者の `result_read_at` を確認する。手帳からの既読要求には、開いた明細に含まれる本人の妖精IDを渡す。

#### 精霊樹と妖精の経験値

- 精霊樹のゲージは所属村の詳細、妖精のゲージは右下の顔から開く操作カードと妖精の一覧・詳細で表示する。見出しの `user.village.display_name` は村選択画面と同じモデルのアクセサを使い、村名が未設定なら地形名を返す。

- 初期データの `user.village` と `characters[]` の各要素は `level`、累計 `exp`、現在レベル内の進捗率 `exp_progress_percent` を返す。進捗率はモデルの読み取り用アクセサで算出する。モデルと精霊樹の成長条件画面は同じ[累計EXP表](../web/config/progression.php)を参照する。[増加量と表示例](GAME_RULES.md#精霊樹と妖精の必要exp)
- [ExperienceService](../web/app/Services/ExperienceService.php) の `award` は妖精または村の行をロックして累計EXPとレベルを一緒に保存する。村のレベルが一度に複数上がっても、成長の節目とレベルアップ通知は各1件にまとめる。個別目標の達成条件・報酬額・二重受領防止は目標側が担当する。
- 保存確定後、`experience.updated` を妖精の所有者または所属村の住民にプライベート配信する。ワールド画面は通知・再接続・タブ復帰時に初期データをバックグラウンドで再取得する。`BottomPanel` が `useExperienceSync` を維持し、チャットや妖精の表示を切り替えても購読し直さない。

#### 精霊樹の詳細・奉納・歴史

- 村詳細から開く[精霊樹の詳細画面](../web/resources/js/pages/world/components/tree/SpiritTreeDialog.tsx)に、[精霊樹の立体表示](../web/resources/js/pages/world/components/tree/TreePortrait.tsx)、[奉納フォーム](../web/resources/js/pages/world/components/tree/TreeOffering.tsx)、[歴史の絞り込み](../web/resources/js/pages/world/components/tree/TreeHistory.tsx)を配置する。立体表示は地図と同じ成長表でGLBを選び、専用の描画領域を使う。読み込み中・描画不可の場合は村詳細と同じWebPを表示する。
- [SpiritTreeController](../web/app/Http/Controllers/Api/SpiritTreeController.php) は対象村とログイン本人の組み合わせで、`village_mastery_contributions` の熟練度貢献と `spirit_tree_events` の奉納実績を返す。移籍で集計を区切らない。他村の歴史は成長の節目だけに限定し、所属村では奉納明細も含めて20件ずつ取得できる。[APIと閲覧条件](API.md#spirit-tree)
- [SpiritTreePreference::current](../web/app/Services/SpiritTreePreference.php) は日本時間の5日間ごとに全村共通の好みを決める。期間中の初回取得時に `spirit_tree_preferences` の `starts_on`（開始日・主キー）に対して `picks`（品目IDと特別枠かどうかの配列）を保存する。同時に抽選した場合は先に保存された結果を読み直す。
- [SpiritTreeOffering](../web/app/Services/SpiritTreeOffering.php) はユーザーと村の行を順にロックし、所属・移籍トークン・在庫・好み補正後の単価を再確認する。`WarehouseStock::change` での減算、`ExperienceService::offer` での成長判定、履歴の記録を同一トランザクションで確定する。本人の功績は `total_exp` 全額、村の成長は実際の増分 `tree_exp` のみ。[倉庫と奉納](INVENTORY.md#tree-offering)
- [成長条件の管理](../web/app/Http/Controllers/Settings/SpiritTreeController.php)は管理者認証のある `GET /settings/spirit-tree?level=5` と `PUT /settings/spirit-tree/{level}`。1段階8枠をまとめて保存し、同じ段階の並行更新を検出する。[SpiritTreeGrowth](../web/app/Services/SpiritTreeGrowth.php) は `spirit_tree_requirements` の全村共通条件と `spirit_tree_progress` の村別実績を照合する。EXPが足りても素材が揃うまでレベルは上げず、村詳細のゲージは満タンに保つ。
- [履歴と好みのテーブルを追加するマイグレーション](../web/database/migrations/2026_12_19_010000_create_spirit_tree_events.php)を参照。`spirit_tree_events` は奉納（`offering`、重要度1）に確定時の明細を保存し、節目（`level_up`、重要度2）には個人情報を含めない。`(user_id, reference)` は一意で、同じ奉納の再送時は保存済みの結果を使う。

### シーンのBGMとクリック効果音

- [初回の音設定と変更画面](../web/resources/js/audio/AudioSettings.tsx)は、初期データ取得後、ログイン中の本人の `user.audio_preferences` が未設定ならプロフィール入力やログイン報酬より先に表示する。ゲストと未回答者は無音。旧ブラウザ設定は引き継がない。
- [再生設定](../web/resources/js/audio/audioPreferences.ts)はアカウント単位で `users.audio_preferences`（JSON）に保存する。NULLは未選択。両方OFFも選択済み。[保存API](API.md#settings)の成功後に選んだ音のみ有効にする。ワールドの「設定」→「音の設定」から個別に変更でき、OFFは保存を待たずに停止する。別端末では次の起動・再読み込み時に反映される。
- ワールド画面は `useSceneBgm('bgm-2')` でBGMをループ再生する。シーンを管理するコンポーネントでこのフックに渡す曲名を変えると切り替わり、`null` または画面離脱で停止する。自動再生が制限されたときは次のクリック・キー操作で開始する。[BGMの登録・再生処理](../web/resources/js/audio/useSceneBgm.ts)
- BGMは `public/assets/sound/bgm/{曲名}.mp3` に置く。`bgm-1` から `bgm-5` を指定でき、再生する曲だけを取得する。音源は `bgm-1`、`bgm-2`、`bgm-3` の3曲。`bgm-3` は探索用に作曲した「星露の精霊樹」（60秒ループ）。
- 効果音は `public/assets/sound/effect/` にMP3を置き、ファイル名から拡張子を除いた名前を `effectNames` に追加する。効果音ONのときだけ登録音を読み込み・デコードし、例えば `<button sound-effect="click-1">` のクリックで再生する。同じ音の再生中は連打を無視する。OFFでは地図操作の音も止める。[効果音の登録・再生処理](../web/resources/js/audio/soundEffects.ts)
- 上部の村名と照準の操作音は `click-1`。地図のH3セルは個別のHTML要素を持たないため、MapLibreがマスのクリックを判定したときに `playSoundEffect('click-2')` を呼ぶ。

### API通信中の表示

Axiosの送信処理を [bootstrap.ts](../web/resources/js/bootstrap.ts) で包み、[useApiLoading.ts](../web/resources/js/stores/useApiLoading.ts) が表示先ごとの通信件数を管理する。同じ表示先で並行した通信がある間はスピナーを保ち、エラーやキャンセルでも終了した通信の分だけ件数を戻す。

| Axiosの `loadingScope` | 表示と利用箇所 |
|---|---|
| フレームのID | [PanelFrame](../web/resources/js/pages/world/components/panels/PanelFrame.tsx) 自身が枠内だけを覆い、内容を不透明度0.8にして操作を止める。村の確認・入村は親から同じIDを渡し、チャットの送信はフレームのContextからIDを受け取る。履歴取得中はタブを操作できるように本文内に読み込み状況を表示する |
| 指定なし | `App.tsx` に1つ置いた [ScreenLoading](../web/resources/js/components/ApiLoading.tsx) が全画面を白25%・ぼかし4pxで覆う。妖精の作成送信が該当する。スピナーはパネルと共通 |
| `false` | 起動時の `/api/initial-data` と、地図の登録済みマスを取得する `/api/world/villages` で使用。前者はHiveeロゴを表示し、後者は地図の上に全画面スピナーを重ねない |

### ワールドショップ

`/world` の画面上部にある「ショップ」から商品一覧を直接開く。購入依頼は送信前にユーザー別の `sessionStorage` に保存し、応答が途切れた場合も同じ取引番号で照会・再試行する。明細の戻りURLを開く操作は読み取り専用。ショップの通信は共通の `PanelFrame` にローディングを表示する。[ShopModal.tsx](../web/resources/js/pages/world/components/shop/ShopModal.tsx)

| 担当 | 確認する箇所 |
|---|---|
| 商品・プラン | [shop.php](../web/config/shop.php) に販売候補・絞り込み・コイン購入プランを設定する。[ShopCatalog](../web/app/Services/ShopCatalog.php) は価格が設定された品目を `items.shop_price_coins` の単価で掲載する。[討伐用品](SHOP.md#boss-supplies)の効果表示には[派遣時と同じ定義](../web/app/Services/Bosses/Catalog.php)を使う。 |
| 注文・履歴API | [ShopController](../web/app/Http/Controllers/Api/ShopController.php) が購入依頼を検証し、ログインユーザー本人の残高・履歴・明細を返す。 |
| 取引の確定 | [ShopCheckout](../web/app/Services/ShopCheckout.php) が購入者の行をロックして取引番号を照合し、注文・コイン仕訳・商品購入時の倉庫加算を一括で確定する。 |
| 決済後の明細 | [ShopModal](../web/resources/js/pages/world/components/shop/ShopModal.tsx) はStripeの保留注文だけ [本人の注文照合](../web/app/Http/Controllers/Api/ShopController.php) を呼ぶ。既存セッションを照会し、Webhookと同じ `StripeCheckout::reconcile` で一度だけ確定する。待機中の再取得は明細GETに限定し、画面を閉じると止める。 |
| 決済画面からのブラウザバック | Stripeの決済先を受け取ったらタブ内の保留情報に `checkoutOpened` を記録する。再読み込み時と `pageshow` によるキャッシュ復元時に注文を照合し、[再開条件](../web/resources/js/pages/world/components/shop/shopTypes.ts)を満たすときだけプラン選択を復元する。決済先URLは保存しない。 |
| 本番鍵と注文モード | [StripeCheckout::live()](../web/app/Services/StripeCheckout.php) は通常鍵・制限付き鍵の本番判定を購入受付と商品登録で共有する。注文時の `shop_orders.stripe_live` を決済セッションの `livemode` と照合する。 |
| カード決済 | [StripeCheckout::sessionParameters()](../web/app/Services/StripeCheckout.php) で本番の都度価格とテスト用の登録済み価格に共通の `allowed_payment_method_types` を設定する。[両方の送信内容を検証](../web/tests/Unit/StripeCheckoutTest.php)。 |
| 本番の商品登録 | [shop:stripe-coins](../web/app/Console/Commands/RegisterStripeCoins.php) は販売プランをStripeと照合し、`--apply` と確認入力で不足分だけ登録する。[本番での手順](SHOP.md#hivee本番のコイン商品登録)。本番Checkoutの価格指定は従来どおり。 |
| 実決済・期限 | [StripeCheckout](../web/app/Services/StripeCheckout.php) と [ShopWallet](../web/app/Services/ShopWallet.php) が決済通知、購入単位の残高・配賦、失効を管理。[接続と検証](SHOP.md#stripe接続時の引き継ぎ)。[Hiveeサンドボックス](SHOP.md#hiveeサンドボックスの税込コイン決済)では注文日時と購入条件から登録済みの税込価格を選び、Stripe Taxで計算する。 |
| 運営 | `Settings/OperationsController` は調査・売上・問い合わせ、`Settings/RewardsController` は宝箱・討伐工房を担当。いずれも既存の管理Basic認証。公開の `/contact` は support_requests に保存し、返信は手動。FAQは `/faq`、メンテナンス画面は `errors/503.blade.php`。 |
| [プレゼント管理](VILLAGE_PROGRESSION.md#operator-gifts) | [GiftController](../web/app/Http/Controllers/Settings/GiftController.php) と [作成画面](../web/resources/js/settings/gifts.tsx)。[差分](../web/database/migrations/2026_12_26_010000_schedule_operator_gifts.php)で旧単品を明細・配布回に移し、旧受取番号を維持。`operator_gifts` に配布設定、`operator_gift_items` に品目、`operator_gift_templates` に宛先と日時を除く内容を保存。 |
| 予約と受取 | [OperatorGifts](../web/app/Services/OperatorGifts.php) の `gifts:publish` を毎分実行。予定日時の索引から最大100設定を選び、行ロック下で1設定1回分の `operator_gift_deliveries` を発行して次回を更新する。未処理分は次の実行で追いつく。設定と予定日時の一意制約、本人と配布回番号の `player_reward_claims` 一意制約で再送を防止。受取はユーザーのロック下で全在庫と無償コインを同時に確定。[テスト](../web/tests/Feature/AdventureTest.php) |
| ガイドと収穫 | `AdventurePanel` をガイド表示時に読み込む。`AdventureRewards` が本人の進捗・受取を確定し、`TreasureChests` は遠征・GPSの収穫確定時に共通の箱を移す。 |

価格表、履歴の調査手順、並列テストの実行方法は[ショップ仕様](SHOP.md)を参照。

<a id="map"></a>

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
| `resources/js/pages/world/map/registeredHexLayer.ts` | `terrainCache.ts` から保存地形を読み、`terrainData.ts` で村の状態を合成して描画 |
| [TerrainPublisher](../web/app/Services/TerrainPublisher.php) | [地形ファイルの発行と復旧手順](TERRAIN_DATA.md)。編集確定後の一括発行と金曜の定期照合 |
| `resources/js/pages/world/stores/useWorldStore.ts` | ワールドで選択中のセルIDを1件保持。未選択時は `null` |
| `resources/js/pages/world/stores/useWorldUIStore.ts` | パネルの開閉状態 |
| `resources/js/pages/world/components/panels/HexInfoPanel.tsx` | 選択した村の名前・精霊樹画像とLvを表示。地図と同じ成長段階を使い、画像は `public/assets/images/trees/stage-{段階}.webp` に配置する。村人・妖精の件数と一覧の切り替えは `VillageStats`、通常収穫枠と村独自アイテムの表示は `VillageHarvestItems` が担当 |

### 表示と操作

- `TopPanel` の村名は視点を保ったまま村の詳細を開き、隣の照準は地図を所属村へ戻す。`useWorldUIStore` で `windows.hexInfo` と `fairyPanel` を排他的に開く。村詳細の位置はチャットの開閉で変えず、重なった部分ではチャットを手前に出す。
- [村民手帳](../web/resources/js/pages/world/components/social/ResidentBook.tsx)の「探索実績」から[狩場の地図](../web/resources/js/pages/world/components/social/ResidentGroundMap.tsx)を開いたときにだけ、手帳の対象者の `hunting-grounds` を取得する。[実績の集計](../web/app/Services/ResidentRecord.php)と訪問・達成の条件を共有し、[H3セルと中心点](../web/resources/js/pages/world/map/residentGrounds.ts)を2色で描画する。ワールドの選択・視点は維持し、閉じると地図を破棄する。本人は `source=fairy` と `source=gps` の地図を切り替える。表示中だけ方式別に取得結果を再利用する。現地収穫だけで訪れた狩場は本人以外の地図・探索集計から除く。
- 村の詳細は最初に件数・収穫品を取得する。村人か妖精を開いた時だけ `GET /api/villages/{hex}/residents` または `GET /api/villages/{hex}/fairies` を呼ぶ。応答は `data` と `next_cursor`。「もっと見る」は `next_cursor` を次のリクエストの `cursor` に渡す。1回50件で、末尾では `next_cursor` がNULLになる。[一覧API](../web/app/Http/Controllers/Api/VillageRosterController.php)・[一覧の画面部品](../web/resources/js/pages/world/components/panels/VillageRoster.tsx)
- 村詳細の `can_join` は中心の「村人」、`can_station` はそのマスの「駐屯中の妖精」と名前プレビューを制御する。空き地・周囲では駐屯欄のみ表示できる。収穫品の表示は独立。村長名は在籍確認済みの `mayor_user_id` で村民手帳を開き、村人一覧は各行の `is_mayor` で印を付ける。
  - 名前プレビューと駐屯一覧は、所有する妖精のIDに一致する名前・紋章だけをボタンにする。押すと行き先選択を解除し、村の情報から右下の顔と同じ `FairyDock` の操作カードに切り替える。
- 村人は入村日順に名前・サムネイル・入村日を表示する。妖精は駐屯開始順に系統アイコン・名前・Lv・所有者の所属村を表示する。所属村から駐屯地までの距離は、個人・所属村の補正を入れずに求める通行可能な最小コスト経路の歩数。同じ村か経路不明なら村名だけを表示する。どちらの一覧も同じ日時はID順、日時不明は末尾とする。
- 妖精は初回作成、購入後の選択確定、移動の到着時に `characters.stationed_at` を記録する。出発と同時に駐屯を解除し、移動中と購入後の未選択枠はどちらの村にも数えない。村詳細・妖精一覧の取得でもその村への期限済み移動を確定し、予定到着時刻を記録する。移行前の駐屯日時は推定しない。
- 村詳細の回帰テストは、移動中の両村の件数、遅れて到着処理した場合の駐屯日時、迂回経路の歩数、同日時・日時不明を含む52件のページ境界を検証する。[機能テスト](../web/tests/Feature/CreateCharacterTest.php)・[駐屯開始日時のマイグレーション](../web/database/migrations/2026_12_05_040000_add_stationed_at_to_characters.php)
- 表示範囲の村一覧には `has_village_items` を含める。[村独自アイテムの目印](../web/resources/js/pages/world/map/villageCrystals.ts) は精霊樹と地図座標を共有し、該当セルの左下に赤いGLBを配置する。品目の一覧と地図の判定は `Village::availableSpecialDropItems()` の条件を共用し、妖精・GPSのいずれかに当選可能な在庫があれば表示する。[画像・テスト村](INVENTORY.md#村独自アイテム)
- 持ち主の初期データに含まれる `characters[].destination_village.hex_id` から、移動先のセルに紫の破線を1本ずつ描画する。選択村の詳細には、その村へ移動中の所有妖精の名前をすべて表示する。到着後は更新された初期データでマークと名前を切り替え、開いている村の駐屯数も再取得する。
- マス選択時は青い塗りが中心から外周へ約0.5秒で広がる。別のマスを選ぶと演出も切り替わる。移動先は紫の破線に沿う光が約3秒周期で明滅する。端末で「動きを減らす」を設定している場合はどちらも静止表示になる。

- 村を選ぶとマスを中央に寄せ、到着後にその村へ向かう駐屯・収穫の操作を表示する。妖精を直接選ぶとその妖精の周囲に行き先を選ぶ操作を表示する。遠征中・移動中は活動の吹き出しを表示する。
- 移動の小窓は `GET /api/villages/{hex}/travel` で所有妖精の候補と経路を読み、確定時の `POST /api/villages/{hex}/travel/{character}` で出発する。扇形メニューの旗は常に12時の位置に表示し、精霊樹のないマスではグレーアウトして操作を無効にする。両APIも精霊樹と同じ基準で目的地を検証し、村のないマスならHTTP 422を返す。出発時は妖精を行ロックし、村・地形の設定を再読込して見積もりを照合する。確認した経路が変わった場合は、所要時間が同じでもHTTP 409を返す。成功時の応答は初期データと同じ形式。
- 妖精の候補一覧から出発確認まで、小窓の外ではドラッグ・スワイプで地図を移動し、ホイール・ピンチで拡縮できる。この間は目的村を固定し、別のマスをタップしても村の選択・詳細・操作メニューは切り替わらない。小窓を閉じるとマスを再び選べる。
- 候補取得と出発はどちらも `VillageTravelRoutes::toDestination()` を使う。`village_neighbors` の通行可能な辺を目的村から逆向きに探索し、出発村ごとに経路を復元する。経路上のH3セル列を `path`、その区間数（`count($path) - 1`）を `steps`、地形係数にマスごとの短縮を反映した所要秒数を `seconds` として返す。候補APIは `steps` の昇順で「○マス先・所要時間」を表示できるように値を渡す。[経路選択と迂回時の表示例](GAME_RULES.md#2-マップ開拓移動)
- [TravelBonuses](../web/app/Services/TravelBonuses.php) は本人・所属村の理解度を `target_id` ごとにまとめ、周辺地形別の割合と合わせて候補間・往復で共有する。各進入先の時間に残る割合を1万分率で求め、経路を比較する。補正がある片道は `segments` に各マスの基準時間（0.1秒単位）と残る割合を記録する。`ExpeditionRules::timeLeg` が妖精の速度と[マス単位の下限](GAME_RULES.md#travel-discount)を反映し、確定秒数と `offsets` に変換する。
- 収穫では `ExpeditionBooking` が予約・参加時点の各自の往路と復路を記録し、`ExpeditionClock` が集合した編成の速度で復路を確定する。未確定時の `segments` はAPIで除外する。収穫結果の抽選用に保存する理解度とは判定時点が異なる。
- 妖精を選ぶと、`travelRoutePreview.ts` が候補の `path` に沿って、出発地・通過マス・目的地の中心に淡いピンクの光点を描く。光点の基準直径はマス幅の約17.6%で、各中心をズームに応じて幅3〜5pxの同色の線で結ぶ。点と線にはぼかしをかける。
- 出発確認では背景のぼかしを4pxから0.5pxに弱める。小窓は幅36rem以上の横画面で右側、それ以外では下部に配置する。`travelRouteCamera.ts` は小窓の実寸から地図の空き領域を求め、選択時の傾きと方角を保って経路を収める。その倍率で収まらないときだけ引き、選び直し・終了時に元の視点へ戻す。
- 経路の光点は芯と線を静止させ、外側の光だけが約3.2秒周期でゆっくり膨らんで淡くなる。端末で「動きを減らす」を選んでいる間は静止表示にし、タブが非表示の間はアニメーションを休止する。
- 移動中は出発村を `characters.village_id` に保ち、目的村・出発時刻・到着予定を保存する。`CharacterArrivals::settle()` は期限到来分の駐屯地を更新して移動情報をクリアする。運用環境ではLaravelスケジューラを起動する（cronで毎分 `php artisan schedule:run`、または `php artisan schedule:work`）。到着タスクは毎秒実行される。初期データ取得・候補取得・出発時にも本人の期限済み移動を確定する。
- `characters.travel_path` は通常のH3配列または短縮時の `{path, offsets}` を保存する。初期データは従来の配列と任意の `travel_offsets` に分ける。GLBは駐屯位置と途中のセル中心を結び、`characterTravelTrack.ts` が累積時間の割合から現在区間を求める。配分のない旧経路は等間隔で再生する。再表示時は出発時刻と到着予定から位置を復元し、到着処理で経路もNULLに戻す。
- 地図の妖精モデルは4つのアニメーションを内蔵する。駐屯中は `idle`、移動中は `walk` を再生する。遠征の出発待ちの `hand-up` は、弓・杖を掲げたまま膝を曲げ、両足で跳んで着地する1.65秒のループ。収穫中の `pick-up` は、立った姿勢からしゃがんで手を伸ばし、採ったものを引き寄せて立ち上がる2.6秒のループ。GLBビューアでも各動作を個別に選べる。[狩猟系モデル](../web/public/assets/images/characters/map-hunter-elf.glb)・[採集系モデル](../web/public/assets/images/characters/map-gatherer-elf.glb)
- 歩行中は足元を経路上に保って、その妖精を駐屯時の1.8倍で表示する。到着予定時刻に達した時点で通常サイズに戻り、待機動作に切り替わる。倍率を調整する箇所は `WALKING_SCALE`。[地図の妖精モデル描画](../web/resources/js/pages/world/map/worldModelLayer.ts)
- 村詳細は `with_stationed_preview` を指定し、駐屯数と同じ条件で系統・名前を最大10体まで表示する。所有妖精を優先し、同じ優先度では駐屯日時順。駐屯数を押すと全員の一覧を開ける。
- 村詳細は同じリクエストに `with_hunting_mastery=1` を付け、選択した狩場に対する本人と現在の所属村の理解度を取得する。遠征出発時と同じ `HuntingMastery::forTarget` で読み、100 bps を1%として表示する。所属村や初回入村前は応答の `hunting_mastery` がNULLになる。[理解度の表示・蓄積・抽選](VILLAGE_PROGRESSION.md) 同時に `travel_bonus` で地形分と理解度込みの短縮率を返す。ここでは閲覧者の所属村で判定し、表示中の村の `bonus_terrains` とは区別する。
- 右下の妖精の操作カードから行き先を選ぶと、`GET /api/characters/{character}/destinations?mode=harvest|station` が本人の妖精の状態と経路を確認し、候補のH3セルを返す。地図は表示範囲の候補に色を重ねる。タップ後は既存の遠征設定または駐屯移動の確認画面に妖精IDを渡し、出発時にサーバーが経路と出発条件を再確認する。[行き先選択の操作](HARVEST_EXPEDITIONS.md)
- 地図の妖精はモデルの頭部と足元を画面に投影してタップ範囲を決める。収穫遠征では選んだ妖精の名前と残り時間を吹き出しに表示し、その妖精の保存済み経路を重ねる。往路は赤、各自の駐屯地への復路は青。詳細や中止操作は遠征手帳から開ける。
- 村と駐屯中の妖精のメニューは [MapActionMenu](../web/resources/js/pages/world/components/MapActionMenu.tsx) を共用する。ボタンの直径は対象セルの画面上の幅の32%（24〜44 CSS px）。タッチ端末では44 CSS pxのタップ範囲を確保する。地図右上のガイドは直径28 CSS pxの丸に18 CSS pxの「？」を表示し、44 CSS pxの範囲で開ける。

- 現在のH3解像度設定は `8`（`config.ts`）。
- 所属村がなければ梅田（緯度 `34.699549`、経度 `135.486715`）を中心に開く。所属村があるときは画面中央に表示する。入村直後・視点リセットも同じ配置。チャットや妖精のカードの開閉では地図の視点を維持する。
- **初回の村選択**　通常の地形色を残し、[村選択の描画と判定](../web/resources/js/pages/world/map/villageSelection.ts)で既存村の中心・周囲に青い縁、開村できる中心に緑の光ともやを重ねる。選べないマスには重ねない。もやの画像は全候補で共有し、動きを抑える設定では静止させる。確認中は候補の表示を外し、選んだ村の中心と周囲をまとめて強調する。
- **通常の地図の村境**　画面端の周囲マスから中心まで含むよう余白を取って取得する。通常の範囲応答の `center_hex_id` ごとに登録済みの土地を結合し、村選択と同じ形で外周を緑、中心を金色にする。旧来の1マス村は中心だけ。全村の描画データを1つのGeoJSONにまとめ、ズームに応じて線幅と濃さを調整する。目的地や所属村・駐屯地の目印はその上に描く。
- **通常の地図**　初回は未選択。所属村は明るい緑、妖精の滞在セルは明るい青で、`villageHighlightLayer.ts` が縁の内外にグラデーションを重ねる。外側の光は表示専用で、隣接セルの選択範囲やH3判定は変えない。同じセルが両方に該当する場合は緑の縁から内側の青へつなげて表示する。クリック座標からH3セルIDを求め、独立した選択レイヤーで扱う。
- 所有妖精の `characters[].stay_village` に滞在村のH3 IDと座標を含める。狩猟・採集に対応するGLBはセルの南東側から配置し、精霊樹を置く中央を空ける。同じセルの追加個体は東側で北へずらして描画する。右下の妖精の「現在地」または「出発地」で滞在村に、左上の照準で所属村に視点を移動する。
- 自分の所属村では精霊樹の手前に[村人モデル](../web/public/assets/images/characters/map-villager-girl.glb)を1人、基準サイズの1.2倍で表示する。移籍中は地図・右下の妖精を隠し、村人だけを経路上に描く。村人の待機GLBに歩行時の手足の動きを付け、タップ時は経路と残り時間を表示する。妖精の駐屯数・操作対象には含めない。`idle` で呼吸とまばたきを再生し、村人が画面外なら村人のための再描画は要求しない。
- 狩猟・採集・村人のGLBは同じファイル名で差し替える。更新時は[地図の描画処理](../web/resources/js/pages/world/map/worldModelLayer.ts)の `CHARACTER_MODEL_VERSION` を上げて、3体の読み込みURLの `?v=` を更新する。妖精の `Head` ノードはマップのタップ範囲の計算にも使う。
- 村旗があるマスは範囲取得APIの `flag_url` を使い、[村旗の描画処理](../web/resources/js/pages/world/map/villageFlags.ts)で中心から下端までの45%の位置に表示する。マスの表示サイズから求めた基準幅に、初期ズーム13では1.3倍（最大42px）、ズーム12以下では1.5倍の補正をかける。最小サイズは18px。ズーム11以上で左下のクリスタルが近い場合は右へ寄せる。村旗の保存・削除に成功したら表示範囲を再取得する。
- [登録済みマスの白い境界線](../web/resources/js/pages/world/map/registeredHexLayer.ts)は幅1px。初期ズーム13以上で不透明度70%、11で55%、10で0%とし、間は滑らかに変える。管理画面のマス選択地図も同じ線を使う。村旗は10まで表示し、10未満で隠す。地形色、所属村・駐屯地の縁取りは維持する。
- インベントリ・お知らせなど閉じられるモーダルは背景をタップしても閉じられる。Escと同じキャンセル処理を通し、送信中や初回命名など各画面の制限を適用する。
- 画面の初期化に React の `key` を使うときは、画面の種類と対象IDを組み合わせる。ワールドではログインボーナスが非表示中もインベントリと同じ親の下に存在するため、両方にユーザーIDだけを指定すると、再描画後に操作できないインベントリが残る。アカウント切替時は `WorldSocialProvider` のキーが変わり、下部パネルを含む子画面も初期化される。一覧の各行には、その一覧内で一意のIDを使える。
- 長いモーダルでは見出しと閉じるボタンを上部に残し、装飾枠の内側で本文をスクロールする。共通枠を使う画面では [PanelFrame](../web/resources/js/pages/world/components/panels/PanelFrame.tsx) の `scrollBody` を指定する。
- 取得した村一覧のうち、開村済みの中心拠点に精霊樹を配置する。地図のズーム11以上で表示し、GLBは段階ごとに1回読み込む。所属村のレベルは経験値通知で更新された初期データを反映する。
- `/world` のマスは第1段階（種）が0m、第2段階（発芽）が50m。以降は精霊樹の成長表に従って1段階ごとに25m上がり、第3段階は75m、第4段階は100m、第10段階は250m。精霊樹のないマスは0mのまま。同じ段階内のサイズ変更や代用GLBには左右されない。精霊樹・妖精・ボス・村旗もこの高さに合わせる。表示専用で距離や移動時間には影響しない。
- 第一段階（村Lv1〜2）の種が見えているとき、その村をクリックまたはタップすると金色の筋が一度光って元に戻る。地図の描画側で村ごとに再生し、成長度や経験値には影響しない。
- ワールドでは最後にクリックしたセル1件をGeoJSONソース `hex-grid`、レイヤー `hex-fill` で強調し、村情報も同じセルを参照する。別のセルをクリックすると選択が入れ替わり、同じセルを押し直すと選択を維持する。
- ワールドは初回と先読み範囲を越えた `moveend` で `GET /api/world/villages?layer=dynamic` を呼ぶ。必須の `south`・`north`・`west`・`east` で絞り込んだ現在値を、IndexedDBの検証済み地形と合成し、ソース `registered-hex` の塗り・輪郭と精霊樹で共用する。セル境界用の余白に加え、表示範囲の各辺に約20%の余白を先読みする。読み込み済みの範囲内なら再取得せず、移動で不要になったリクエストは中断する。静的データを使えないときは同APIの `layer` を省略する。既存の `GET /api/get-registed-villages` と管理用 `GET /settings/api/villages` は従来の一覧を返す。
- 緯度・経度の範囲検索を支える複合インデックスは `2026_11_29_000001_add_coordinates_index_to_villages_table` を参照。
- 地図が破棄されるときにイベント解除・API abort・`map.remove()` の処理がある。

- MapLibreスタイルは `VITE_MAPTILER_KEY` があればMapTiler、なければMapLibreデモスタイルを利用する分岐がある（キーの値は文書化しない）。

### 単独・合同の収穫遠征

遠征の帰着時に、荷下ろしを実行したかを `harvest_expedition_members.unloaded_at_return` に保存する。結果APIは本人の帰着済みの明細にこの値を含める。導入前に帰着した行はNULLのまま扱う。

バッグからの帰還は駐屯移動APIに `return_home: true` を送る。出発処理では所有者行をロックして所属村と目的地を照合し、通常移動と同じ経路・時刻を記録する。到着時は `CharacterArrivals` が現在の所属村に応じて荷下ろしする。

ワールドの稲穂ボタンから遠征を作成する。狩場の募集印から参加し、トップパネルの「遠征手帳」で本人の進行状況と結果を確認できる。結果の展開時に `PUT /api/expeditions/{id}/result/read` が所有者の参加記録へ既読日時を保存する。古い結果は `GET /api/expeditions/results?before={id}` で帰着順に追加取得する。[画面と抽選の仕様](HARVEST_EXPEDITIONS.md)

候補取得・予約・持ち込み変更・取消・結果照会の入力と応答は[収穫遠征API](API.md#expeditions)を参照。

[遠征フォーム](../web/resources/js/pages/world/components/expeditions/ExpeditionForm.tsx)は選んだ妖精の効果と参加後の編成の見込みを表示する。候補取得、移動、抽選には共通の[系統効果の計算](../web/app/Services/ExpeditionRules.php)を使う。[抽選処理](../web/app/Services/HarvestDropCalculator.php)の7枠の重みをグレードごとに集計して画面の確率を求める。予約時にクライアントから倍率は受け取らない。

[受付](../web/app/Services/ExpeditionBooking.php)と[進行](../web/app/Services/ExpeditionClock.php)は同じ遠征行をロックする。毎秒のスケジューラと画面からの照会は共通の進行処理を使う。各段階は予定時刻を起点に進み、終了時に予約・収穫明細・EXP付与元を照合できる。従来の即時収穫履歴は旧テーブルに残る。

### GPSによる現地収穫

- [GPS収穫のAPI試験](../web/tests/Feature/GpsHarvestTest.php)と[手帳の公開範囲](../web/tests/Feature/ResidentHuntingGroundsTest.php)はテスト用SQLiteで実行する。[別マスへの同時送信](../web/tests/Feature/GpsHarvestRaceTest.php)は、空の専用MariaDBの `harvest_test` に接続できる隔離ソケット `EXPEDITION_TEST_SOCKET` を指定し、Nodeと `h3-js` を利用できる環境で単独実行する。

- ワールド右下の「GPS収穫」ボタンと画面はプロフィール設定と所属村の確定後に有効になる。妖精の作成状況には依存しない。状態取得・プレビュー・確定は [GpsHarvestController](../web/app/Http/Controllers/Api/GpsHarvestController.php) で未所属なら409を返す。
- [現地収穫画面](../web/resources/js/pages/world/components/GpsHarvest.tsx)が操作時だけ測位し、[API](API.md#gps-harvest)へ送る。実機ではHTTPSと位置情報の許可が必要。[サーバーのマス判定](../web/app/Services/GpsCellResolver.php)は `node` と既存の `h3-js` を使う。PHP実行ユーザーからNodeと [変換スクリプト](../web/resources/js/support/gps-harvest-cell.mjs)を使えるようにする。緯度経度は標準入力で渡し、DBに保存しない。対象パスをTelescopeの記録から除外する。申告された座標自体の真偽は保証できない。
- [地図の表示](../web/resources/js/pages/world/map/gpsHarvestView.ts)は既存のMapLibre上に測位点とサーバー確定のH3境界を投影する。終了時に視点を戻し購読を解除する。確認・再測位・収穫時のみ測位する。待ち時間はレスポンスのサーバー時刻を基準に画面内で更新し、定期通信しない。
- [収穫処理](../web/app/Services/GpsHarvest.php)はユーザー行をロック後に所属村と待機時間を再確認し、倉庫・図鑑・在庫・熟練度と `gps_harvest_states` を同一トランザクションで更新する。ユーザーごとに直近の受付IDと時刻、村名・地形名を含む結果を1件だけ保持する。`harvested_at` から共通の5分、`cell_cooldowns` のH3別Unixミリ秒から各3時間の期限を判定する。成功ごとに期限切れを除去し、最大36マスを保持する。切替前の行はNULLで、旧3時間が経過するまで全マスで待機する。先に [差分migration](../web/database/migrations/2026_12_27_140000_add_cell_cooldowns_to_gps_harvest_states.php) を適用し、旧処理と新処理を混在させずにサーバーと画面を切り替える。地形補正前の通常抽選率には [設定](../web/config/gps-harvest.php) を共用する。 測位後のプレビューと確定時は [TerrainDropBonus](../web/app/Services/TerrainDropBonus.php) を使う。
- `user_hunting_masteries.harvest_count` は両方式の合計、`gps_harvest_count` はその内数。本人以外は両者の差が正の狩場だけを参照する。実績の区別を失わないよう、GPS実績がある場合はこの列のロールバックを止める。

### アイテム図鑑と村詳細の収穫枠

`GET /api/world/harvest-collection` はログイン中のユーザーの図鑑を返す。`terrain` は地形別の全枠、`village` は入手済みの村独自品。村詳細の `GET /api/villages/{hex_id}?with_harvest_items=true` も地形枠の判定を共有する。未発見の地形枠には系統とレア度を返し、品目コード・品名・説明・重量は送らない。村独自枠のプレビューは入手前から品名と重量を返す。[図鑑の取得処理](../web/app/Services/HarvestCollection.php)・[村詳細の取得処理](../web/app/Http/Controllers/Api/VillageMembershipController.php)

図鑑を読むときは品目マスタと `user_harvest_collection` を照合する。たとえば、村独自枠にもある弓をショップで買うと、そのユーザーの弓に累計収穫0個の行ができる。同じ弓を遠征で1個持ち帰ると1個になる。後日に別の村でもう1個収穫すると、同じ行が2個になる。[入手実績の更新](../web/app/Services/WarehouseStock.php)・[図鑑の掲載条件と過去分の移行](VILLAGE_PROGRESSION.md#アイテム図鑑とサイドクエスト)

<a id="mastery"></a>
### 収穫経路で共通に使う処理

[HuntingMastery](../web/app/Services/HuntingMastery.php) が個人と所属村の追加抽選・記録を担当する。確率は100分の1ポイント単位で、上限は10,000。通常枠の後に個人・精霊樹の順で独立に当落を決める。村独自枠は [VillageSpecialDrops](../web/app/Services/VillageSpecialDrops.php) で方式別の在庫を引く。

| 処理 | 遠征 | 現地収穫 |
| --- | --- | --- |
| 追加抽選の基準 | 参加者の記録値の最大を個人・樹別に取り、妖精ごとに抽選 | 本人とその時点の所属村の加算前の値 |
| 記録の重複防止 | 遠征参加行の加算記録 | ユーザーごとの受付番号と待機期限 |
| 関連サービス | [ExpeditionHarvest](../web/app/Services/ExpeditionHarvest.php) | [GpsHarvest](../web/app/Services/GpsHarvest.php) |

個人の累計と現地分は同じ行で更新する。上限到達後も回数を数え、[村民手帳](../web/app/Services/ResidentRecord.php)の他人向け地図では累計が現地分を上回るマスだけを返す。村への功績は上限までの実増分だけを計上する。

### DBとの関係

- `terrains` が地形コード・色・移動コスト等を保持。
- 地形別の収穫品は `Terrain::harvestSlots()` から品目を参照する。マイグレーションは旧JSONの全件移行後に `terrains.default_resources` を削除する。[登録・移行ルール](INVENTORY.md)
- `villages` がH3の `hex_id`、緯度経度、地形コード、精霊樹の `level` と累計 `exp` を保持する。 `center_village_id` が村の中心を指す。中心の `mayor_user_id` は現村長、`founded_at` は開村日時。
- `village_neighbors` がセル間の隣接ペアを保持。
- `VillageController::getRegistedVillages()` が登録済みマスを描画用JSONに整形して返す。
- 村の登録・削除は管理画面の `POST /settings/api/villages` を使う。

<a id="terrain-retirement"></a>
### 旧地形の整理と収穫品の移行

2026年12月22日の地形整理は、旧地形の廃止2件と新地形の追加3件に分けている。`php artisan migrate:status` で確認し、未適用分を順に実行する。湖まで適用済みの環境では、地形関連で残るのは墓地の差分だけになる。

1. [13地形の廃止](../web/database/migrations/2026_12_22_010000_retire_terrains.php)で初期品目91品を削除し、38地形から25地形に整理する。公園・緑地を緑地に改名する。
2. [サービスエリアの廃止](../web/database/migrations/2026_12_22_020000_retire_service_area.php)でさらに初期品目7品とその収穫枠を削除し、24地形にする。
3. [海溝・洞窟・霊峰・聖域・魔境・大農場の追加](#fantasy-terrains)で42品を登録し、30地形・210枠にする。
4. [湖の追加](#lake-terrain)で7品を登録し、31地形・217枠にする。
5. [墓地の追加](#cemetery-terrain)で7品を登録し、32地形・224枠にする。

各差分と一緒に、[廃止処理](../web/database/migrations/support/RetireTerrainHarvests.php)・[追加処理](../web/database/migrations/support/AddTerrainHarvests.php)・[地形別の定義ファイル](../web/database/data)・収穫品画像の追加と削除を配布する。既存のマスを新地形に自動で割り当てる処理はない。

既存マスは `villages.terrain_code` を次の対応で付け替える。マスのID、H3、隣接関係は維持する。

| 変更対象 | 移行後 |
| --- | --- |
| 城（`castle`） | 遺跡（`ruin`） |
| 空港（`airport`）、遊園地（`amusement`）、ダム（`dam`）、病院（`hospital`）、ランドマーク（`landmark`）、ショッピングモール（`mall`）、大都市（`metropolis`）、工業地帯（`industrial`）、川沿い（`riverside`）、スタジアム（`stadium`）、ターミナル駅（`station`）、大学・研究所（`university`） | 平地（`plain`） |
| 公園・緑地（`park`） | 表示名を緑地に変更。コードと収穫枠を維持 |
| サービスエリア（`service-area`、第2段階） | 平地（`plain`） |

廃止処理が終わった第2段階では24地形が残る。収穫や村の地形ボーナスは置き換え後の地形で判定する。

- DBから廃止した計14地形の収穫枠と初期品目98品（通常84品・共通エピック14品）を削除する。廃止品を残る地形と共有している場合や分類が収穫物と異なる場合は処理を中止する。専用画像はコードと一緒に削除する。
- 廃止品は倉庫・妖精のカバン・図鑑・受取明細・村独自品の設定からも削除する。廃止品を含むセットとガチャは非公開にする。精霊樹の好みに廃止品が含まれる期間は、次回の参照時に再抽選する。
- 川沿いで採れた「ヨシの茎」は、若枝の弓・芽吹きの杖・若葉の鎌の製作条件から外す。残る材料と必要数は変えない。

本番適用前にDBのバックアップを確保する。既存の平地・遺跡と移行したマスは移行後の地形コードだけでは区別できず、削除済みの所持品も復元できない。地形整理にプレイデータの初期化は不要。後日地図を転送する場合は、廃止地形の再登録を防ぐため、移行済みの開発DBから改めて書き出す。

<a id="fantasy-terrains"></a>
### 海溝・洞窟・霊峰・聖域・魔境・大農場の追加

[6地形の追加マイグレーション](../web/database/migrations/2026_12_22_030000_add_fantasy_terrains.php)は、[地形・収穫品の定義](../web/database/data/2026_12_22_fantasy_terrains.json)に従い、以下の6地形と計42品を登録する。続く[湖の追加](#lake-terrain)と[墓地の追加](#cemetery-terrain)はそれぞれ独立した差分で適用する。

| 地形 | コード | `movement_cost` | 補正前の移動時間（1マス） |
| --- | --- | ---: | ---: |
| 海溝 | `trench` | 3 | 30秒 |
| 洞窟 | `cave` | 2 | 20秒 |
| 霊峰 | `sacred-peak` | 3 | 30秒 |
| 聖域 | `sanctuary` | 1 | 10秒 |
| 魔境 | `demon-realm` | 2 | 20秒 |
| 大農場 | `great-farm` | 1 | 10秒 |

地形追加時に既存のマスは自動変更しない。新しい狩場を地図上に設けるときは、管理画面の `/settings/villages` で対象のマスに地形を設定する。6地形とも既定値は `harvest_seconds=60`、`can_pass=1`、`is_developable=0`、`is_territory_eligible=0`。

[Terrain::NO_SETTLEMENT](../web/app/Models/Terrain.php) の6地形では、開村・駐屯と村の周囲への編入を禁止する。地形変更前にマス単位で許可してあっても、[Village](../web/app/Models/Village.php) はどちらの実効値も偽として扱う。モデルを経由しない[開村候補の取得](../web/app/Services/VillageFounding.php)と[駐屯先の検索](../web/app/Services/VillageTravelRoutes.php)でも同じ地形を除外する。

[図鑑](../web/app/Services/HarvestCollection.php)と[精霊樹の好み](../web/app/Services/SpiritTreePreference.php)は地形別の品目設定を参照する。地図に未配置の地形も図鑑に載り、次に好みを抽選するときの候補に入る。

<a id="lake-terrain"></a>
### 湖の追加

[湖の追加マイグレーション](../web/database/migrations/2026_12_22_040000_add_lake_terrain.php)は、[湖と収穫品の定義](../web/database/data/2026_12_22_lake_terrain.json)から `lake` と7品を登録する。既存マスは変更しない。配置は `/settings/villages` で行う。

湖の初期値は `can_pass=1`、`is_developable=0`、`is_territory_eligible=1`。川と同様、周囲6マスに編入でき、マスごとの設定を優先する。`Terrain::NO_SETTLEMENT` には含めない。移動係数は5（補正前は1マス50秒）、基本収穫時間は60秒。

適用後は、次の照会で湖の登録内容を確認できる。狩猟（1）・採集（2）は各3行、共通（NULL）はエピック1行になる。[素材への変更](#harvest-materials)後の採集レアは「蒸留水」、共通エピックは「湖月の真珠」。各画像は `public/assets/images/items/harvest/{item_code}.webp` で確認する。

```sql
SELECT t.code AS terrain_code, t.can_pass, t.is_developable, t.is_territory_eligible,
       h.specialty, h.rarity, i.code AS item_code, i.name
FROM terrains AS t
JOIN terrain_harvest_items AS h ON h.terrain_code = t.code
JOIN items AS i ON i.id = h.item_id
WHERE t.code = 'lake'
ORDER BY COALESCE(h.specialty, 3), h.rarity;
```

<a id="cemetery-terrain"></a>
### 墓地の追加

[墓地の追加マイグレーション](../web/database/migrations/2026_12_22_050000_add_cemetery_terrain.php)は、[墓地と収穫品の定義](../web/database/data/2026_12_22_cemetery_terrain.json)から `cemetery` と7品を登録する。既存マスは変更しない。配置は `/settings/villages` で行う。適用後の標準構成は全32地形、[通常192枠](terrain_resources_proposal.md)と[共通エピック32枠](TERRAIN_EPICS.md)の計224枠。

墓地の初期値は湖と同じく `can_pass=1`、`is_developable=0`、`is_territory_eligible=1`。マスごとの設定を優先し、`Terrain::NO_SETTLEMENT` には含めない。移動係数は1（補正前は1マス10秒）、基本収穫時間は60秒。

上のSQLの `'lake'` を `'cemetery'` に替え、狩猟3品・採集3品・共通エピック1品を[通常枠](terrain_resources_proposal.md)と[共通枠](TERRAIN_EPICS.md)の一覧で照合する。

<a id="harvest-materials"></a>
### 地形収穫品を素材へ変更

[差分マイグレーション](../web/database/migrations/2026_12_25_231000_replace_terrain_harvest_materials.php)が[新旧対応表](../web/database/data/2026_12_25_harvest_materials.json)に沿って狩猟5品・採集16品・共通エピック12品の名称と説明を更新する。分類が収穫物で、コードと地形・系統・レア度が一致し、他の地形枠で共有していない品だけを対象にする。名前と説明はそれぞれ変更前の値と一致する場合だけ更新する。巻き戻し時も同様に変更後の値と比較する。

[次の差分](../web/database/migrations/2026_12_26_020000_refresh_terrain_materials.php)で[21地形の42枠](../web/database/data/2026_12_26_harvest_materials.json)を更新する。雪原の狩猟レアは両方の差分に含まれるため、変更した枠は通算74枠。地形をまたぐ移動も含め、変更後の全枠で品目IDと品名が重複しないことをトランザクション内で検証してから更新する。対象枠が見つからない場合や分類・割り当て・品名が想定と異なる場合は中止し、独自の説明文は残す。

[追加の差分](../web/database/migrations/2026_12_26_030000_adjust_terrain_materials.php)で[平地・川・海・渓谷の6枠](../web/database/data/2026_12_26_harvest_materials_followup.json)を更新する。海の狩猟レアと渓谷の狩猟ノーマルを再変更し、通算78枠になる。芽吹きの杖の材料は平地の採集ノーマルのIDを引き継ぐため、麦2個で製作できる。

[神社と山の差分](../web/database/migrations/2026_12_26_040000_update_shrine_mountain_harvest.php)で採集ノーマルをそれぞれタケノコ、しいたけに変更し、通算80枠になる。

[11地形の差分](../web/database/migrations/2026_12_26_060000_update_terrain_materials_and_epics.php)は[狩猟5枠・採集9枠・共通エピック2枠](../web/database/data/2026_12_26_terrain_materials_and_epics.json)を更新する。うち5枠は再変更で、通算91枠。キンモクセイの花・シカの落ち角・ゼンマイ・アコヤ真珠は移動先の枠に名称・説明・画像を引き継ぐ。42枠・6枠・2枠・16枠の各差分は[同じ検証・更新処理](../web/database/migrations/support/RefreshTerrainMaterials.php)を使う。

品目IDとコードはそのままなので、以前に入手した分も新しい品名で倉庫や図鑑に表示する。確定時の品名を保存した報酬履歴は書き換えない。ボス報酬や村独自枠の割り当ては変更しない。独自設定で同じ品目IDを参照している場合はそちらでも新しい品名になる。旧画像の復元には変更前のファイルが必要。

<a id="village-territory"></a>
### 7マスの開村と所属の単位

`villages` の1行はH3の1マス。通過可否 `can_pass`、中心候補・駐屯先にできるか `is_developable`、周囲にできるか `is_territory_eligible` は独立した条件で、それぞれNULLのときだけ地形の値を継承する。 ただし[追加6地形](#fantasy-terrains)では中心・駐屯と周囲の禁止を優先する。

| `center_village_id` | 役割 | 参照するデータ |
| --- | --- | --- |
| NULL | 村に含まれない土地 | 地形、移動、収穫、討伐、理解度はマスごとに保持 |
| 自分のID | 中心拠点 | 所属・駐屯、精霊樹、村長、村名・村旗、村チャット |
| 他の中心のID | 周囲の土地 | 狩場は選択したマスのまま、村の情報は中心から取得 |

[VillageTerritory](../web/app/Services/VillageTerritory.php) は周囲だけを地形別に数える。同じ村に属する別々のマスの収穫物や理解度は合算しない。[地形ボーナス](GAME_RULES.md#territory-bonus)の対象は、所属村内外の同じ地形。

[VillageFounding](../web/app/Services/VillageFounding.php) は開村を次の順序で確定する。

1. トランザクション内で本人をロックし、初回は未所属、移籍は現在の所属と待機条件を確認する。開村直後に本人が同じ村への要求を再送しても、村長・開村日時・命名状態は変えない。
2. サーバーの隣接表から周囲6マスを取得し、中心と周囲の行を主キー順にロックする。異なる中心が同じ土地を使おうとした場合も全マスの空きを再検査する。
3. 中心・周囲の条件と確認時の地形構成を再検証する。占有済みまたは構成変更は409、周囲の不足・禁止地形などは422。
4. 周囲の未占有行を6件更新できた場合に限り、中心、村長、開村日時、所属と命名待ちを同時に確定する。競合時は全体を取り消す。

### 無人の村の廃村

最後の村人が離れるとき、[村長継承](../web/app/Services/VillageSuccession.php)で中心の `disbands_at` を7日後に設定する。期限前の入村・移籍は [User::enterVillage](../web/app/Models/User.php) で解除する。[期限の移行](../web/database/migrations/2026_12_21_010000_schedule_village_disbandment.php)では導入時点で住民のいない既存の中心に限り、適用時点から7日間の猶予を与える。[帰還用の列と索引](../web/database/migrations/2026_12_21_010100_prepare_disbanded_stations.php)も合わせて適用する。保存済みのDDLより後の変更。

毎分の `villages:disband-due` は期限の索引から古い順に最大100村を処理する。[廃村処理](../web/app/Services/VillageDisbandment.php)は村ごとのトランザクションで中心をロックし、期限・中心・現住民を再確認する。[村固有の記録](VILLAGE_PROGRESSION.md#disbandment)だけを削除して領域を解放し、村旗ファイルはコミット後に削除する。処理が遅れた場合も期限後の入村は拒否する。

遠征・討伐の旧村への参照 `home_id` は解除する。駐屯地が消えた行動中の妖精は `characters.station_lost` で区別し、元の経路に沿って帰着する時点で所属村に戻す。別の駐屯地へ移動中なら有効な移動先を優先する。これにより同じ土地の新しい村への意図しない駐屯や貢献を防ぐ。

<a id="legacy-villages"></a>
### 既存の村の移行とテスト用の初期化

[移行処理](../web/database/migrations/2026_12_19_030000_add_village_territories.php)は、入村歴、村名・村旗、精霊樹の成長、現在の所属、妖精の駐屯・移動先など、利用記録のあるマスを中心1マスの村として保護する。既存の周辺マスを自動では確保しない。開村日時は不明のためNULL、村長は[自動での引き継ぎ](VILLAGE_PROGRESSION.md#village-mayor)と同じ基準で選ぶ。入村不可の旧村は村選択画面でグレーになる。周囲を持たない村の地形ボーナスは0%。新しく村を開くときは7マスすべての条件を満たす必要がある。

**ローカル・テスト環境専用**　[旧村の初期化](../web/app/Console/Commands/ResetTestVillages.php)で村選択から試す場合は、移行後に `php artisan villages:reset-test` で対象件数と接続先を確認する。既定では書き込まない。

ここでの「テスト」は実行環境を指す。対象を `users.is_test_user = 1` に限定する処理はない。一般ユーザーを含む旧村の所属と進捗が初期化される。所有妖精のLv・EXPは残る。リリース前の[旧経験値表によるテストデータ](CONSISTENCY_REVIEW.md#exp-migration)は変換しない。

- 旧村に所属するユーザーの所属・移籍待ちを解除し、村名・村旗・村長を未設定に戻す。精霊樹はLv1・0EXPに戻し、成長履歴、奉納の進捗、村の理解度と貢献記録を削除する。旧村チャットは非表示にし、村名やLvアップの通知メールの送信予約を取り消す。所有済みの妖精は駐屯日時を解除し、村の選び直し後に再配置する。
- H3と隣接関係・地形設定・独自ドロップ、個人の理解度・持ち物・妖精、完了履歴、個人チャットは保持する。
- 新制度で開いた村、移動中の妖精、出発待ちを含む未完了の遠征や未精算の討伐が残る場合は中止する。

実際に初期化する場合は、DBをバックアップし、スケジューラーを停止する。`php artisan down` でメンテナンス中にしてから `php artisan villages:reset-test --apply --database=対象のDB名` を実行する。`--database` は書き込み先の照合用。確認時にも指定した場合は名前が一致しないと中止する。保守モードの確認を省くのは `testing` 環境でのインメモリSQLiteだけ。結果を確認後、`php artisan up` とスケジューラーの再開を行う。削除前の状態に戻すには保存したバックアップを使う。

### リリース前の全アカウント初期化と地図転送

[初期化の対象・確認・復旧手順](PLAY_RESET.md)を参照。旧村の初期化とは対象が異なる。両環境でマス・地形・隣接関係を残し、村名や精霊樹などの進行だけを初期化する。プレイ履歴とアカウントは全件削除する。本番で `--sync-map` を指定した場合のみ地形コードとH3 IDで登録・更新し、転送された隣接関係を追加する。

### ローカルで全マスの村独自ドロップを解除する

`database/clear-village-drops.mjs` はローカル作業用。Gitの管理対象外で、新規クローンや通常のGitデプロイには含まれない。`.env` の `APP_ENV=local`、開発用URL（`https://local.hivee-g.com:8081/`）と MySQL 接続先（`host.docker.internal:3306` の `hivee`）が一致する場合のみ使用できる。実行環境と設定が矛盾する場合や Laravel の設定キャッシュがある場合は、件数確認も含めてDB接続前に停止する。

妖精とGPSの両方で、全マスの抽選率・配置品・初期数・残数を削除する。地形の通常抽選、品目マスタ、図鑑掲載フラグ、獲得済みの品、設定画面は維持する。すでに抽選を終えた遠征の受取内容も変わらない。

1. プロジェクト直下で `node database/clear-village-drops.mjs` を実行し、対象4表の件数を確認する。
2. 収穫や配置の編集を止め、`node database/clear-village-drops.mjs --apply=hivee` を実行する。復旧用SQLを `storage/app/private/village-drop-backups/` に保存・照合してから、4表の削除と空になったことの確認を1回のトランザクションで行う。
3. 復旧が必要な場合は、同じDBの対象4表が空で、参照先のマスと品目が残っていることを確認し、MySQLクライアントで実行時に表示されたSQLファイルを読み込む。

### 所属・駐屯の確定時に確認する条件

画面の表示状態にかかわらず、各POSTはトランザクション内で対象の村と地形をロックして読み直す。[Village](../web/app/Models/Village.php) の `allowsInitialMembership()` は `hasSpiritTree()` と同じ判定で、`center_village_id` が自分のIDと一致し、実効 `is_developable` が真のときだけ許可する。

| 処理 | 確定時の確認 |
| --- | --- |
| [初回入村](../web/app/Http/Controllers/Api/VillageMembershipController.php) | ユーザー行をロックする。所属済みの同じ村への再送は変更なしで成功し、別の村への初回入村は409。未所属なら入村可否を確認する。 |
| [移籍](../web/app/Http/Controllers/Api/VillageTransferController.php) | 本人の現在の所属・移籍トークン・待機条件を照合し、既存村では有効な中心か再確認する。開村時は `founding_version` を使い、`VillageFounding::claim` による7マスの確保、旧村の継承、新村への所属を一緒に確定する。 |
| [駐屯地変更](../web/app/Http/Controllers/Api/CharacterTravelController.php) | 本人の所有妖精に限定してロックし、出発元・移動状態・目的地・経路・所要時間を確認する。帰還では現在の所属村も照合する。[到着時](../web/app/Services/CharacterArrivals.php)にも目的地を再確認する。`allowsStationing()` は開発可のマスを対象とし、廃村期限に達した未解放の中心だけ除く。`VillageTravelRoutes::destinations` も同じ条件に通行・到達判定を加える。 |

管理画面では[村人・駐屯中の妖精がいる村の入村不可への変更を禁止する](DECISIONS.md#village-disable)。開村済みの中心・周囲も保護する。管理画面での変更によって所属・駐屯を自動解除することはない。[初回妖精の作成・購入枠の確定](../web/app/Http/Controllers/Api/CreateCharacterController.php)と[追加枠の確保](../web/app/Services/ShopFairies.php)では駐屯可否を再判定していない。初回作成・枠確保時は所有者の所属村、購入枠の確定時は確保済みの村を使う。

### 所属村の移籍

村の中心に `villages.recruitment_message` と `recruitment_updated_at` を保存する。村詳細・既存村の入村・移籍の確認で `Village::recruitmentDetails()` を共用する。[更新API](../web/app/Http/Controllers/Api/VillageRecruitmentController.php)では本人、中心の順にロックし、所属と村長権限、編集前の文面を再確認する。募集文による入村制限は設けない。

村の方針は中心の `policy_message` と `policy_updated_at` に保存し、`Village` の通常のJSON出力では隠す。`VillageTerritory::details` は閲覧者の所属がその村の中心IDと一致するときだけ `policyDetails()` を含める。更新は募集文と別の[村長専用API](API.md#membership)で同じ権限・競合判定を使う。廃村・初期化時は両方の本文と日時を消去する。

[FairyRange](../web/app/Services/FairyRange.php) はH3の直線距離と装備込みの範囲を判定する。解像度8の同一基底内は整数座標、五角形周辺・基底をまたぐ場合は既存のNodeとh3-jsで一括計算。駐屯候補は所属村と駐屯地の両方から届くマスに限定する。収穫の上限は所属村の精霊樹Lv5ごとに1増やし、予約時にも再計算する。装備効果は station_range（駐屯）と hunting_range（収穫）。加算と割合に対応。ボス討伐の `Dispatch` は `withDistance: false` で往復経路を求め、最終戦までに到着できるかを検証する。

移籍の時刻と経路は users.village_journey、同行者は通常の移動列と travel_path.transfer に記録する。所属変更と出発は同じ取引で確定し、期限到来後は CharacterArrivals が所有者単位で駐屯を確定する。

[TerrainBlessings](../web/app/Services/TerrainBlessings.php) は精霊樹の奉納と同一取引で個数・土地を抽選する。user_blessings はユーザー・祝福別の累計と受領済み段階、blessing_rewards は全地形共通の段階と無償コイン、blessing_reward_items は各段階の品目・数量・並び順、spirit_tree_events.blessings は再送用の明細。廃村時も個人の累計は残す。新地形を追加するときは対応する blessing_ 品目を登録する。管理画面ではプレゼント管理と [品目一覧](../web/app/Services/RewardCatalog.php) と [画像付き選択画面](../web/resources/js/settings/GiftPicker.tsx) を共用。コインは奉納ごとにまとめて ShopWallet::gift で記帳する。

村詳細の `VillageTransferDialog` は `GET /api/villages/{hex_id}/transfer` で移籍前の所属・待機時間・前回の操作番号を取得する。確認後に同じURLへPOSTする。`VillageTransferController` は所有者行をロックし、既存村への入村または新規開村の可否、所属、待機期限、確認時の条件を再検証する。成功時は初期データ形式で新しい所属を返す。

[VillageSuccession](../web/app/Services/VillageSuccession.php) が移籍・退会の後任を共通の条件で選ぶ。現村長は `GET /api/villages/mayor/successors` か退会確認画面で後任候補を取得できる。指名は候補の `users.id` を `successor_id` に指定する。公開IDの変更や再利用で別の人に引き継がれないよう、確定時は本人と村をロックし、固定IDで候補の所属を再確認する。指定がなければ[貢献度順で引き継ぐ](VILLAGE_PROGRESSION.md#village-mayor)。

`users.village_joined_at` は現在の村に入った日時、`village_transfer_available_at` は次回の移籍解禁日時、`village_transfer_token` は最後の移籍操作番号。既存ユーザーにも初回移籍の制限はかからない。環境設定と帰還時の処理は[ゲームルール](GAME_RULES.md#2-マップ開拓移動)を参照。

### 妖精の武器と製作

ワールド上部の「持ち物」は `GET /api/inventory` でログインユーザーの倉庫と装着中の現物を取得する。`POST /api/inventory/uses` は品目IDと操作UUIDを受け、1個の消費と付与を同じ取引で確定し最新の一覧を返す。[倉庫からのアイテム使用](INVENTORY.md#倉庫からのアイテム使用)

トップパネルの倉庫超過マークには `GET /api/inventory?usage_only=1` で本人の使用数と上限だけを取得する。インベントリ表示中は明細取得・使用・廃棄の応答をゲージとマークで共有する。[倉庫の表示条件](INVENTORY.md#ユーザーのインベントリ)

右上メニューの「妖精」は、1体なら詳細、複数なら一覧を開く。初期データの `characters[]` に `CharacterBag` が重量 `bag_weight`、装備補正込みの上限 `bag_capacity`、満杯判定 `bag_full` を一括で付ける。重量にはスタック品と運搬中の装備個体を含める。バッグの中身は詳細を開いた妖精だけ `GET /api/characters/{character}/details` で取得する。移動・遠征の状態が変わると開いている詳細も再取得する。[妖精の詳細とバッグ](INVENTORY.md#妖精の詳細とバッグ)

装備・製作・手動荷下ろしの旧画面は撤去済み。妖精手帳に装備変更を追加するときは、既存の `GET /api/characters/{character}/weapons` で倉庫の武器、現在の装備、レシピ、帰還状態を取得できる。同じURLへのPUTには変更前と次の品目ID・装備個体IDを送る。`POST /api/characters/{character}/unload` は所属村での一括回収、`POST /api/workshop/crafts` は倉庫材料によるユーザー単位の製作を担当する。[武器と効果](INVENTORY.md#武器)

### ワールドボスの進行

- [ActiveBosses](../web/app/Services/Bosses/ActiveBosses.php) が全国一覧と出現案内の対象・地図の位置を共通化する。`GET /api/world/bosses/active` は帰還前の所有者の実人数を副問い合わせで一括集計する。画面の一覧は表示中だけ15秒ごとに更新し、地図へ移動してから従来の地図APIの署名を取得する。
- `world:boss-appearances` は30秒ごとに出現後120秒未満の開催を確認し、開催IDごとに `Cache::add` で重複を抑止する。[BossAppeared](../web/app/Events/BossAppeared.php) はキュー配信時にも有効な開催・都道府県を照合し、所属村または有効な駐屯地が同じ都道府県の本人の `chat.user.{id}` だけに送る。退会、移転中の拠点、未選択枠、喪失した駐屯地は除外する。`ChatPanel` は同じ開催IDの再送をまとめ、チャットの一時行に「地図へ」を出す。ブラウザ通知・メール・DM既読・村チャットの権限には影響しない。

- `Dispatch` は派遣確定時の往復経路を `boss_sorties.stats.route` に保存し、`BossSortie::retreat` は帰還開始秒を同じJSONに記録する。`BossTravel` は `GET /api/expeditions` で本人の未帰着分を一括取得する。経路未保存の旧派遣に限り現行の通行条件で補完し、開催・出発地・目的地ごとにキャッシュする。
- 複数マスの短縮経路では、通常の復路と異なる道を引き返す場合に備え、派遣時の `stats.retrace` に往路を逆走する時間配分を保存する。途中撤退時は往路で進んだ区間数と端数から逆向きの位置を計算し、`turn_offsets, turn_from` を本人の地図に渡す。戦闘参加者には経路・撤退用の計算データを公開しない。
- `useExpeditions` はサーバー時刻と到着予定から現地待機に切り替える。到着だけでは追加通信を行わない。`mapCharacters` と `worldModelLayer` が歩行と現地の配置、`bossPins` が本人の到着数、`FairyDock` が各妖精の状態と残り時間を表示する。戦闘参加の判定は引き続き `Battle` が行う。

- [地図と討伐API](API.md#bosses) は `BossController` が返す。[bossPins.ts](../web/resources/js/pages/world/map/bossPins.ts) は `preview` が真なら[魔獣マーク](../web/public/assets/images/map-markers/boss-preview.png)を濃いグレーで表示する。開催中はズーム11未満で同じマークを赤くし、11以上で本体とHPゲージを描く。広域では3Dモデルの新規読み込みと待機描画を止める。ズーム変更で開催状態や詳細の参照先は変えない。WebGL描画を利用できない場合は近距離でボス名を表示する。
- [bossModels.ts](../web/resources/js/pages/world/map/bossModels.ts) は表示範囲で出現中の種類に限り、[ボス素材](../web/public/assets/images/bosses)から妖怪名のGLBを読み込む。[対応表](../web/resources/boss-assets.json)を [bossAssets.ts](../web/resources/js/pages/world/bossAssets.ts) と [BossSettingsController](../web/app/Http/Controllers/Settings/BossSettingsController.php) で共有し、同じ開催コードから地図用のGLBと討伐詳細・履歴・管理画面用のWebPを選ぶ。[worldModelLayer.ts](../web/resources/js/pages/world/map/worldModelLayer.ts) で精霊樹とボスを同じ3Dシーンに描き、奥行きで重なりを決める。HP・到着数・タップ範囲は待機姿勢の輪郭を画面に投影して配置し、威嚇中も固定する。同種の個体は形状と材質を共有し、威嚇は選択した個体だけで再生する。
- [modelView.ts](../web/resources/js/pages/world/map/modelView.ts) は妖精・村人・ボスの立ち姿の傾きを共有する。待機中の妖精、所属村のユーザー、ボスの正面は精霊樹と同じ地図上の方角（初期表示で左下）に固定し、移動中の妖精は進行方向を向く。ボスの配置はH3中心を基準に、胴体の軸（X=0）と接地位置から求める。単体では地図の傾きに合わせて胴体を中央に寄せ、討伐隊がいるときは足元を中央に置く。
- ボスのGLBは1,000,000バイト以下で、シーンの `extras.width`、待機の `Idle` と威嚇の `Threat` を含む。固定脚は `Root` 直下のメッシュ、可動腕のみの個体は全体の底面を接地の基準にする。差し替え時は `node --test tests/bossModels.test.mjs` で4体の位置・向き・動きを確認する。
- [BossBoard.tsx](../web/resources/js/pages/world/components/bosses/BossBoard.tsx) の `Guide` は予告中から[ドロップ表](WORLD_BOSSES.md#drop-guide)を表示する。等級は `rules.loot` の `rarity` から取り、当選率は `rules.rates` から別に読む。[boss.css](../web/resources/js/pages/world/components/bosses/boss.css) は表の親要素の幅が490px以下で宝石を素材名の下に移す。
- `BossSettingsController` は管理者専用の開催一覧と追加モーダルを返す。`resources/views/settings/bosses.blade.php` は一覧だけを読み、地図の中心・素材・ボス別テンプレートはモーダルを開いたときに取得する。`boss_templates` はボスコードと設定名の組を一意にし、編集できる値だけを保存する。
- ボスの出現予約と村独自ドロップは、地図を開いたときだけ[マス選択の共通処理](../web/resources/js/settings/cellMap.ts)を読み込む。ワールドの `registeredHexLayer.ts` を共有し、表示範囲の登録済みH3マスを地形色で描く。閉じたときは通信と地図を破棄する。検索とマスの選択だけで村データや予約は更新されない。
- `BossSetup` は予約とテンプレートで2表の品目IDと3列の割合を検証する。テンプレートには順序付きの `drop_ids` と `rates` を保存し、旧テンプレートでは標準の品目IDを補う。登録時に村の行をロックして期間の重なりを再検証し、`Catalog` のボス名とアイテムマスタの品目情報を使って新しい `boss_events.rules` を確定する。テンプレートに戦闘処理は走らない。
- [妖怪への移行](../web/database/migrations/2026_12_20_070000_rename_yokai_bosses.php)では、コードと旧標準名が一致した場合だけ `items.name`、`boss_events.rules` のボス名と `loot` の品名、`boss_payouts.rewards` の品名を更新する。`items.description` は独立に旧標準文と照合する。既存の品目IDと数量、戦闘結果、テンプレート名、配信済みの通知とチャット本文は変更しない。
- [Dispatch](../web/app/Services/Bosses/Dispatch.php) は開催と本人をロックした後に初回派遣の地形補正を決定し、報酬と共通の率で1撃を計算する。派遣前の予測は [bossHit](../web/resources/js/pages/world/components/bosses/bossProgress.ts) を使う。現地待機の予測と `Battle` は `stats.hit` を使い、補正の二重適用を防ぐ。
- `RewardRates` は参加列の長さで開催時点の `loot` を2表に分け、複製・詳細表示・精算で同じ境界を使う。地形ボーナスを列ごとに適用し、抽選には整数の重み、ガイドには百分率を渡す。既存の開催も同じ形式で読み取れる。
- `app/Services/Bosses` の `Dispatch` が移動・持参品・現地操作、`Battle` が定時戦闘、`Settlement` が帰着と報酬、`FairyHealth` が経過時間によるHP回復を担当する。`characters.boss_sortie_id` は帰着処理完了まで保持し、収穫や駐屯地移動との重複を防ぐ。
- [再開手順と負荷検証](WORLD_BOSSES.md#operations)を参照。`routes/console.php` の定期実行が必要。専用チャットの発言は `boss_messages`、獲得品のお知らせは本人の通知に入る。

<a id="chat"></a>

## 4. チャット機能の構造

| ファイル | 役割 |
|---|---|
| `app/Enums/ChatMessageType.php` | ワールドチャットの5区分を定義。通常 1、村 2、全体 3、個人 4、交流 9。旧区分5〜8を再利用せず、討伐は別管理 |
| `app/Models/ChatMessage.php` | チャット履歴モデル、soft delete、公開除外属性 |
| `app/Models/ChatBan.php` | ユーザー単位の茶禁モデル、期限内の判定 |
| `app/Http/Requests/Api/StoreChatMessageRequest.php` | 送信種別と本文、宛先フィールドを検証 |
| `app/Http/Middleware/EnsureChatAllowed.php` | 連投判定前に茶禁の残り時間を通知。保存時にも管理操作と同じ送信者行をロックして再確認する |
| `app/Http/Controllers/Api/ChatController.php` | 履歴取得、公開IDの宛先確認、所属村・交流広場・DM相手の再確認、保存と配信 |
| `app/Http/Controllers/Api/ChatRoomController.php`・`app/Services/ChatRoomState.php` | 本人が参加できる広場・討伐の一覧、横断表示用の討伐履歴、部屋別の既読位置、アカウント別の表示設定 |
| `app/Events/ChatRoomsChanged.php` | 所属・駐屯・表示設定が変わった本人の各端末に部屋一覧の再取得を促す |
| `app/Services/ChatReactions.php`・`app/Events/ChatReactionChanged.php` | 発言の閲覧権限を再確認し、リアクションの集計・更新と変更通知を行う |
| `app/Services/PlazaChat.php` | 所属村と駐屯中の妖精の村を中心IDに集約。履歴・通報・保存・配信時の資格を判定 |
| `app/Services/Bosses/BossChat.php`・`app/Events/BossChatMessage.php` | 討伐の参加記録・集計・終了時刻から履歴と配信の対象を判定。保存確定後に本人チャンネルへ配信 |
| `app/Services/ChatMutes.php` | ワールド・討伐チャットの取得件数や既読処理の前に、閲覧者がミュートした発言者を除外。DMメールの予約と送信時にも確認 |
| `app/Http/Controllers/Api/UserModerationController.php` | 本人のミュート一覧、登録と解除、通報受付。[交流API](API.md#social) |
| `app/Services/ReportEvidence.php` | 発言者と閲覧資格を照合。村は現在の所属、通常は送信時の閲覧者、DMは受信者、討伐は開催ごとの参加記録と入室可能時間を確認 |
| `app/Events/ChatMessage.php` | Reverb向けブロードキャストイベント、イベント名 `chat-message` |
| `routes/channels.php` | 通常・村・個人・交流・討伐の共通配信先 `chat.user.{userId}` は本人だけが購読可能 |
| `resources/js/pages/world/components/panels/ChatPanel.tsx` | 6タブの履歴・フィルター・リアルタイム受信・送信UI |
| `resources/js/pages/world/components/panels/ChatRooms.tsx`・`chatRoomState.ts` | 部屋選択・絞り込み・表示対象と送信先の対応。公開は全体と近く（通常）に分ける |
| `resources/js/pages/world/components/panels/useChatDirectory.ts` | 駐屯・遠征の変化と復帰時に一覧を更新。閉室タイマーはサーバー時刻との差を使う |
| `resources/js/pages/world/components/bosses/BossChat.tsx` | 選択した討伐の履歴を開室・復帰時と「前の発言」で60件ずつ取得。送信結果と配信を発言IDで統合 |
| `resources/js/pages/world/components/panels/useChatPreferences.ts`・`useReadDirectMessages.ts` | サーバーの表示設定と既読位置を参照。個人の受信行と村・交流・討伐の最終表示位置を別のAPIに送る |
| `resources/js/pages/world/components/panels/MentionPicker.tsx`・`ChatReactions.tsx` | 村人一覧から宛名を選ぶ。表示中の発言に対するリアクションをまとめて照会する |
| `resources/js/pages/world/components/panels/ChatHud.tsx` | PCは左下で会話を表示し、「開く」で拡大、「戻す」で最新の発言へ戻る。右上の「？」と `/help` は共通のヘルプを別窓に表示し、会話には追加しない。「−」で最新1件、「×」で吹き出しだけに縮小する。個人の本文は「すべて」と縮小時に伏せ、相手を開いて受信行が見えたときだけ既読にする |
| `resources/js/pages/world/components/panels/chatMessages.ts` | 送受信と討伐の発言を日時順に統合。討伐の発言IDは画面内でのみ負数にし、通報には元のIDを使う。通知・操作案内は除外。発言の種類と個人の送受信は展開時と同じ色にし、種別はツールチップと読み上げに残す |
| `resources/js/pages/world/components/panels/BottomPanel.tsx` | PCは地図操作中もチャットを残し、村詳細の高さを調整する。幅767px以下または高さ500px以下では初期表示を最新1件にし、地図操作で縮小。妖精の操作・バッグとチャットを切り替える。縮小しても受信・下書き・表示フィルターは維持する |
| `resources/js/pages/world/components/panels/FairyDock.tsx` | 右下の顔を横送りし、移動・遠征・討伐に応じて状態と操作を切り替える。重量・経験値は初期データ、収穫バッグは本人用の詳細から読む |
| `resources/js/pages/world/components/panels/TopPanel.tsx` | 所属村・照準・ショップ・通知などを配置。幅が狭いときもショップは上部に残し、持ち物・遠征手帳・ガイドを右上メニューに移す |
| `resources/js/bootstrap.ts` | AxiosとLaravel Echoの初期化 |

### 妖精のサムネイル

[画像の設定API](API.md) は所有者と確定済みの妖精を確認し、既存の `characters.avatar` に再エンコード後の画像の保存名を記録する。プロフィール画像とは別の保存先を使い、所有者の初期データと妖精詳細には `avatar_url` を返す。`FairyAvatar.tsx` は未設定・読込失敗時に `public/assets/images/characters/` の `avatar-hunter.png` または `avatar-gatherer.png` に戻す。チャットの発言者にはユーザーの画像を使う。

### ワールドの通知とフォロー

`user_follows` は送信側と受信側の組み合わせを一意にし、解除時に論理削除する。`PUT /api/world/users/{user}/follow` は初回だけ相手の通知を作成する。`DELETE` は解除、再度の `PUT` は既存行の復元となる。

[通知の種別](../web/app/Models/Notification.php)は100が歓迎、200がフォロー、300が妖精の帰着、400が村名、500が運営告知、600が村のレベル、700が討伐。歓迎はアカウント作成時に記録する。他の6種類は `Notification::publish` が保存し、取引の確定後に [WorldNotificationCreated](../web/app/Events/WorldNotificationCreated.php) が受信者専用の `notifications.user.{id}` に配信する。ブラウザ通知・メールの対象は種類ごとに異なる。

`WorldSocialProvider` が表示中に受け取った新着だけを `ChatPanel` に渡す。ベルの履歴と未読は `/api/world/notifications`・`/unread`・`/read` で本人の行だけを扱う。チャットへの一時表示は `chat_messages` の行を作らない。[通知の画面仕様](VILLAGE_PROGRESSION.md#follow-notifications)

「全て既読にする」は `PUT /api/world/notifications/read-all` を呼び、未表示のページも含めて本人の未読通知に既読日時を付ける。遠征手帳の収穫結果には、明細を開いた時点で別途既読を記録する。

### ミュート・通報の保存と配信

- プロフィールが対象、または理由が「不適切な名前・画像・自己紹介」のとき、管理画面の詳細で対象者の現在の画像と自己紹介を確認できる。通報時のコピーは残さず、退会後には表示しない。

[追加マイグレーション](../web/database/migrations/2026_12_18_010000_create_user_moderation_tables.php)で次の2表を作成する。

- `user_mutes` は `(user_id, muted_user_id)` を主キーにした片方向の設定。解除時にその組だけ削除する。村・通常・個人は配信時にも発言者をミュート中の受信者を除く。全体は公開チャンネルのため、受信側でミュート対象の表示を抑える。
- [ミュート状態](../web/resources/js/pages/world/components/social/userModeration.ts)は村民手帳・設定・ワールドチャット・討伐チャットで共有する。別タブには変更の合図だけを送り、一覧を再取得する。アカウントを切り替えた後に古い通信が完了しても前の一覧を表示しない。
- `user_reports` は通報者・対象者、理由・補足、対象種別、対応状況・管理メモ・確認日時を記録する。発言IDは送信者と閲覧資格の照合にのみ使い、新規通報の `message_id` と `evidence` はNULLにする。既存の通報記録は維持する。ユーザーを物理削除すると関係するミュートは消え、通報の該当ユーザーIDはNULLになる。

### チャットの配信と履歴

入力・応答は[チャットAPI](API.md#chat)を参照。

- DMの宛先を `users.text_id` で検索し、送信時に公開IDと確認済みのユーザーIDが同じ相手を指すことを再確認する。宛先は `chat_messages.recipient_user_id` に保存する。妖精の有無は判定に使わない。
- `ChatPanel` は公開の `chat.global` と、ログイン中は本人の `chat.user.{userId}` を購読する。DMは送受信者、村は所属する住民、通常は送信時の閲覧者が個人チャンネルで受け取る。旧「滞在村」（種別1で `target_id` あり）と廃止区分の発言は配信しない。
- 村チャットは保存時に送信者をロックし、画面から渡された `village_id` と現在の所属を照合する。不一致なら409で拒否し、一致すれば所属村を `target_id` に保存する。配信対象は保存時とキュー実行時に両方とも在籍する村民。ミュートも再確認し、画面でも[村発言の所属を照合](CONSISTENCY_REVIEW.md#village-chat)する。
- 村の宛名は `chat_messages.mention_user_id` と `mention_name` に記録する。送信時に同じ村の別の村人であることを確認し、その時の名前を保存する。個人用の `recipient_user_id` やメール予約は使わない。
- 交流は `chat_messages.type=9`、`target_id` は村の中心ID。村民のほか、中心または周囲に駐屯中の妖精の所有者を対象に、保存時とキュー配信時の両方で資格を確認する。廃村・テスト村の初期化では村民専用の発言とともに広場の発言も削除する。
- 討伐は `boss_messages` のまま、参加者の個人チャンネルに `.boss-chat-message` を送る。所属や駐屯で対象を決める出現案内とは独立。討伐詳細から `world:open-boss-chat` に開催IDを渡してメインの該当室を開く。
- [履歴取得](../web/app/Http/Controllers/Api/ChatController.php)は全体、現在の所属村、参加可能な交流広場、本人が送受信したDM、送信時に閲覧対象だった通常の発言から、`filter` に該当する最新50件をID昇順で返す。ミュート中の相手の発言は件数を絞る前に除外する。ゲストは全体のみ。`unread_direct_ids` は表示タブを問わず、個人の最新50件のうち本人宛の未読DMを示す。
- [ChatPanel](../web/resources/js/pages/world/components/panels/ChatPanel.tsx) はタブを切り替えるたびに前の履歴リクエストを中止する。リアルタイム購読は維持し、取得中に届いた発言と履歴をIDで重複排除する。案内・通知は50件に数えない。
- [履歴・送信結果・配信の共通項目](../web/app/Models/ChatMessage.php)は現在の公開IDを優先し、取得できないときは保存時の控えを使う。全体では発言者の画像URLを返さない。名前から村民手帳を開き、返信アイコンで個人チャットに切り替える。送信済みDMには受信者名、受信DMには送信者名を表示する。自分が送ったDMは相手の発言として通報できない。
- 未所属のユーザーは村チャットを利用できない。通常・個人・全体の送信APIは所属村を条件にしないが、[ワールドの村選択中](../web/resources/js/pages/world/Index.tsx)はチャット欄自体を表示しない。

#### 端末間の同期と未読

- 入村・移籍、妖精の駐屯地移動、収穫・討伐の出発と帰着、開村・廃村、表示設定の変更が確定すると、[ChatRoomsChanged](../web/app/Events/ChatRoomsChanged.php) が本人に `.chat-rooms-changed` を送る。通知に本文や部屋情報は含めない。各端末は[参加先](API.md#chat-rooms)を再取得し、資格がなくなった広場を外す。所属が変わった端末は初期データも更新する。
- 討伐の新着には個人チャンネルを使い、5秒ごとの履歴取得を廃止した。チャット展開中は通常60秒ごとに本文を含めず一覧を照会し、戦闘予定時刻付近は間隔を短縮する。`ChatRooms.tsx` はサーバー時刻と次回戦闘時刻の差を使い、表示中の部屋の残り時間だけを毎秒更新する。
- 「すべて」と縮小表示から除く部屋は `chat_display_preferences.hidden` にユーザーごとに保存。初期設定は公開の2部屋を除外する。旧ブラウザに設定があればサーバー未登録時に限り取り込む。通常は1部屋ずつ更新し、別端末で変更したほかの部屋を上書きしない。下書きは画面内だけで部屋ごとに保持する。
- 村・交流・討伐では、本人と部屋の組ごとに `chat_room_reads.message_id` を保存する。`ChatRoomState` は閲覧可能な他者の発言IDかを確認し、ロック下で既読位置を前にだけ進める。最新の発言IDは広場・討伐ごとに一括集計する。個人は従来の受信行ごとの既読を使う。[表示設定・既読・宛名のマイグレーション](../web/database/migrations/2026_12_27_120000_add_chat_room_state.php)
- `ChatHud.tsx` で `visualViewport` と地図の表示領域を照合し、キーボードが地図に重なる分だけ入力欄を上げる。既読判定では画面のフォーカスと行の表示範囲を確認し、別のダイアログ等に隠れた行を除く。

#### リアクション

[通常の発言と討伐の専用テーブル](../web/database/migrations/2026_12_27_120300_create_chat_reactions.php)はそれぞれ `message_id,user_id` を主キーにする。保存時に茶禁・対象発言への閲覧権限を確認する。更新後は `.chat-reaction-changed` で発言元とIDだけを送り、画面で該当する行の[集計](API.md#chat-reactions)を再取得する。本人のミュートに応じて集計し、反応した人の一覧は返さない。

配信範囲は[同期テスト](../web/tests/Feature/ChatRoomSyncTest.php)、既読・表示設定と討伐の閉室は[開催別テスト](../web/tests/Feature/WorldBossTest.php)、移籍時の誤送信とメンションは[村の発言テスト](../web/tests/Feature/ChatDisplayNameTest.php)、反応は[リアクションのテスト](../web/tests/Feature/ChatReactionTest.php)を参照。画面の判定は `node --test tests/chatComposer.test.mjs tests/chatRooms.test.mjs tests/chatReactions.test.mjs tests/chatHudMetrics.test.mjs` で確認できる。

2026-12-27にEdgeでチャット部品単体を確認した。API・配信を模擬し、PC幅とスマホ縦横幅で既読、呼びかけ、反応の追加と解除、別端末の設定変更、移籍・広場退出時の表示、討伐の切替と閉室、再接続時の重複排除を確認した。キーボードは可視領域を縮めて再現した。実際のAPIとReverbを使う複数端末での検証と実機操作は[リリース前の確認事項](ROADMAP.md)に残す。

<a id="normal-chat"></a>
#### 通常（GPS半径5マス）

- [測位処理](../web/resources/js/pages/world/components/panels/useChatLocation.ts)はチャットを開き、「公開」の「近く（通常）」を開いたときにだけ動く。「すべて」の閲覧だけでは測位しない。端末の許可が必要で、緯度・経度はブラウザで解像度8のH3セルへ変換する。45秒ごとと送信直前に測位し、最大30秒前までの測位結果を再利用する。拒否・失敗時には下書きを維持する。
- [NormalChat](../web/app/Services/NormalChat.php) は有効なセルかを検証し、[h3-js の gridDisk](../web/resources/js/support/normal-chat-cells.mjs) で中心から5マス先までを求める。セルごとの計算結果を1日共有する。`chat_locations` にアカウントごとの直近1マスを登録し、画面の非表示・チャット縮小・GPS停止時には解除する。最後の登録から75秒で無効となり、残った行は毎分削除する。
- 送信者の有効な登録を照合し、範囲内で参加中のユーザーと送信者のIDを `chat_normal_readers` に本文と同じトランザクションで保存する。リアルタイム配信・履歴・通報でこの対象を共用する。所属村、妖精の位置、村登録の有無は判定に使わない。位置情報は発言や配信内容に残さない。端末が申告したマスは実際の所在地を保証しないため、報酬などの位置判定に流用しない。

<a id="database"></a>
## 5. DBと整合性

[格納済みのDDL](../web/database/schema/current_schema.sql) は2026-12-20の確認時点で81テーブル。[村の領域](../web/database/migrations/2026_12_19_030000_add_village_territories.php)の中心・村長・開村日時と周囲への編入可否、[通常チャット](../web/database/migrations/2026_12_19_031000_create_normal_chat_tables.php)の位置・閲覧対象、[テストユーザー区分](../web/database/migrations/2026_12_20_010000_mark_test_users.php)と一覧用索引を含む。これは保存された構造で、個々の接続先の移行状況や既存データの変換結果は別途確認する。

`villages.is_developable` の列コメントには「実効値が真なら精霊樹を表示する」と残る。現在は[開村済みの中心](#所属駐屯の確定時に確認する条件)であることも必要。管理画面の中心可否、初回地図の `can_found`、通常地図の `is_developable` の使い分けは[地図API](API.md#map)を参照。

| 一貫性を守る単位 | 記録と制約 |
| --- | --- |
| ユーザーと妖精 | `users.village_id` は所属村、`characters.village_id` は駐屯地。妖精は所有者と枠で一意。公開IDは `users.text_id`。退会時は論理削除し、現役の確認済みメールの重複を `active_email` の一意制約で防ぐ。 |
| 遠征と経験値 | `harvest_expeditions` は進行時刻、`harvest_expedition_members` は妖精別の受付番号・持ち込み・報酬・帰着を保持。`character_exp_awards` は妖精・付与元・付与元IDで一意。 |
| 討伐 | `boss_events` が開催の条件と残HPを保持。`boss_rounds` は開催と定刻、`boss_sorties` は派遣の受付番号、`boss_payouts` は開催とユーザーで一意。 |
| 倉庫・装備 | `user_items` と `character_items` は所有者と品目で一意。装備の現物は `equipment_instances`、装着中の部位は `character_equipment`。[持ち物の保存先](INVENTORY.md) |
| 現地収穫と熟練度 | `gps_harvest_states` はユーザー単位で直近の明細とマスごとの収穫期限を保持。狩場の記録は `user_hunting_masteries` と `village_hunting_masteries`、所属村への貢献は `village_mastery_contributions`。 |
| 奉納 | `spirit_tree_events` のユーザーと受付番号で再送を識別。好み・必要数・累計の進捗は `spirit_tree_preferences`、`spirit_tree_requirements`、`spirit_tree_progress` に分ける。 |
| ログイン報酬とショップ | `login_bonus_claims` は本人とログイン日、`shop_orders` は本人と受付番号、`shop_coin_entries` は注文で一意。 |
| 交流 | `chat_messages` に本人・宛先の内部IDと公開IDの控えを保存。通常の一時位置は `chat_locations`、閲覧者は `chat_normal_readers`。討伐発言は `boss_messages`。ミュート、通報、禁止、通知は `user_mutes`、`user_reports`、`chat_bans`、`notifications`。 |

### 定義の確認と更新

1. 接続先と `php artisan migrate:status` を確認する。未適用分は[差分マイグレーション](../web/database/migrations)と照合する。既存DBへDDLを流し込まない。
2. `php artisan schema:export --check` は現在の接続のDDLとファイルを文字列で照合する。同じDB製品・バージョンで比較すること。一致なら終了コード0。ファイルなし・不一致・取得失敗は失敗し、ファイルを変更しない。
3. 意図した変更を適用した環境で `php artisan schema:export` を実行し、テーブル・列・外部キー・索引・コメントの差分を確認する。MySQL系ではデータ量で変わるテーブルの採番値だけを除く。列の自動採番属性は保持する。

- テスト用SQLite接続ではテーブルと明示的なインデックスのDDLを取得する。SQLiteにMySQL形式のカラムコメント・テーブルコメントはない。
- 出力対象はテーブル構造で、レコード（migration履歴を含む）、ビュー、トリガー、ストアドルーチンは含まない。コマンドが接続先で行うのは定義の読み取りだけ。
- 定義取得と一時ファイルへの書き込みが完了した時点で既存のSQLを置き換える。エラー時は失敗の終了コードを返し、前回のファイルを保持する。

### DB製品による違い

以前の検証では空のMariaDB 11に当時の全マイグレーションを適用し、開発DBとテーブル名・列名・索引・外部キーの定義が対応した。追加移行後の一致は再確認する。JSON型や照合順序、既定値のDDL表記は異なる。村独自品を図鑑に登録する4つのトリガーは[遠征用](../web/database/migrations/2026_12_08_010000_register_village_collectibles.php)と[現地収穫用](../web/database/migrations/2026_12_16_110000_create_village_gps_drops.php)の移行で作成する。

開発用MySQL 5.7では、MariaDB側に存在する次の9件の `CHECK` 制約が効かない。管理画面からの更新では下記の検証を通す。直接SQLで補正する場合は同じ条件を別途確認する。

- [装備定義](../web/app/Models/EquipmentDefinition.php)で、武器枠のときだけ武器種を必須とする。
- 遠征と現地収穫の両方で、村独自品の当選率、枠の種類、配置数と残数、抽選の重みを[入力検証](../web/app/Http/Controllers/Settings/VillageDropController.php)と[保存処理](../web/app/Services/VillageDropSettings.php)で確認する。

<a id="schedule"></a>
## 6. 定期処理

[スケジュール定義](../web/routes/console.php) を基準にする。画面を閉じた後も進行するため、対象環境でスケジューラの稼働を確認する。

| 周期 | 処理 | 対象 |
| --- | --- | --- |
| 毎秒 | `characters:arrive` | [駐屯地への到着](../web/app/Services/CharacterArrivals.php)と所属村での荷下ろし |
| 毎秒 | `harvest:advance` | [遠征時計](../web/app/Services/ExpeditionClock.php)による出発、収穫、帰着の確定 |
| 10秒 | `world:bosses` | 期限が来た回・帰着・未精算の処理。対象があるときだけ別プロセスで実行。[停止時の再開手順](WORLD_BOSSES.md#operations) |
| 30秒 | `world:boss-appearances` | 出現後120秒未満の開催を確認。地域を絞った[チャットの一時案内](#ワールドボスの進行)をキューへ送る |
| 毎分 | `villages:disband-due` | 廃村期限を迎えた村の進行・募集文を消去し、土地を解放 |
| 毎分 | `gifts:publish` | 予約・定期配布の確認 |
| 毎分 | `shop:expire-coins` | 期限を過ぎたコインの整理 |
| 毎分 | `chat:expire-locations` | 期限を過ぎた通常チャットの位置情報を削除 |
| 毎分 | `terrain:publish --pending` | 変更予約がある場合に[地形データ](TERRAIN_DATA.md)を更新 |
| 毎週金曜 04:30（日本時間） | `terrain:publish` | 直接更新された地形も含めて照合 |
| 毎分 | `world:send-notification-emails` | 配信予定・未読・受信設定を再確認してメール送信。同時実行を抑止 |
| 毎日 | `telescope:prune --hours=24` | 監視記録の整理 |

戦闘HPの自然回復は [FairyHealth](../web/app/Services/Bosses/FairyHealth.php) が経過分から計算する。全妖精を毎分更新する処理はない。

## 7. 管理と開発

### 管理用の設定画面

[設定トップ](../web/resources/views/settings/index.blade.php)（`/settings`）は「ユーザー管理」「通報・チャット」「イベント・報酬」「村・精霊樹」「収穫・アイテム」「ショップ」の6つに分けている。見出しで個別に開閉でき、右上のボタンで一括開閉できる。初期表示はPCで3列、タブレット幅で2列。40rem未満は1列で「ユーザー管理」だけを開く。分類は操作を探すためのもので、認証と権限は[管理ルート](../web/routes/settings.php)で共通に扱う。

[/settings/users のユーザー管理](../web/app/Http/Controllers/Settings/UserController.php)は退会済みを除き、名前・公開ID・内部IDで検索し、一般／テストを絞り込む。一覧は30件ずつで、所属村と妖精数を表示する。テスト登録は `users.is_test_user` を真にし、メールアドレスの有無で一般ユーザーと区別しない。

管理者は一覧から一般・テストのどちらにも[代理ログイン](../web/app/Services/ManagedLogin.php)できる。操作は対象ユーザーとして記録され、閲覧専用ではない。開始・切替・終了時にゲームのセッションを入れ替え、他端末のログイン状態は維持する。[期限の照合](../web/app/Http/Middleware/CheckManagedLogin.php)はWeb・APIの両方に適用し、開始から30分で終了する。通信による延長はしない。代理ログイン中の退会とSNSログインは拒否する。

- [作成画面](../web/resources/views/settings/users/create.blade.php)は `/settings/users/create`。名前と[公開ID](../web/app/Rules/PublicUserId.php)を `POST /settings/users` に送る。公開IDの候補は編集可。[通常の初期通知](../web/app/Services/AccountIdentity.php)を作成し、未所属で妖精を持たない状態から始める。メール・SNSは紐付けない。
- [一覧](../web/resources/views/settings/users/index.blade.php)の「ログイン」は `POST /settings/users/{user}/login`。ゲーム側でプロフィール未設定なら初回設定、それ以外はワールドへ進む。「終了して一覧へ」は `POST /settings/users/leave`。ゲーム内のログアウトも一覧へ戻る。切替前のゲームユーザーには自動で戻らない。
- 作成・代理ログイン開始・終了を `settings.user.created`・`settings.user.login`・`settings.user.logout` としてアプリログに記録する。記録する管理者名はBasic認証のユーザー名で、認証情報を共有する担当者同士の区別はできない。ブラウザを閉じたままセッションが消滅した場合は終了リクエストがないため、開始ログの期限を参照する。[権限とセッションのテスト](../web/tests/Feature/ManagedUserTest.php)

設定トップから `/settings/spirit-tree-sizes` を開くと、大阪市内のH3セルで精霊樹のサイズを比較できる。ワールドと比較ページは同じ成長表からモデルと寸法を選び、同じ3Dレイヤーで描画する。表示サイズの調整は成長表の `sizes` にあるメートル値を編集する。比較ページ固有の処理は見本の配置と操作で、村データの読み書きは行わない。[共通の成長表](../web/resources/js/pages/world/map/spiritTreeGrowth.ts)・[見本の配置](../web/resources/js/settings/spiritTreeSamples.ts)

`/settings` はゲームSPAから独立したBladeの設定トップ。中心と周囲の設定・登録・削除は `/settings/villages` で行い、従来案の `/settings/map-setting` はそこへ転送する。地図エディターは `setting.hivee-g.com` の `MapSample2.tsx` を移植し、専用のReactエントリーポイントから起動する。

地形の既定値とマスごとの上書きを[管理API](API.md#admin)で管理する。地形全体の周囲可否を変えるときは `PATCH /settings/api/terrains/{terrain}/territory` に新旧の値を送る。マス単位では `PATCH /settings/api/villages/{hex}/developability` に `is_developable` または `is_territory_eligible` を1項目ずつ送る。地形と同じ値を指定した項目はNULLに戻り、以後の地形設定を継承する。 [追加6地形](#fantasy-terrains)では中心・周囲を許可できない。

管理用の一覧は村詳細と同じ `residents` と `stationedCharacters` の有無を `withExists` で一括取得し、`disable_reason` で制限理由を返す。画面では実効値が可から不可になる操作を無効にする。[VillageController](../web/app/Http/Controllers/Api/VillageController.php) は保存時に対象の村行をロックしてから `loadExists` で再判定し、制限に該当すれば409を返す。地形の一括変更では上書きのない既存村を保存前に調べ、1件でも該当したら全件の保存を中止する。 開村済みの中心は中心不可に、周囲は周囲不可に変更できない。地形の既定値変更でも継承中の周囲を保護する。開村済みのマスを含む削除は全件中止する。

`routes/settings.php` に管理画面と管理APIを定義する。管理画面を使う環境の `.env` に `SETTINGS_BASIC_USERNAME` と `SETTINGS_BASIC_PASSWORD` を設定し、HTTPSで開く。設定をキャッシュしている環境ではキャッシュを作り直す。村の読み込みと登録・削除は `/settings/api/villages` を使い、書き込みはBasic認証とCSRFトークンを検証する。

- 設定トップの「チャット禁止の管理」から `/settings/chat-control` を開く。名前・公開ID（`users.text_id`）の部分一致でユーザーを検索し、ID順に50人ずつ表示する。ページを移動しても検索語を保持する。各行で分・時間・日を指定してチャット禁止を設定・変更でき、禁止中は期限と解除ボタンを表示する。
- 各行には期間の単位、数値、管理用の禁止理由、設定ボタンが並ぶ。禁止理由は任意で500文字まで。空欄は `chat_bans.reason` に NULL として保存する。期間変更時は現在の理由をフォームに表示し、変更前の理由は元の禁止履歴に残す。
- 一覧の取得は `GET /settings/chat-control`、設定・変更は `PUT /settings/chat-control/{user}`、解除は `DELETE /settings/chat-control/{user}` を使う。すべてBasic認証の対象で、書き込み時はフォームのCSRFトークンも検証する。期間を変更すると、操作時点から入力した期間で期限を設定する。
- [通報管理](../web/app/Http/Controllers/Settings/UserReportController.php)は `GET /settings/reports` で未対応を初期表示し、対応済み・却下・すべてに切り替えられる。詳細の `GET /settings/reports/{report}` で通報対象・理由・補足を確認し、同じURLへの `PUT` で対応状況と管理メモ（任意、2,000文字以内）を保存する。他の管理者が先に更新した内容は上書きしない。チャット禁止・解除は `/settings/chat-control?user_id=対象者の内部ID` から別途行う。

- 茶禁は既存の `chat_bans` を使う。設定・変更時は有効な旧記録に終了日時を入れて新しい1件を登録し、解除時は有効な全記録に終了日時を入れる。Basic認証の管理者にはゲームアカウントIDがないため `moderator_user_id` はNULLになる。

- 「アイテムマスタ管理」から `/settings/items` を開く。全品目をID順に表示し、カテゴリと表示件数（既定50件、100件、500件）で絞り込める。収穫物には収穫できる地形名を併記し、全カテゴリでグレード名を色分けする。販売品のコイン単価は各行から更新できる。[価格設定と購入時の扱い](SHOP.md#販売商品)
- 「通算ログインボーナス」から [管理画面](../web/resources/views/settings/login-bonuses.blade.php)（`/settings/login-bonuses`）を開く。[管理処理](../web/app/Http/Controllers/Settings/LoginBonusController.php)は `login_bonus_days.select_count` と `login_bonus_rewards` の候補・数量を同時に保存する。両表の `streak_day` は通算日数の設定キーで、0 は既定設定。
  - [報酬の選択モーダル](../web/resources/views/settings/login-bonuses/picker.blade.php)は、画面表示時に全品目とカテゴリ別の関連データ（消費効果、装備効果、収穫地）を一括取得する。検索・詳細表示・候補の入れ替えはブラウザ内で完結し、保存時は品目ID・数量・選択数を従来の更新処理で検証する。
- 「村独自ドロップ」の[村別の配置画面](../web/resources/views/settings/village-drops.blade.php)は一覧と[地図](../web/resources/js/settings/villageDrops.ts)の両方から開ける。管理認証下で `GET /settings/village-drops?q=...&hex=...&source=fairy|gps` と `PUT /settings/village-drops/{hex}/{source}` を使う。[保存処理](../web/app/Services/VillageDropSettings.php)は村をロックし、方式別にスナップショットを照合して残数の巻き戻りを防ぐ。抽選率は方式ごとのテーブルで村IDを主キーに登録・更新する。[抽選処理](../web/app/Services/VillageSpecialDrops.php)も同じ順序で設定、明細をロックする。
- [トップとワールドの受取画面](../web/resources/js/pages/world/components/LoginBonus.tsx)は[照会と確定のAPI](API.md#login-bonus)を使う。[ログイン報酬処理](../web/app/Services/LoginBonus.php)はユーザー行をロックし、`login_bonus_visits` で日本時間の日付と通算日数をユーザーごとに一意に記録する。OKで確定したときだけ倉庫・図鑑・`login_bonus_claims` の明細を同じトランザクションで更新する。
  - [受け取り箱](../web/resources/js/pages/world/components/LoginBonusBox.tsx)と管理画面は[効果の説明](../web/app/Services/LoginBonusEffects.php)を共用する。プレイヤーの照会ではロック解放後に当日の未受取候補だけを一括取得し、選択時の追加通信を省く。説明は `offer_token` と受取履歴に含めない。
- [移行処理](../web/database/migrations/2026_12_15_100000_add_login_bonus_choices.php)は旧受取日を日付順に数え直す。旧明細の `streak_day` は当時の連続日数のまま残し、新規分には通算日数を記録する。履歴の結合キーはユーザーIDと日付。[配布条件と管理方法](VILLAGE_PROGRESSION.md#daily-login-bonus)
- 「地形別の収穫時間」（`/settings/terrain-harvest`）で地形ごとの遠征滞在秒数を変更する。受付済みの遠征は予約時の秒数で進行する。[遠征の状態と確定タイミング](HARVEST_EXPEDITIONS.md#遠征の状態と確定タイミング)
- 「地形別ドロップ一覧」（`/settings/terrain-drops`）は[管理用の読み取り処理](../web/app/Http/Controllers/Settings/TerrainHarvestController.php)で全地形の7枠をまとめて取得する。ボス報酬・村独自枠は含めない。[一覧](../web/resources/views/settings/terrain-drops.blade.php)で系統・レア度・画像の有無などを絞り込み、品目を押して差し替え案を記録できる。[メモ](../web/resources/js/settings/terrainDrops.ts)はブラウザ内にだけ保存し、対象の地形・枠・品目が変わったら旧案を表示しない。候補をすべて反映した場合の品名を非表示の地形も含めて照合し、「状態」の「品名の重複」で該当枠を絞り込める。「候補一覧・コピー」は絞り込みに関係なく候補をまとめる。ゲームの設定を変更する処理はない。

<a id="verification"></a>
### 検証と共有

- PHPは [phpunit.xml](../web/phpunit.xml) と有効な接続先を確認し、テスト専用のSQLiteメモリDBで `php artisan test` を実行する。最後の便乗枠と注文の競合試験は、空の専用MariaDBにそれぞれ `EXPEDITION_TEST_SOCKET`、`SHOP_TEST_SOCKET` を指定して対象メソッドだけを実行する。
- `php artisan test --filter=ApiReferenceTest` は [API一覧](API.md) のメソッド・パスとルートの過不足、重複を照合する。認可・JSON・エラーは機能別テストを参照。
- Node 24で `npm test` を実行し、`npm run build` でViteのバンドルを確認する。ブラウザ操作・実機確認の残作業は[ロードマップ](ROADMAP.md)に分ける。
- `php artisan project:dump` は [収録対象](../web/app/Console/Commands/ProjectDump.php) を限定して `storage/` に共有用ZIPを作る。ソース、テスト、ロックファイル、資料、静的素材、DDLと指定した初期マスタを含む。環境ファイル、SQLite本体、アップロード、キャッシュ、ビルド成果物、シンボリックリンクは除外する。共有前に内容を確認する。
