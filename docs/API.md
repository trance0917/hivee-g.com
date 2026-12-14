# Hivee API リファレンス

2026-12-13 時点の実装。ゲーム用 `/api` 62件と管理用 `/settings/api` 3件を、HTTPメソッドとパスの組み合わせで掲載している。見たいURLや応答キーをページ内検索するか、次の表から目的の操作へ進む。

| やりたいこと | 参照先 |
| --- | --- |
| 何を付けて送るか、エラー後に何をするか知る | [通信・認証・エラー](#common) |
| ログイン状態、所属村、所有妖精をまとめて取得する | [初期データ](#initial) |
| 初回登録、名前・サムネイル・通知設定を変更する | [プロフィールと設定](#settings) |
| 地図を描く、村の詳細・住民を調べる | [地図と村の照会](#map) |
| 村に入る、命名する、村旗を変える、移籍する | [村への操作](#membership) |
| 妖精を迎える、バッグを確認する、駐屯地を変える | [妖精・移動](#fairies) |
| 遠征を作る、合流する、結果を既読にする | [収穫遠征](#expeditions) |
| 倉庫・装備・製作・図鑑・ボーナスを扱う | [アイテムと報酬](#inventory) |
| 商品・排出率を見る、購入する、注文を照会する | [ショップ](#shop) |
| チャットを送受信する | [チャット](#chat) |
| 村民手帳、フォロー、お知らせを扱う | [交流とお知らせ](#social) |
| 管理画面で地図データを編集する | [管理用API](#admin) |
| ルートの追加・削除を点検する | [更新方法](#maintenance) |

<a id="common"></a>
## 通信・認証・エラー

**表の読み方**　GETの入力はクエリ、その他は原則JSON本文。パスの `{…}` は実値に置換する。`項目?` は省略可、`項目: 型/null` はキーを送った上で値に `null` を許す。`[]` は配列。入力なしは「なし」。成功は注記がなければ **200 JSON**。応答欄の `{a,b}` はフィールド名の略記で、実際に送受信するJSONはコード例を参照。例は説明用の架空データで、抜粋では一部のキーを省略している。

| 区分 | 条件 |
| --- | --- |
| 公開 | 未ログインでも取得できる。ログイン状態によって結果が変わる場合がある。 |
| 認証 | `auth:sanctum`。初回プロフィール設定前にも使える。 |
| 設定済 | 認証に加えて初回プロフィール設定を完了していること。未完了は409。村への所属や妖精の所有など、操作ごとの条件は別途判定される。 |
| 管理 | 管理画面のBasic認証とWebセッション。[管理用API](#admin)参照。 |

区分の後ろの数字はルートに設定されたスロットルの**毎分の回数**。例として「設定済 30」は `throttle:30,1`。同じ利用者の別ルートとカウンターを共有し得る。数字なしは個別指定なし。叫ぶには追加の制限がある。

### 画面からの呼び方

- SPAは同一サイトのログインセッションを使う。[Axiosの初期化](../resources/js/bootstrap.ts)でCookie送信を有効化している。リクエストには `Accept: application/json` を付ける。JSON本文は `Content-Type: application/json`。画像は `FormData` で送り、区切り文字付きのContent-Typeはブラウザに任せる。
- セッションを使う更新系通信にはCSRF対策が必要。必要なら同一サイトで `GET /sanctum/csrf-cookie` を呼び、Cookieと対応する `X-XSRF-TOKEN` を送る。ログイン済みの同一オリジンのAxiosでは通常自動で付く。SNSログイン・ログアウト・退会は [Webルート](../routes/web.php) であり、この一覧には含めない。
- 村のURL中の `{hex}` は `villages.hex_id`（H3文字列）。Laravelの `{village:hex_id}` を短縮した表記。本文の `village_id` や `origin_id` は数値ID。`{character}` と `{fairy}` は妖精ID、`{user}` はユーザーID、`{id}` は遠征ID。公開ID `text_id` は文字列。
- 日時はオフセットや `Z` を含む文字列として読み、表示時に変換する。日付のみの項目、秒数、村名の版番号は別。締切・参加可否・所持数・価格はサーバーで再判定する。
- `reference` は操作単位のUUID。新しい操作は新しいUUID、通信が途切れた同じ操作は**同じUUIDと同じ内容**を使う。注文なら先に照会する。UUIDを受け取らない送信を無条件に再送しない。GETでも到着期限を過ぎた移動や遠征を確定する場合がある。

ログイン済みのゲーム画面から、選択した村に駐屯中の妖精を確認する例。

```js
const hex = '882e60eaa1fffff';
const { data } = await window.axios.get('/api/villages/' + hex, {
  params: { with_stationed_preview: 1 }
});
console.log(data.name, data.stationed_characters_count, data.stationed_preview);
```

### ステータスとエラー処理

| HTTP | クライアントの扱い |
| --- | --- |
| 200 / 201 | JSONを読む。201はチャット送信成功。 |
| 204 | 成功。本文なし。JSONとしてパースしない。 |
| 401 / 419 | 未認証、またはセッション・CSRFの不一致。ログイン状態とCookieを確認する。 |
| 403 / 404 | 権限不足、対象なし、他人のデータで取得できない場合など。 |
| 409 | 先行操作や状態変化。最新データを取得し直し、必要なら再選択する。村名の競合では `initial_data` が付く。 |
| 422 | 入力違反、対象外の操作など。`errors` があれば項目ごとに表示し、なければ `message` を使う。 |
| 429 | 回数制限。応答の `Retry-After` があればその秒数を待つ。 |
| 503 | ボーナス未設定、模擬決済や管理画面の設定など、対象機能の状態を確認する。 |

入力エラー例（422）

```json
{
  "message": "公開IDを入力してください。",
  "errors": { "text_id": ["公開IDを入力してください。"] }
}
```

状態エラー例（409、主要項目）

```json
{ "message": "先にプロフィールを設定してください。" }
```

[ルート定義](../routes/api.php) · [セッションとJSONエラー](../bootstrap/app.php) · [プロフィール判定](../app/Http/Middleware/RequireProfileSetup.php)

<a id="initial"></a>
## 初期データ

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/initial-data` | 公開 | なし | 以下の **初期データ**。他の表で「初期データ」と書かれた成功応答も同じ構造。 |

未ログイン時

```json
{ "user": null, "pending_character": null, "characters": [] }
```

入村後の例（抜粋）

```json
{
  "user": {
    "id": 42, "name": "若葉", "text_id": "wakaba", "profile_setup_required": false,
    "village_id": 8, "village_naming_pending": false,
    "village": { "id": 8, "hex_id": "882e60eaa1fffff", "display_name": "風の村", "level": 3 }
  },
  "pending_character": null,
  "characters": [{
    "id": 12, "user_id": 42, "slot": 1, "name": "こはる", "specialty": 2,
    "level": 10, "exp_progress_percent": 35.25, "village_id": 9,
    "stay_village": { "id": 9, "hex_id": "882e60eaa3fffff" },
    "destination_village_id": null, "destination_village": null, "arrives_at": null,
    "has_bag_items": true, "bag_weight": 40, "bag_capacity": 127, "bag_full": false
  }]
}
```

- `user` は上記に加え `avatar_url, has_custom_avatar, name_change_available_at, text_id_change_available_at` を持つ。未所属なら `village_id, village` はnull。所属村には `latitude, longitude, name_changed_at, exp, exp_progress_percent` も含む。
- `characters[]` は選択確定済みの妖精をスロット順で返す。`specialty` は1が狩猟系、2が採集系。累計 `exp`、`avatar`、移動用の `departed_at, travel_path`、滞在村の緯度経度、移動先の `id, hex_id, display_name` も参照できる。重量上限は装備補正込み。品目明細は[妖精詳細](#fairies)で取得する。
- **初回の分岐**　`profile_setup_required` が真なら初回設定。次に `user.village_id` がnullなら初回入村。`village_naming_pending` なら命名か見送り。その後、妖精0体なら初回作成、`pending_character` が `{id,slot}` なら購入済みの枠を確定する。ユーザーの所属村と妖精の駐屯地は別々に扱う。

[InitialDataController](../app/Http/Controllers/Api/InitialDataController.php) · [CharacterBag](../app/Services/CharacterBag.php)

<a id="settings"></a>
## プロフィールと設定

名前は1〜16文字のUnicodeの文字・十進数字で、数字だけ・空白・記号・絵文字は不可。ユーザー名と妖精名に共通。公開IDは半角英数字と `_`、`-` の3〜16文字。小文字で保存し、退会済みIDも重複判定に含む。プロフィール画像・村旗のアップロードは **256×256、PNG、最大1,024KiB**。元画像を切り抜いてから送る。

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/profile/setup/text-id` | 認証 60 | `text_id` | `{available: boolean}`。設定済みは409。予約はしない。 |
| `POST /api/profile/setup` | 認証 15 | `name, text_id` | 初期データ。設定済みへの有効な再送は上書きしない。 |
| `PUT /api/world/settings/profile` | 設定済 60 | `name?, text_id?` の少なくとも一方 | 初期データ。実際に変更した項目ごとに名前14日、ID30日の再変更制限。重複・期間内は422。 |
| `POST /api/world/settings/profile/avatar` | 設定済 60 | multipartの `avatar` | 初期データ。新しい `user.avatar_url` を使う。 |
| `DELETE /api/world/settings/profile/avatar` | 設定済 60 | なし | 初期データ。既定画像に戻る。 |
| `PUT /api/world/settings/fairies` | 設定済 60 | `fairies: [{id,name}]` 1〜100件。IDは整数で重複不可 | 初期データ。所有・確定済みの妖精だけ。対象外が混じれば一括で422。 |
| `GET /api/world/settings/notifications` | 設定済 | なし | `{preferences,email_available}`。下記参照。 |
| `PATCH /api/world/settings/notifications` | 設定済 60 | 下記 `preferences` 内のキーを**本文直下**に1つ以上、値は真偽値 | GETと同形式。確認済みメールがなく `email_enabled` を有効にすると422。 |

妖精の名前を2体分まとめて変える本文例

```json
{ "fairies": [{ "id": 12, "name": "こはる" }, { "id": 15, "name": "あおい" }] }
```

通知設定の変更例と応答例

```http
PATCH /api/world/settings/notifications
Content-Type: application/json

{"push_follow":true,"email_enabled":true,"email_return":true}
```

```json
{
  "preferences": {
    "push_enabled": true, "push_direct": true, "push_return": true,
    "push_follow": true, "push_village_level": false,
    "email_enabled": true, "email_notices": false, "email_direct": false,
    "email_return": true, "email_follow": false, "email_village_level": false
  },
  "email_available": true
}
```

[プロフィール](../app/Http/Controllers/Api/ProfileSetupController.php) · [名前の規則](../app/Rules/DisplayName.php) · [ワールド設定](../app/Http/Controllers/Api/WorldSettingsController.php) · [通知の既定値](../app/Models/User.php)

<a id="map"></a>
## 地図と村の照会

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/world/villages` | 公開 | 数値 `south, north` は−90〜90、`north > south`。`west, east` は−180〜180 | 範囲内の村の配列。日付変更線をまたぐときは `west > east` も可。 |
| `GET /api/get-registed-villages` | 公開 | なし | 登録村全件の配列。URLの `registed` は実装どおり。範囲取得用の旗・独自品フラグは含まない。 |
| `GET /api/villages/{hex}` | 認証 | `with_harvest_items?, with_stationed_preview?, with_hunting_mastery?`。必要なものに1を指定 | 村詳細。下記の例と追加項目を参照。 |
| `GET /api/villages/{hex}/residents` | 認証 | `cursor?` 512文字以内 | `{data:[{id,name,avatar_url,joined_on}],next_cursor}`。入村日は日付またはnull。 |
| `GET /api/villages/{hex}/fairies` | 認証 | `cursor?` 512文字以内 | `{data:[{id,name,level,specialty,home_name,steps}],next_cursor}`。所属村からの距離は同村なら0、不明ならnull。 |

地図は `GET /api/world/villages?south=34.6&north=34.8&west=135.4&east=135.6` のように呼ぶ。配列の各要素は `hex_id, terrain_code, terrain_name, terrain_color, name, can_pass, is_developable, level`。無名なら `name` は空文字。範囲取得は `has_village_items` と、村旗のあるマスだけ `flag_url` も返す。通行・開拓は地形の既定値を反映した判定。

村人・妖精の一覧は各50件。入村・駐屯日時の昇順、同時ならID順、日時不明は末尾。`next_cursor` をそのまま次の `cursor` に渡す。nullなら終了。不正なカーソルは422。

### 村詳細の例

`GET /api/villages/882e60eaa3fffff?with_stationed_preview=1&with_hunting_mastery=1`

```json
{
  "id": 9, "name": "平地", "has_name": false, "level": 1, "can_join": true,
  "naming_action": null, "name_version": 0, "flag_url": null, "flag_version": null,
  "residents_count": 0, "stationed_characters_count": 1,
  "stationed_preview": [{ "id": 12, "name": "こはる", "specialty": 2, "level": 10 }],
  "hunting_mastery": { "personal_bps": 1000, "village_bps": 500 }
}
```

詳細の `name` は未命名時に地形名で補う。命名済みかは `has_name`、自分が実行できる操作は `naming_action`（`name`、`rename`、null）で判断する。以下はフラグを付けたときだけ返る。

- `stationed_preview` は自分の妖精を優先して最大10体。各妖精の `specialty, level` から系統と紋章の段階を決める。全件は `/fairies` で取得。
- `hunting_mastery` は100で1%。例は個人10%、所属村5%。未所属・自分の所属村ではnull。
- `harvest_items` は[図鑑](#collection)と同じ地形枠に、現在入手できる村独自品を連結。独自品は `source:"village", specialty:null, code, name, unit_weight, category_code, rarity` を返す。

[地図](../app/Http/Controllers/Api/VillageController.php) · [村詳細](../app/Http/Controllers/Api/VillageMembershipController.php) · [一覧](../app/Http/Controllers/Api/VillageRosterController.php)

<a id="membership"></a>
## 村への操作

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `POST /api/villages/{hex}/join` | 設定済 15 | なし | 初期データ。同じ村への再送は成功。すでに他村所属は409、入村不可は422。 |
| `PUT /api/villages/{hex}/name` | 設定済 15 | `decision` は `name`、`rename`、`skip`。`name` は見送り以外で必須、1〜32文字、制御文字・改行不可。改名には `version`（0以上の整数）も必須 | 初期データ。権限不足403、競合409、同名への改名422。 |
| `POST /api/villages/{hex}/flag` | 設定済 15 | multipartの `flag` と `version`。画像条件は[設定](#settings)を参照 | `{flag_url,flag_version}`。所属村のみ。 |
| `DELETE /api/villages/{hex}/flag` | 設定済 15 | `version` のみ。`flag` は送らない | `{flag_url:null,flag_version:null}`。 |
| `GET /api/villages/{hex}/transfer` | 設定済 | なし | 移籍可能なら `{origin_id,previous_transfer,cooldown_hours}`。未入村・同村・待機中は409、移籍不可は422。 |
| `POST /api/villages/{hex}/transfer` | 設定済 15 | 上の3項目と `reference`。元村IDは整数、`previous_transfer` はUUID/null、待機時間は0以上の整数 | 初期データ。所属村、前回の移籍、待機条件が変わっていれば409。移籍先が入村不可なら422。 |

初回入村・移籍・駐屯地変更の確定時には、サーバーが対象の村と地形を読み直す。村の `is_developable` が NULL の場合だけ地形の値を使い、両方が NULL なら不可。確認画面で許可されていても、確定前に不可へ変われば新たな所属・駐屯はできない。移籍が既に確定していて、直近と同じ `reference` と移籍先で再送された場合は、再度移籍せず初期データを返す。

**村名と村旗で `version` の型が異なる。** 村名は詳細の `name_version`（更新時刻の秒数、未設定は0）。村旗は `flag_version`（100文字以内の文字列/null）を両操作で必ず渡す。初回のmultipartでは空文字を送る。村旗は他村なら403、版が古いと409。削除時も本文を送る。Axiosなら `axios.delete(url, { data: { version } })`。

初入村の案内では `{"decision":"name","name":"風の村"}` または `{"decision":"skip"}` を送る。見送り後は村人が村詳細から命名できる。改名例は `{"decision":"rename","name":"風見の村","version":1796000000}`。在籍30日、村全体で前回の命名・改名から14日が必要。村名の競合時は409の `{message,initial_data}` で表示を更新する。

移籍はプレビューの値を変えずに、同じ移籍先へ送る。例の168は固定値ではない。

```http
POST /api/villages/882e60eaa3fffff/transfer
Content-Type: application/json

{"origin_id":8,"previous_transfer":null,"cooldown_hours":168,"reference":"29e05f61-e868-4caa-a351-9fa4096e09db"}
```

[命名条件](../app/Models/Village.php) · [村旗](../app/Http/Controllers/Api/VillageFlagController.php) · [移籍](../app/Http/Controllers/Api/VillageTransferController.php)

<a id="fairies"></a>
## 妖精・移動

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `POST /api/characters` | 設定済 15 | `name, specialty`（1または2）、`character_id?`（正の整数） | 初期データ。IDなしは初回作成。購入後は `pending_character.id` を指定し確定する。未入村で初回作成は409、他人の枠は404。 |
| `GET /api/characters/{character}/details` | 設定済 | なし | 本人所有の確定済み妖精の詳細。該当しなければ404。 |
| `POST /api/characters/{character}/eagle-collection` | 設定済 | `reference` | **204**。駐屯中かつ空でないバッグが対象。籠持ちの大鷲を1羽消費して全量を倉庫へ。移動・遠征中、空などは409。 |
| `GET /api/characters/{character}/destinations` | 設定済 30 | `mode` は `harvest`（収穫）か `station`（駐屯） | `{hexes: string[]}`。出発不可は409。満杯でも駐屯地移動は可能。 |
| `GET /api/villages/{hex}/travel` | 設定済 15 | なし | `{village_name,characters[]}`。駐屯不可は422。 |
| `POST /api/villages/{hex}/travel/{character}` | 設定済 15 | `origin_id` は数値の駐屯地ID、`seconds` は0以上の整数。`path?` は順序付き配列、`return_home?` は真偽値 | 初期データ。本人の妖精が見つからなければ404。出発地・秒数・指定経路の不一致、移動中、帰還先と所属村の不一致は409。駐屯不可・経路なしは422。 |

### 妖精詳細の例

`GET /api/characters/12/details`

```json
{
  "id": 12, "name": "こはる", "specialty": 2, "level": 10,
  "exp_progress_percent": 35.25, "garrison": "平地", "moving_to": null,
  "expedition_id": null, "has_eagle": true,
  "bag": {
    "weight": 40, "capacity": 127, "full": false,
    "items": [{
      "item_id": 32, "instance_id": null, "code": "mugwort", "name": "ヨモギ",
      "category": "material", "rarity": "normal", "quantity": 4, "unit_weight": 10
    }]
  }
}
```

`bag.items` の通常品は `instance_id:null`、運搬中の装備は個体ごとに1行。`has_eagle` はユーザーの未予約在庫の有無。大鷲使用後は初期データと詳細を取り直す。

### 駐屯地移動と帰還

出発時にサーバーが経路と所要時間を再計算する。帰還時も目的地の駐屯可否を確認する。[到着処理](../app/Services/CharacterArrivals.php)で目的地が存在しないか駐屯不可なら、駐屯地は出発元のまま移動状態を解除する。

`GET /api/villages/{hex}/travel` の `characters[]` は各候補の `id, name, level, specialty, origin_id, steps, seconds, path, unavailable` を歩数順に返す。経路がない場合などは距離・時間・経路がnullになり得る。`unavailable` がnullの候補から選び、提示値をPOSTする。所属村への帰還では `return_home:true` を付けると、確認中の移籍も検出できる。

```http
POST /api/villages/882e60eaa1fffff/travel/12
Content-Type: application/json

{"origin_id":9,"seconds":10,"path":["882e60eaa3fffff","882e60eaa1fffff"],"return_home":true}
```

[作成](../app/Http/Controllers/Api/CreateCharacterController.php) · [詳細と回収](../app/Http/Controllers/Api/CharacterDetailsController.php) · [行き先](../app/Http/Controllers/Api/FairyDestinationsController.php) · [駐屯地移動](../app/Http/Controllers/Api/CharacterTravelController.php)

<a id="expeditions"></a>
## 収穫遠征

行き先の候補を取得し、選んだ妖精で遠征を作る。合同収穫への参加では一覧で見つけた遠征IDを `join` に渡して候補を絞り、参加用URLに送る。駐屯地の変更は[妖精・移動](#fairies)を使う。

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/villages/{hex}/expeditions` | 設定済 | `join?` 合同遠征ID。同じ行き先の募集が見つからなければ404 | `{destination,fairies,full_fairies,busy_fairies,solo_preparation_seconds,harvest_seconds,inventory}` |
| `POST /api/villages/{hex}/expeditions` | 設定済 40 | `reference, character_id, mode`（`solo` か `group`）、`title?` 最大30文字・null可、`minutes?` 合同の待機時間は1・3・5・10・15・30分、既定5分。`supplies?` | `{id}` 作成した遠征ID |
| `POST /api/expeditions/{id}/members` | 設定済 40 | `reference, character_id, supplies?` | `{id}` 参加した遠征ID |
| `PUT /api/expeditions/{id}/members/{fairy}` | 設定済 40 | `supplies` 必須。取り置きを全解除するときは `[]` | 204 |
| `DELETE /api/expeditions/{id}/members/{fairy}` | 設定済 40 | なし | 204。主催者は解散、他の参加者は離脱。 |
| `GET /api/expeditions` | 設定済 | なし | `{now,unread_count,has_older_results,trips}`。進行中の自分の遠征、募集中の合同、直近の自分の結果20件を合わせてID降順。 |
| `GET /api/expeditions/{id}/state` | 設定済 | なし | `{state}` 自分の遠征または合同の状態。中止済みも対象。 |
| `GET /api/expeditions/results` | 設定済 | `before` 取得済みの自分の結果のうち、帰着順で最も古い遠征のID | `{has_more,trips}` 自分の最終帰着日時、同時ならIDの降順で続き20件。 |
| `GET /api/expeditions/{id}/result` | 設定済 | なし | 遠征1件を直接返す。自分の帰着済み結果がなければ404。 |
| `PUT /api/expeditions/{id}/result/read` | 設定済 | `character_ids?` 重複なしの正整数1〜3件。省略時は自分の帰着済み妖精全員 | `{unread_count}` 残りの未読遠征数 |

### 候補と持ち込み品

- `fairies[]` は `id, name, level, specialty, origin`（出発地のH3）、`steps`（マス数）、`out, back`（片道秒数）を持つ。マス数順。`full_fairies[]` は重量上限に達した妖精で、時間の代わりに `bag:{weight,capacity}` を確認する。`busy_fairies[]` は遠征中の `id, name, level, specialty`。駐屯地を移動中の妖精は候補から外れる。
- `inventory[]` は `id, code, name, rarity, effect, value, available`。`available` は取り置き分を除く。`supplies` は最大4行の `[{item_id,quantity}]`。`item_id` は重複しない正整数、`quantity` は整数1〜3。妖精ごとに鈴の増加効果は合計3個まで、花蜜は1個まで。
- 参加判定には主催者の到着予定と参加妖精の所要時間を使う。主催者が出発済みでも収穫開始に間に合えば参加できる。合計3体になると待機を切り上げ、全員が到着してから収穫する。持ち込み変更と離脱・解散は待機期限内かつ誰も出発していない間だけ。
- 駐屯地と同じマスの収穫は単独のみで、妖精ごとに日本時間で1日3回まで。経路なしや鈴の上限超過は422、先に別行動を開始した、バッグが満杯、合流に間に合わない、取り置きに必要な在庫が足りない場合などは409。候補と募集状況を再取得する。

合同収穫の作成例。`character_id` は候補の `id`、`item_id` は持ち込み可能な在庫の `id` を使う。

```http
POST /api/villages/882e60eaa1fffff/expeditions
Content-Type: application/json

{"reference":"68fbb40c-7804-46be-8f8e-3a042c2ceb73","character_id":12,"mode":"group","minutes":3,"title":"平地で収穫","supplies":[{"item_id":7,"quantity":1}]}
```

```json
{"id":401}
```

### 一覧と結果に共通の遠征データ

| 項目 | 意味 |
| --- | --- |
| `id, title, mode, state` | 通常は `waiting → outbound → harvesting → returning → done` の順で進む。 |
| `origin, target, destination` | 主催者の駐屯地H3、収穫先H3、収穫先の表示名。 |
| `recruiting, can_cancel, unread` | 募集中、出発前で中止可能、自分に未読の結果あり。参加・中止の可否は送信時にも判定する。 |
| `next_at, departed_at, harvest_at, return_departure_at, return_at, harvest_seconds` | 次の処理、出発、収穫開始、帰路出発、帰着の各時刻と滞在秒数。個々の時刻は `members` で確認する。 |
| `route` | 自分が参加し往路か帰路にあるときの経路。それ以外はnull。`out, back` に `path, steps, seconds` を持つ。 |
| `members[]` | `id` は妖精ID。`name, owner`（所有者名）、`mine, host, level, specialty, awaiting_host, departed_at, arrives_at, returns_at, settled_at, route, supplies`。個別経路は自分の未精算の妖精のみ。持ち込み品は `item_id, code, name, rarity, effect, value, quantity`。 |
| 帰着した自分の妖精に追加される項目 | `exp, rewards, unloaded_at_return`。最後の値がtrueなら帰着時に倉庫へ、falseならバッグに保管、nullなら記録なし。現在の所在を確認するには[妖精詳細](#fairies)を使う。 |
| `members[].rewards[]` | `item_id, code, name, category, rarity, quantity, village_bonus`。初収穫には `first_harvest:true`、理解度による追加分には `mastery_bonus`（`personal` または `tree`）が付く。 |

[遠征の入出力](../app/Http/Controllers/Api/ExpeditionController.php) · [予約判定](../app/Services/ExpeditionBooking.php) · [時間・抽選・経験値](HARVEST_EXPEDITIONS.md)

<a id="inventory"></a>
## アイテムと報酬

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/inventory` | 設定済 | `usage_only?`（1で集計のみ） | 通常は `{used,capacity,items}`。集計のみの場合は本人の倉庫の `{used,capacity}`。上限を超えても使用数は実数。 |
| `POST /api/inventory/discards` | 設定済 30 | `reference, item_id, quantity` はUUID・正整数ID・正整数個数。`instance_id?` 装備の個体ID | 更新後の倉庫 |
| `POST /api/inventory/uses` | 設定済 30 | `reference, item_id, expected_effect?`。確認時に表示した効果を渡す | 1個使用した後の倉庫 |
| `GET /api/characters/{character}/weapons` | 設定済 | なし | `{at_home,specialty,equipped_id,equipped_instance_id,carried,weapons,recipes}` |
| `PUT /api/characters/{character}/weapons` | 設定済 30 | `previous_item_id: 正整数/null, item_id: 正整数/null`。個体指定は `previous_instance_id?, instance_id?` を両方送る | 204 |
| `POST /api/characters/{character}/unload` | 設定済 30 | なし | 204。所属村で荷下ろし |
| `POST /api/workshop/crafts` | 設定済 30 | `recipe_id` 正整数、`reference` | 204。製作後は倉庫を再取得する |
| `GET /api/world/harvest-collection` | 設定済 | なし | [図鑑](#collection) `{terrain,village}` |
| `POST /api/world/login-bonus` | 設定済 30 | なし | [当日の受け取りと予定](#login-bonus) `{calendar,date,day,rewards,tomorrow,server_now,next_reset_at}` |

### 倉庫の明細と装備の個体

`items[]` の共通項目は `key, item_id, code, name, description, rarity, category, quantity, discardable_quantity`。アルカなどの大きな数値を丸めないよう、数量2項目は**10進数の文字列**で返る。捨てる操作に使える数量は `discardable_quantity`。アルカ、装備中の個体、取り置き分は捨てられない。

- 通常品のキーは `stack-{item_id}`。`use_effect` がnullなら倉庫から直接は使えない。効果を送るときは `expected_effect` に `amount`（正整数）と `seconds`（正整数かnull）の両キーが必要。`code?` は `warehouse_capacity` または `village_transfer_reset`、`transfer?` はUUIDかnull。村渡りの羽根では直近の移籍を示す値も必要なので返された効果をそのまま送る。
- 装備のキーは `gear-{id}`。`id` は個体IDで、`item_id` は品目ID。`wearer, weapon` も返る。廃棄は `instance_id` に個体ID、`quantity` に1を指定する。通常品の廃棄では個体IDを指定しない。
- `weapons[]` は `id, instance_id, code, name, quantity, weapon`。`weapon` は `type, specialty, base, bonus` を含む。`recipes[]` は `id, code, name, output_quantity, ingredients` を含み、材料ごとに `recipe_id, item_id, name, quantity, owned` を参照する。
- 装備の変更と手動荷下ろしは所属村で待機中の自分の妖精のみ。現在値を `previous_*`、変更先を残りのキーで送る。未装備はnull。個体を指定する場合、品目IDがnullなら対応する個体IDもnullにする。

装備を外す例。成功時の本文は空。

```http
PUT /api/characters/12/weapons
Content-Type: application/json

{"previous_item_id":21,"previous_instance_id":302,"item_id":null,"instance_id":null}
```

<a id="collection"></a>
### 図鑑

`terrain[]` は未発見を含む全枠。`terrain_code, terrain_name, source:"terrain", specialty, rarity, quantity` を返す。累計収穫数 `quantity` が1以上のときだけ `code, name, description, category_code, unit_weight` が加わる。未発見ではこれらのキー自体がない。

`village[]` は解禁済みの村独自品だけ。同じアイテム情報に `source:"village", specialty:null, rarity, quantity` が付く。地形名や入手場所別の集計はない。購入などで解禁されて収穫数が0のものもある。

<a id="login-bonus"></a>
### 連続ログインボーナス

`POST /api/world/login-bonus` は日本時間の当日分を倉庫へ付与し、同日の再呼び出しは付与済みの明細を返す。初回と1日以上空けた後は1日目。個別設定のない日は既定報酬（設定上の0日目）を使い、付与できる報酬がなければ503。

- `date` は日本時間の受取日、`day` は連続日数。画面上部の「手に入れました」には **`rewards`** を使う。`tomorrow` は翌日の予定。
- `calendar[]` は当日を含む50日区切りの先頭から100日分。51日目なら51〜150日目。`day, received, items` があり、受領済みは当時の明細、未受領は現在の予定。`items, rewards, tomorrow` の各要素は `id, code, name, category, rarity, quantity`。
- `server_now` と `next_reset_at` の差が次の確認までの時間。画面で別の50日を見ても、当日の品名は変わらない。

応答例（当日の明細を抜粋）。

```json
{
  "date": "2026-12-13",
  "day": 7,
  "rewards": [
    {"id": 7, "code": "twin_harvest_bell", "name": "喜びの稲鈴", "category": "consumable", "rarity": "normal", "quantity": 1}
  ],
  "server_now": "2026-12-13T09:00:00+09:00",
  "next_reset_at": "2026-12-14T00:00:00+09:00"
}
```

[インベントリ](../app/Services/UserInventory.php) · [装備と製作](../app/Http/Controllers/Api/CharacterWeaponController.php) · [図鑑](../app/Services/HarvestCollection.php) · [ログイン報酬](../app/Services/LoginBonus.php) · [所持品の仕様](INVENTORY.md)

<a id="shop"></a>
## ショップ

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/shop` | 設定済 | なし | `{balance,paid_balance,gachas,products,fairy_offer,bundles,packs,mock_payments}` |
| `POST /api/shop/orders` | 設定済 30 | `reference, kind, code, quantity`。種類に応じて `unit_coins, quote` も必須 | 注文明細1件 |
| `GET /api/shop/orders/{reference}` | 設定済 | パスに注文時のUUID | 自分の注文明細1件。見つからなければ404 |
| `GET /api/shop/orders` | 設定済 | `kind` 必須。`topup` はコイン購入、`item` はそれ以外すべて。`page?` 1以上 | ID降順20件。`{current_page,data,per_page,next_page_url,prev_page_url,…}`。`data` が明細配列で、総件数は含まない。 |

### 商品から注文を組み立てる

`balance` は総残高、`paid_balance` は有料ガチャに使える残高。`code` は文字列100文字以内。`quantity` は1〜2147483647の整数で、種類ごとに次の制約がある。`unit_coins` は1以上の整数。`quote` は対象商品の一覧応答にある64文字の値をそのまま渡す。

| `kind` | `code` の参照先 | `quantity` | `unit_coins` | 注意点 |
| --- | --- | --- | --- | --- |
| `topup` | `packs[].code` | 1 | 省略 | 模擬決済。`mock_payments` が無効なら503。購入ボーナスも有料残高に入る。 |
| `item` | `products[].code` | 個数 | `price` | 通常購入 |
| `bulk` | `products[].code` | **実際の個数**。`bulk_offer.size` の倍数 | **単品の `price`** | `bulk_offer` がある品のみ。10個ごとに9個分の支払い。 |
| `fairy` | `fairy_offer.code` | 1 | `fairy_offer.price` | 購入した枠の妖精作成は[妖精・移動](#fairies)を参照。 |
| `bundle` | `bundles[].code` | 1 | `price` | `quote` 必須。期間とユーザーごとの残り回数を再判定。 |
| `gacha` | `gachas[].code` | 1か10 | 1回の `price` | `quote` 必須。10連は9回分。有料残高のみ使用。 |

一覧で参照できる主な値は次のとおり。

- `products[]` は `id, code, name, description, category, rarity, price, filter, weapon, image, owned_quantity, bulk_offer`。まとめ買いがあるときの `bulk_offer` は `{size,regular_price,price}`。`regular_price` とその隣の `price` はそれぞれ1セットの通常総額と割引総額。
- `fairy_offer` は `slot, code, price, reason`。`packs[]` は `code, amount_jpy, base_coins, bonus_percent, bonus_coins`。
- `bundles[]` と `gachas[]` は `code, name, price, starts_on, ends_on, days_left, quote` を持つ。セット品には `note, image, purchase_limit, remaining, contents` がある。`contents[]` は `id, code, name, category, rarity, quantity`。
- ガチャの `code` は数字の文字列。`prizes[]` は `id, code, name, category, rarity, chance_bp`。合計10000で、`chance_bp:125` は1.25％。

### 注文と再照会の例

仮に単品50コインの籠持ちの大鷲を10羽まとめ買いすると、残高1000から450コインを引く。

```http
POST /api/shop/orders
Content-Type: application/json

{"reference":"61f442f1-a4de-41b6-a01b-a9d193ed6504","kind":"bulk","code":"basket_eagle","quantity":10,"unit_coins":50}
```

応答の抜粋。通信が途切れた場合は `GET /api/shop/orders/61f442f1-a4de-41b6-a01b-a9d193ed6504` で確認できる。

```json
{
  "reference": "61f442f1-a4de-41b6-a01b-a9d193ed6504",
  "kind": "bulk",
  "status": "completed",
  "product_code": "basket_eagle",
  "quantity": 10,
  "unit_coins": 50,
  "entry": {"delta": -450, "balance_after": 550}
}
```

明細には `product_name, provider, created_at, completed_at`、決済内訳の `amount_jpy, base_coins, bonus_percent, bonus_coins` などがある。`entry.delta` が実際の増減額。割引があるため、数量と単価の積から計算し直さない。

- セットの `bundle_details` は `contents, note, quote`、ガチャの `gacha_details` は `quote, prizes, wins`。`wins` は当選順の品目ID配列で重複し得る。
- 妖精の購入と単一注文の再照会では、未作成枠があれば `pending_character:{id,slot}`、なければnull。履歴にはこの追加項目はない。
- 同じ注文を同じ `reference` で再送すると既存の明細を返す。内容の異なる使い回しは409。価格変更、残高不足、在庫上限などは422。変更後の条件を確認してから新たに注文する。

[注文API](../app/Http/Controllers/Api/ShopController.php) · [決済](../app/Services/ShopCheckout.php) · [商品仕様](SHOP.md)

<a id="chat"></a>
## チャット

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/chat/messages` | 公開 | なし | `{messages,village_id}`。表示対象の直近最大200件を古い順に返す。ゲストは全体のみ。所属村なしは `village_id:null`。 |
| `GET /api/chat/recipient` | 設定済 60 | `text_id` 半角英数字・`_`・`-` の3〜255文字。先頭の `@` は含めない | `{recipient:{id,name,text_id}}`。自分や見つからない相手は422。 |
| `GET /api/chat/send-permission` | 設定済 60 | なし | 204。チャット禁止中は422。 |
| `POST /api/chat/send` | 設定済 15 | `type, message`（本文1〜100文字）と下表の追加項目 | **201** `{message: メッセージ1件}` |
| `PUT /api/chat/messages/read` | 設定済 | `ids` メッセージIDの配列、正整数1〜200件 | `{"ok":true}`。自分宛ての未読DMを既読にし、未読メールの送信予定を解除。 |

送信時は文字列、応答は数値で種類を表す。宛先は**ユーザー**。本文中の記号や妖精名から送り先を推測しない。

| 送信時の `type` | 応答の `type` | 追加項目と条件 |
| --- | --- | --- |
| `village` | 2 | 追加なし。所属村が必要。 |
| `global` | 3 | 追加なし。 |
| `direct` | 4 | `recipient_text_id, recipient_user_id` の両方が必要。公開IDと相手の数値IDが一致しなければ422。 |
| `shout_3` | 7 | `origin_h3` 必須。現在地を含む3段、最大2マス先まで。 |
| `shout_6` | 8 | `origin_h3` 必須。現在地を含む6段、最大5マス先まで。 |

個人宛ての2項目は `direct` のみ、`origin_h3` は叫ぶ場合のみ送る。現在地は小文字の16進数15文字。対象範囲に登録村がないと422。叫ぶ2種類には合わせて毎分3回の追加制限もある。

### 個人チャットの例

`GET /api/chat/recipient?text_id=sample-b` で得た `recipient.id` と `recipient.text_id` を対にして使う。

```http
POST /api/chat/send
Content-Type: application/json

{"type":"direct","recipient_user_id":102,"recipient_text_id":"sample-b","message":"一緒に収穫しませんか？"}
```

```json
{
  "message": {
    "id": 801,
    "type": 4,
    "user_id": 101,
    "sender_user_name": "こはる",
    "sender_user_text_id": "sample-a",
    "recipient_user_id": 102,
    "recipient_user_name": "みどり",
    "recipient_user_text_id": "sample-b",
    "message": "一緒に収穫しませんか？",
    "created_at": "2026-12-13T10:20:00+09:00"
  }
}
```

履歴の `messages[]` も内側のオブジェクトと同じ形。個人宛て以外は受信者欄がnullになり得る。受信者が読んだら `PUT /api/chat/messages/read` に `{"ids":[801]}` を送る。通知一覧の既読APIとは別に扱う。

[送信の入力規則](../app/Http/Requests/Api/StoreChatMessageRequest.php) · [履歴と送信](../app/Http/Controllers/Api/ChatController.php) · [応答の組み立て](../app/Models/ChatMessage.php)

<a id="social"></a>
## 交流とお知らせ

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/world/users/{user}` | 設定済 | なし | 村民手帳のユーザー情報・フォロー情報・所属村・記録・妖精を1オブジェクトで返す |
| `GET /api/world/users/{user}/connections` | 設定済 | `list` は `following` または `followers`。`before?` 正整数のユーザーID | `{members,has_more}` ユーザーID降順30人。各要素は下記のユーザー情報。 |
| `PUT /api/world/users/{user}/follow` | 設定済 60 | なし | `{following,followers,is_following}`。初めてフォローしたときだけ相手に通知。 |
| `DELETE /api/world/users/{user}/follow` | 設定済 60 | なし | `{following,followers,is_following}`。フォロー解除。 |
| `GET /api/world/notifications` | 設定済 | `before?` 正整数の通知ID | `{notices,has_more}` 通知ID降順30件 |
| `GET /api/world/notifications/unread` | 設定済 | なし | `{unread_count}` |
| `PUT /api/world/notifications/read` | 設定済 | `ids` 重複しない正整数の通知IDを1〜30件 | `{unread_count}` |
| `PUT /api/world/notifications/read-all` | 設定済 | なし | `{read_at,unread_count}` 全件既読処理の時刻と残りの未読数 |

### 村民手帳の応答

- ユーザー情報は `id, name, text_id, avatar_url`。`following, followers` は対象者のフォロー数・フォロワー数。`is_following` は閲覧者が対象者をフォロー中かどうか。自分をフォローする操作は422。
- `village` は未所属ならnull、所属時は `{name,hex_id,can_station,center}`。`center` は **[経度, 緯度]**。
- `visited` は訪れた狩場数、`mastery` は個人の合計ポイント、`mastered` は100％到達数、`contribution` は現在の所属村への貢献ポイント。`loot` は `rare, super_rare, epic` の獲得数。
- `fairies[]` は `id, name, level, specialty, equipment`。装備時は `equipment` のスロット名ごとに `{code,name}` を持つ。本人のバッグ明細は[妖精詳細](#fairies)で別途取得する。

### お知らせからの遷移

`notices[]` は `id, message, kind, notified_at, read_at, target`。未読なら `read_at:null`。`kind` は `follow, village_level, return` またはnull。フォロー通知の `target` は `{kind:"user",id}`、帰着通知は `{kind:"result",id}`、遷移先がなければnull。

```json
{
  "notices": [{
    "id": 903,
    "message": "はっちゃんが駐屯地に帰着しました。収穫結果を確認できます。",
    "kind": "return",
    "notified_at": "2026-12-13T11:00:00+09:00",
    "read_at": null,
    "target": {"kind": "result", "id": 401}
  }],
  "has_more": false
}
```

この例では通知の既読に `{"ids":[903]}`、収穫結果の表示に `GET /api/expeditions/401/result` を使う。**通知IDと遠征IDは別**。通知・遠征結果・DMの既読は別々に記録する。帰着のお知らせか該当する妖精の結果のどちらかが既読になれば、未送信の帰着メールは止まる。受信設定は[プロフィールと設定](#settings)を参照。

[フォロー](../app/Http/Controllers/Api/UserFollowController.php) · [探索実績](../app/Services/ResidentRecord.php) · [通知API](../app/Http/Controllers/Api/WorldNotificationController.php) · [通知の内容](../app/Models/Notification.php)

<a id="admin"></a>
## 管理用API

`/settings/api` は [管理ルート](../routes/settings.php) の3件。管理画面のHTMLやフォームの遷移は対象外。[管理用の認証](../app/Http/Middleware/AuthenticateSettings.php)が必要で、未認証時は401のテキスト応答、認証情報未設定時は503。更新時はWebのCSRFトークンも送る。

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /settings/api/villages` | 管理 | なし | [登録村全件](#map)の各要素に `terrain_is_developable, is_developable_override, disable_reason` を追加した配列 |
| `PATCH /settings/api/villages/{hex}/developability` | 管理 | `is_developable: 真偽値/null`。キーは必須 | `{hex_id,terrain_code,terrain_name,terrain_color,is_developable,terrain_is_developable,is_developable_override,disable_reason}` |
| `POST /settings/api/villages` | 管理 | `mode, prefecture_id, terrain_code, villages, neighbors?` | 更新後の管理用の登録村全件 |

- 入村可否を地形に戻す場合は `{"is_developable":null}`。地形の既定値と同じ指定も上書き値がnullになる。表示に使う実効値は `is_developable`。
- `disable_reason` は村人または駐屯中の妖精がいる場合の理由文。いずれもいなければ null。現在の実効値が可で、変更後に不可になるときだけ制限する。入村可への復旧は可能。
- PATCH と一括保存（`mode: save`）は保存時にも判定する。対象に保護された村があれば HTTP 409 を返し、`message` に該当の H3 セル ID と理由を含める。一括保存は新規登録や隣接関係を含めて全件中止する。[判定範囲（U-030）](DECISIONS.md#village-disable)
- 一括操作の `mode` は `save` または `delete`。`prefecture_id` は既存の整数ID、`terrain_code` は既存の地形コード。`villages` は1件以上で、各要素は `hex_id`（32文字以内）、`latitude, longitude`（数値）。削除時にもこれらの入力が必要。
- `save` はH3ごとに登録・更新する。`neighbors` は任意で `[[起点H3,隣接H3],…]`。各文字列は32文字以内。対象内の起点と存在する別の村の組を双方向に登録する。**`delete` は村と関係する隣接情報を削除する**。

[地図の取得と管理用更新処理](../app/Http/Controllers/Api/VillageController.php)

<a id="maintenance"></a>
## 更新方法

1. [ゲームルート](../routes/api.php) と [管理ルート](../routes/settings.php) を変更したら、プロジェクト直下のPHP実行環境で登録内容を確認する。
2. メソッドとパスの組で一覧を比較する。表示上の `GET|HEAD` はGET 1件、`PUT|DELETE` などは各メソッド1件ずつと数える。URLの `{village:hex_id}` は本書で `{hex}` とする。
3. 認証・回数制限、入力規則、コントローラとサービスが組み立てるJSON、モデルの公開項目、フロントの受け取りを確認し、表と例を一緒に更新する。特に `null` とキーの省略、204の空応答を区別する。
4. 本書の例は仕様を読むためのサンプル。購入・付与・削除などを伴う動作確認はテスト環境のデータで行う。

```sh
php artisan route:list --path=api -v
php artisan route:list --json
```

リアルタイム配信先は [チャンネル定義](../routes/channels.php)、画面の全体構成は [技術構成](ARCHITECTURE.md) を参照。
