# Hivee API リファレンス

ゲーム用 `/api` と管理用 `/settings/api` を、HTTPメソッドとパスの組み合わせで掲載している。見たいURLや応答キーをページ内検索するか、次の表から目的の操作へ進む。

| やりたいこと | 参照先 |
| --- | --- |
| 何を付けて送るか、エラー後に何をするか知る | [通信・認証・エラー](#common) |
| ログイン状態、所属村、所有妖精をまとめて取得する | [初期データ](#initial) |
| トップに公開したお知らせを読む | [お知らせの取得](#initial) |
| 初回登録、名前・自己紹介・サムネイル・通知設定を変更する | [プロフィールと設定](#settings) |
| 地図を描く、村の詳細・住民を調べる | [地図と村の照会](#map) |
| 開村する、入村する、命名する、村旗・募集文・方針を変える、移籍する | [村への操作](#membership) |
| 村ごとの功績と精霊樹の歴史を見る、倉庫から奉納する | [精霊樹](#spirit-tree) |
| 妖精を迎える、バッグを確認する、駐屯地を変える | [妖精・移動](#fairies) |
| GPSで現在地の収穫物を確認し、収穫する | [現地収穫](#gps-harvest) |
| 遠征を作る、合流する、結果を既読にする | [収穫遠征](#expeditions) |
| 全国のボス一覧、地図での発見、派遣・回復・帰還・討伐結果・専用チャット | [ワールドボス](#bosses) |
| 倉庫・装備・製作・図鑑・ボーナスを扱う | [アイテムと報酬](#inventory) |
| 商品・排出率を見る、購入する、注文を照会する | [ショップ](#shop) |
| チャットを送受信する | [チャット](#chat) |
| 村民手帳、フォロー、ミュート、通報、お知らせを扱う | [交流とお知らせ](#social) |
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

区分の数字は毎分の上限。例として「設定済 30」は `throttle:30,1,用途別の接頭辞`。数字なしは個別指定なし。

**回数制限の単位**　[ゲームルート](../web/routes/api.php)ではユーザーごとに用途別の枠を設ける。村の候補閲覧は毎分120回。開村・入村は合算で毎分15回、妖精作成とワールドチャット送信はそれぞれ独立して毎分15回。設定変更など、同じ接頭辞のグループ内は枠を共有する。

### 画面からの呼び方

- SPAは同一サイトのログインセッションを使う。[Axiosの初期化](../web/resources/js/bootstrap.ts)でCookie送信を有効化している。リクエストには `Accept: application/json` を付ける。JSON本文は `Content-Type: application/json`。画像は `FormData` で送り、区切り文字付きのContent-Typeはブラウザに任せる。
- [管理画面からの代理ログイン](../web/app/Services/ManagedLogin.php)では、ゲーム用APIは選択したユーザーのセッションで動作する。更新はそのユーザーのデータに反映される。開始から30分で失効し、自動更新通信では延長されない。[セッションの検査](../web/app/Http/Middleware/CheckManagedLogin.php)で期限切れやユーザー不一致を検出したAPIリクエストには401を返す。
- セッションを使う更新系通信にはCSRF対策が必要。必要なら同一サイトで `GET /sanctum/csrf-cookie` を呼び、Cookieと対応する `X-XSRF-TOKEN` を送る。ログイン済みの同一オリジンのAxiosでは通常自動で付く。SNSログイン・ログアウト・退会は [Webルート](../web/routes/web.php) であり、この一覧には含めない。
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
| 200 / 201 | JSONを読む。ゲーム用APIで201を返すのはワールドチャット送信と通報の新規受付。ボス専用チャットは200。 |
| 204 | 成功。本文なし。JSONとしてパースしない。 |
| 401 / 419 | 未認証、またはセッション・CSRFの不一致。ログイン状態とCookieを確認する。 |
| 403 / 404 | 権限不足、対象なし、他人のデータで取得できない場合など。 |
| 409 | 先行操作や状態変化。最新データを取得し直し、必要なら再選択する。村名の競合では `initial_data` が付く。 |
| 422 | 入力違反、対象外の操作など。`errors` があれば項目ごとに表示し、なければ `message` を使う。 |
| 429 | 回数制限。応答の `Retry-After` があればその秒数を待つ。 |
| 503 | ボーナス未設定、決済の受付や管理画面の設定など、対象機能の状態を確認する。 |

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

[ルート定義](../web/routes/api.php) · [セッションとJSONエラー](../web/bootstrap/app.php) · [プロフィール判定](../web/app/Http/Middleware/RequireProfileSetup.php)

<a id="initial"></a>
## 初期データ

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/initial-data` | 公開 | なし | 以下の **初期データ**。他の表で「初期データ」と書かれた成功応答も同じ構造。 |
| `GET /api/announcements` | 公開 | `page?`（1〜1,000,000の整数、既定1） | `{items:[{id,category,title,body,published_at}],has_more}`。公開日時の降順、同時刻はIDの降順で5件ずつ。`category` は日本語の種類名、`body` はプレーンテキスト、`published_at` は日本時間のISO 8601形式。`has_more` は次ページの有無。下書き・公開時刻前の記事は含まない。[管理・投稿手順](ARCHITECTURE.md#トップページとお知らせ) |

未ログイン時

```json
{ "user": null, "pending_character": null, "characters": [] }
```

入村後の例（抜粋）

```json
{
  "user": {
    "id": 42, "name": "若葉", "text_id": "wakaba", "profile_setup_required": false,
    "audio_preferences": { "bgm": true, "effects": false },
    "bio": "夜に遊んでいます。合同収穫に誘ってください！",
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
- 本人の `audio_preferences` は未回答ならnull。両方OFFなら `{"bgm":false,"effects":false}`。プロフィール入力前にも取得できる。他のユーザーには公開しない。
- `characters[]` は選択確定済みの妖精をスロット順で返す。`specialty` は1が狩猟系、2が採集系。累計 `exp`、画像の `avatar_url`（未設定はnull）、移動用の `departed_at, travel_path, travel_offsets?`、滞在村の緯度経度、移動先の `id, hex_id, display_name` も参照できる。重量上限は装備補正込み。品目明細は[妖精詳細](#fairies)で取得する。
- `travel_path` は両端を含むH3配列。`travel_offsets` は短縮がある移動で、各区間の終端までの累積時間を片道の所要時間に対する割合で返す。例は2区間の `[0.2, 1]` で、全体の20%で中間点、100%で到着する。省略時は均等に進む。
- `profile_setup_required` が真なら初回設定。ユーザーの所属村と妖精の駐屯地は別々に扱う。

### 初回の村選択と妖精作成

1. `user.village_id` がnullなら[村選択画面](../web/resources/js/pages/world/components/panels/VillageSelectionPanel.tsx)を表示する。妖精0体で `pending_character` もないときだけ初期妖精を仮選択し、開村・入村を同じ地図から選ぶ。
2. `found` または `join` が成功し、応答に確定済み妖精も購入済みの未作成枠もなければ、仮選択した妖精を `POST /api/characters` で作成する。**所属の確定と妖精の作成は別のリクエスト**。後者だけ失敗しても開村・入村をやり直さない。
3. [ワールド画面](../web/resources/js/pages/world/Index.tsx)は取得した初期データの `village_naming_pending` が真なら命名か見送りを案内する。初期妖精が未作成なら作成を再開し、`pending_character` が `{id,slot}` なら購入済みの枠を確定する。

[InitialDataController](../web/app/Http/Controllers/Api/InitialDataController.php) · [CharacterBag](../web/app/Services/CharacterBag.php)

<a id="settings"></a>
## プロフィールと設定

名前は1〜16文字のUnicodeの文字・十進数字で、数字だけ・空白・記号・絵文字は不可。ユーザー名と妖精名に共通。公開IDは半角英数字と `_`、`-` の3〜16文字。小文字で保存し、退会済みIDも重複判定に含む。プロフィール画像・妖精の画像・村旗のアップロードは **256×256、PNG、最大1,024KiB**。元画像を切り抜いてから送る。

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/profile/setup/text-id` | 認証 60 | `text_id` | `{available: boolean}`。設定済みは409。予約はしない。 |
| `POST /api/profile/setup` | 認証 15 | `name, text_id` | 初期データ。設定済みへの有効な再送は上書きしない。 |
| `PUT /api/world/settings/audio` | 認証 60 | `expected_user_id`（本人の整数ID）、`bgm, effects`（真偽値）、`initial?`（初回はtrue） | `{user_id, audio_preferences:{bgm,effects}}`。ID不一致は403。初回選択が別端末で確定済みなら既存の設定を同じ形式で返し409とする。 |
| `PUT /api/world/settings/profile` | 設定済 60 | `name?, text_id?, bio?` のうち1項目以上。`bio` は150文字以内、空文字・nullで削除、省略時は維持 | 初期データに `user.bio` を含む。再変更制限は名前14日、ID30日。自己紹介はいつでも変更できる。重複・期間内・文字数超過は422。 |
| `POST /api/world/settings/profile/avatar` | 設定済 60 | multipartの `avatar` | 初期データ。新しい `user.avatar_url` を使う。 |
| `DELETE /api/world/settings/profile/avatar` | 設定済 60 | なし | 初期データ。既定画像に戻る。 |
| `POST /api/world/settings/fairies/{character}/avatar` | 設定済 60 | multipartの `avatar` | 本人所有の確定済み妖精だけ。初期データの `characters[].avatar_url` を更新。 |
| `DELETE /api/world/settings/fairies/{character}/avatar` | 設定済 60 | なし | 同じ権限。初期データの対象の `avatar_url` がnullに戻る。 |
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

[プロフィール](../web/app/Http/Controllers/Api/ProfileSetupController.php) · [名前の規則](../web/app/Rules/DisplayName.php) · [ワールド設定](../web/app/Http/Controllers/Api/WorldSettingsController.php) · [通知の既定値](../web/app/Models/User.php)

<a id="map"></a>
## 地図と村の照会

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /game-data/terrain/manifest.json` | 公開・静的 | なし | [地形の配信仕様](TERRAIN_DATA.md)。地域別ファイルも同じディレクトリから配信 |
| `GET /api/world/villages` | 公開 | 数値 `south, north` は−90〜90、`north > south`。`west, east` は−180〜180。通常は `layer=dynamic`、村選択ではさらに `selection=1` | `{cells:[...]}`。日付変更線をまたぐときは `west > east` も可。layer 省略時は従来の配列 |
| `GET /api/get-registed-villages` | 公開 | なし | 登録村全件の配列。URLの `registed` は実装どおり。範囲取得用の旗・独自品フラグは含まない。 |
| `GET /api/villages/{hex}` | 認証 | `with_harvest_items?, with_stationed_preview?, with_hunting_mastery?`。必要なものに1を指定 | 村詳細。下記の例と追加項目を参照。 |
| `GET /api/villages/{hex}/residents` | 認証 | `cursor?` 512文字以内 | `{data:[{id,name,avatar_url,joined_on,is_mayor}],next_cursor}`。入村日は日付またはnull。 |
| `GET /api/villages/{hex}/fairies` | 認証 | `cursor?` 512文字以内 | `{data:[{id,name,level,specialty,home_name,steps}],next_cursor}`。所属村からの距離は同村なら0、不明ならnull。 |

通常は `GET /api/world/villages?south=34.6&north=34.8&west=135.4&east=135.6&layer=dynamic` を呼ぶ。`cells` は範囲内の例外と村の現在値の全件で、前回応答に足し込まない。キーは `hex_id`。地形コード・色・地形名は含めない。マスの `can_pass, is_developable, is_territory_eligible` は個別指定だけを返し、省略は地形の既定値を継承する。中心と周囲には `center_hex_id` を付け、中心の `expired` と実効開村可否を照合して表示する。その他は `name`（既定は空文字）、`level`（1）、`flag_url`（なし）、`has_village_items`（false）。`selection=1` 併用時はサーバーが判定した `center_hex_id`（既定はnull）と `can_found`（false）、名前・レベルを使う。未掲載でも未登録とは限らない。

地形を利用できない場合と旧版向けの `layer` 省略時は配列を返す。各要素は `hex_id, terrain_code, terrain_name, terrain_color, name, can_pass, is_developable, level`。無名なら `name` は空文字。範囲取得は `has_village_items` と、村旗のあるマスだけ `flag_url` も返す。`can_pass` は通行の実効値。通常の範囲取得ではマスごとの駐屯可否 `can_station` も返す。従来の配列と合成後の `is_developable` は精霊樹がある中心拠点を示す。管理画面の開村条件とは用途が異なる。

通常の地図では、取得範囲に有効な中心拠点がある村の各マスに `center_hex_id` を付ける。中心では自身の `hex_id`、周囲では所属する村の中心の `hex_id` になる。村に属さない土地、中心が範囲外の土地、廃村期限に達した村では省略する。地図一覧の `can_found` は村選択時だけ返す。通常プレイでは選択中のマスの詳細で取得する。

`selection=1` は村選択専用。`hex_id, terrain_code, terrain_name, terrain_color, name, level, is_developable, has_village_items, center_hex_id, can_found` を返す。`can_pass, flag_url` は省略し、`has_village_items` は常にfalse。開村候補の色は `is_developable` で判定しない。

| [村選択用の判定](../web/app/Services/VillageFounding.php) | 地図と操作 |
| --- | --- |
| `center_hex_id` がある | 青い縁。中心・周囲のどこからでも既存村を選べる。`is_developable` が真になるのは入村できる中心だけ。 |
| `center_hex_id` がnull、`can_found` が真 | 緑の光ともや。未占有で中心の条件を満たし、画面外も含めて周囲6マスすべてを編入できる。 |
| それ以外 | 通常の地形色のみ。選択不可。 |

村人・妖精の一覧は各50件。入村・駐屯日時の昇順、同時ならID順、日時不明は末尾。`next_cursor` をそのまま次の `cursor` に渡す。nullなら終了。不正なカーソルは422。

### 村詳細の例

`GET /api/villages/882e60eaa3fffff?with_stationed_preview=1&with_hunting_mastery=1`

```json
{
  "id": 9, "name": "平地", "has_name": false, "level": 1, "can_join": true, "can_station": true, "can_found": false,
  "naming_action": null, "name_version": 0, "flag_url": null, "flag_version": null,
  "residents_count": 0, "stationed_characters_count": 1,
  "stationed_preview": [{ "id": 12, "name": "こはる", "specialty": 2, "level": 10 }],
  "hunting_mastery": { "personal_bps": 1000, "village_bps": 500 },
  "travel_bonus": { "terrain_percent": 10, "reduction_bps": 2500 }
}
```

`center_hex_id, center_name, mayor_name, mayor_user_id, founded_at, disbands_at, cells, bonus_terrains` も返す。`cells` は中心を先頭にしたH3の配列、`bonus_terrains` は周囲の地形ごとの `{code,name,count,percent}`。`percent` は[相対増加率](GAME_RULES.md#territory-bonus)。`mayor_name` と `mayor_user_id` は在籍中の村長の表示名と手帳用ID。空席なら両方null。村に含まれないマスでは中心・村長・開村日時がnull、2つの配列が空になる。

村詳細と入村確認の `disbands_at` は中心の廃村予定日時（ISO 8601、予定なしはnull）。期限以降は旧村への入村・移籍・駐屯を受け付けない。土地解放後は通常の開村条件を再判定する。

**周囲のマスを開いたとき**、上記の村長や領域の項目はその土地を持つ村の情報。`id, name, level, can_join, can_station, can_found, flag_url` や人数・収穫物・理解度はクリックしたマスの情報。中心の村名を表示するときは `center_name` を使う。

村詳細・既存村への初回入村と移籍の確認では、村の中心の `recruitment_message`（募集文）と `recruitment_updated_at`（ISO 8601）を返す。未設定の場合はどちらもnull。

所属村の中心・周囲の村詳細には `policy_message`（村の方針、200文字以内）と `policy_updated_at`（ISO 8601）も含む。未設定は両方null。他村、入村・移籍確認にはこれらの項目を返さない。妖精の駐屯では閲覧資格を付与しない。

詳細の `name` は未命名時に地形名で補う。命名済みかは `has_name`、自分が実行できる操作は `naming_action`（`name`、`rename`、null）で判断する。以下はフラグを付けたときだけ返る。

- `stationed_preview` は自分の妖精を優先して最大10体。各妖精の `specialty, level` から系統と紋章の段階を決める。全件は `/fairies` で取得。
- `hunting_mastery` は100で1%。例は個人10%、所属村5%。未所属または自分の所属村の中心ならnull。自村の周囲6マスでは各マスの理解度を返す。
- `with_hunting_mastery=1` で `travel_bonus` も返す。閲覧者の所属村の周囲から求めた地形分（%）が `terrain_percent`、個人・精霊樹の理解度を足した進入時の短縮率（100で1%、最大8000）が `reduction_bps`。例は10＋10＋5で25%短縮。妖精固有の速度は含まない。所属村の中心にも適用する。
- `harvest_items` は[図鑑](#collection)と同じ地形枠に、現在入手できる村独自品を連結。独自品は `source:"village", specialty:null, code, name, unit_weight, category_code, rarity, harvest_method` を返す。入手方法は妖精 `fairy`、現地収穫 `gps`、両方 `both`。

[地図](../web/app/Http/Controllers/Api/VillageController.php) · [村詳細](../web/app/Http/Controllers/Api/VillageMembershipController.php) · [一覧](../web/app/Http/Controllers/Api/VillageRosterController.php)

<a id="membership"></a>
## 村への操作

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/villages/{hex}/selection` | 設定済 120 | なし | `kind` は `join` または `found`。中心の `hex_id, name, terrain_name, residents_count, level` と `mayor_name, founded_at, cells, bonus_terrains`。開村候補なら `version` も返す。 |
| `POST /api/villages/{hex}/found` | 設定済 15 | 開村候補の `version`（64文字） | 初期データ。土地の競合・確認後の構成変更・別所属は409。中心または周囲の条件違反は422。 |
| `POST /api/villages/{hex}/join` | 設定済 15 | なし。中心のH3を指定 | 初期データ。同じ村への再送は成功。すでに他村所属は409、入村不可は422。 |
| `PUT /api/villages/{hex}/name` | 設定済 15 | `decision` は `name`、`rename`、`skip`。`name` は見送り以外で必須、1〜32文字、制御文字・改行不可。改名には `version`（0以上の整数）も必須 | 初期データ。権限不足403、競合409、同名への改名422。 |
| `POST /api/villages/{hex}/flag` | 設定済 15 | multipartの `flag` と `version`。画像条件は[設定](#settings)を参照 | `{flag_url,flag_version}`。所属村のみ。 |
| `DELETE /api/villages/{hex}/flag` | 設定済 15 | `version` のみ。`flag` は送らない | `{flag_url:null,flag_version:null}`。 |
| `PUT /api/villages/{hex}/recruitment` | 設定済 15・所属村の村長 | 中心マスを指定。`message` と編集前の `previous_message` は両方必須、各100文字以内またはnull。空欄は削除 | `{recruitment_message,recruitment_updated_at}`。村長以外は403、編集競合は409。同文の再送では日時を更新しない。 |
| `PUT /api/villages/{hex}/policy` | 設定済 15・所属村の村長 | 中心マスを指定。`message` と編集前の `previous_message` は両方必須、各200文字以内またはnull。空欄は削除 | `{policy_message,policy_updated_at}`。村長以外は403、編集競合は409。同文の再送では日時を更新しない。 |
| `GET /api/villages/mayor/successors` | 設定済 30 | なし | `{is_mayor,candidates:[{id,text_id,name,contribution}]}`。現村長だけに後任候補を返す。`id` は固定のユーザーID（整数）、`text_id` は表示用の公開ID。`contribution` は村民手帳と同じ、その村の精霊樹への熟練度貢献（pt）。 |
| `GET /api/villages/{hex}/transfer` | 設定済 | なし | 移籍可能なら `{origin_id,previous_transfer,cooldown_hours,seconds,path}`。開村を伴う場合は `founding_version`（64文字）と `bonus_terrains` も返す。未入村・同村・待機中は409、移籍不可は422。 |
| `POST /api/villages/{hex}/transfer` | 設定済 15 | 移籍確認の5項目と `reference`。開村時のみ `founding_version` も必須。村長は任意で `successor_id`（正整数/null）。元村IDは整数、`previous_transfer` はUUID/null、待機時間は0以上の整数 | 初期データ。所属村、前回の移籍、待機条件が変わっていれば409。移籍先が入村不可なら422。 |

`selection` は確認だけで土地を確保しない。既存村の周囲を指定しても、応答の `hex_id` は中心のH3になる。`kind: join` ならそのH3で `join`、`kind: found` なら確認した中心のH3と `version` で `found` を呼ぶ。周囲のH3やボーナスは送らない。開村時にはサーバーが隣接表から再取得し、7マスの確保・村長決定・入村を同時に確定する。開村した本人が同じ村長のまま再送した場合は、開村日時や命名待ちを変更しない。

所属先は既存村か新たに開いた村の中心。開村移籍の確認後に土地が占有されたり地形が変わったりした場合は409。既存村への移籍に自動で切り替えない。移籍が既に確定していて、直近と同じ `reference` と移籍先で再送された場合は、再度移籍せず初期データを返す。

**村名と村旗で `version` の型が異なる。** 村名は詳細の `name_version`（更新時刻の秒数、未設定は0）。村旗は `flag_version`（100文字以内の文字列/null）を両操作で必ず渡す。初回のmultipartでは空文字を送る。村旗は他村なら403、版が古いと409。削除時も本文を送る。Axiosなら `axios.delete(url, { data: { version } })`。

初入村の案内では `{"decision":"name","name":"風の村"}` または `{"decision":"skip"}` を送る。見送り後は村人が村詳細から命名できる。改名例は `{"decision":"rename","name":"風見の村","version":1796000000}`。在籍30日、村全体で前回の命名・改名から14日が必要。村名の競合時は409の `{message,initial_data}` で表示を更新する。

[後任候補](../web/app/Services/VillageSuccession.php)は精霊樹への熟練度貢献が高い順、同点なら入村が早い順（日時不明は末尾）、最後にユーザーID昇順。村長以外の応答は `{"is_mayor":false,"candidates":[]}`。

村長は移籍または `POST /account/withdraw` で、選んだ候補の `id` を `successor_id`（正整数）に指定できる。公開IDが変わっても指名相手は変わらない。省略またはnullなら[村への貢献度をもとに後任を決める](VILLAGE_PROGRESSION.md#village-mayor)。村長以外による指名や、本人・転出済み・退会済みの人の指名は `successor_id` の入力エラーになる。指名が無効なときは自動選出へ切り替えず、後任を選び直す。

移籍には全妖精が所属村で待機していることが必要。出発時に新しい村へ所属が切り替わる。移動中の本人の初期データには `user.village_journey:{path,offsets,start,end}` が入る。時刻はUNIX秒、区間ごとの進捗比率 `offsets` は省略時にnull、移動終了後は旅程自体がnull。

移籍はプレビューの値を変えずに、同じ移籍先へ送る。例の168は固定値ではない。

```http
POST /api/villages/882e60eaa3fffff/transfer
Content-Type: application/json

{"origin_id":8,"previous_transfer":null,"cooldown_hours":168,"seconds":10,"path":["882e60eaa1fffff","882e60eaa3fffff"],"reference":"29e05f61-e868-4caa-a351-9fa4096e09db"}
```

[命名条件](../web/app/Models/Village.php) · [村旗](../web/app/Http/Controllers/Api/VillageFlagController.php) · [移籍](../web/app/Http/Controllers/Api/VillageTransferController.php)

<a id="spirit-tree"></a>
## 精霊樹

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/villages/{hex}/spirit-tree` | 設定済 | なし | `{name,level,is_home,achievements}`。所属村のみ `exp,level_start,next_exp,preferences,goal` を追加。次のレベルがなければ `next_exp:null`。 |
| `GET /api/villages/{hex}/spirit-tree/history` | 設定済 | `filter?` は `milestones`（既定）、`offerings`、`all`。自分の奉納は `mine=1`。続きは `before?` に正の整数 | `{events,next_before}`。ID降順で最大20件。次回は `next_before` を `before` に渡す。末尾はnull。 |
| `GET /api/villages/{hex}/spirit-tree/offerings` | 設定済・所属村 | なし | `{previous_transfer,enabled,exp,remaining_exp,next_milestone,goals,preferences,items,blessings:{lands,rewards}}`。各品に `item_id,code,category,source,name,rarity,available,preferred,percent,unit_exp`。奉納可能数 `available` は整数文字列。 |
| `POST /api/villages/{hex}/spirit-tree/offerings` | 設定済 15・所属村 | `reference` はUUID。`previous_transfer` と `next_milestone` は候補取得時の値。重複のない `items:[{item_id,quantity,unit_exp}]` を1〜50種類、各1〜9,999個 | `{ok:true,total_exp,tree_exp,quantity,before_level,after_level,usage:{used,capacity},blessings:{received,gifts}}` |

- **本人の功績**　`achievements` は対象村への熟練度貢献 `mastery`（pt）、奉納回数 `count`、総個数 `quantity`、奉納EXP `total_exp`。移籍後も自分の通算値を取得できる。
- **歴史**　他村では節目だけを取得できる。`mine=1` は `filter` にかかわらず自分の奉納だけを返すため、移籍後に旧村で使うと403。各行は `id,kind,importance,before_level,after_level,created_at`。節目は `level_up`（重要度2）、奉納は `offering`（重要度1）。奉納には `name,quantity,total_exp,tree_exp,items` を追加する。周囲6マス・未開村など精霊樹がないマスの詳細・歴史は404。村外からの奉納履歴の取得や新規奉納は403。
- **好み**　`preferences` は全村共通の配列で、各要素は `{item_id,code,name,rarity,category,percent,ends_at}`。対象がなければ `[]`。候補品の `percent` は通常100、好みの3品は120、特別枠の1品は150。`unit_exp` は補正済みの単価で、確認した値をそのまま渡す。
- **祝福**　`lands` は地形ごとのマス数・累計・配布済み段階。`rewards` は設定済み・未設定の全段階。奉納後に `received`（今回の祝福）と `gifts`（累計報酬）を返す。同じ受付番号の再送では抽選・付与を繰り返さない。管理用の `GET /settings/blessings` と `PUT /settings/blessings/{threshold}` はBasic認証下。更新には `{"items":[{"item_id":12,"quantity":3},{"item_id":34,"quantity":4}],"coins":100}` のように両項目を送る。最大50種類、各1〜999個、同一品目の重複不可。無償コインは0〜1,000,000枚の整数。空配列と0の組み合わせで未設定に戻す。JSONでの保存成功は `{"ok":true}`。
- **報酬の内訳**　`rewards[]` は `{threshold,items:[{item_id,name,quantity}],coins}`。`gifts[]` は達成した祝福名 `blessing` とコード `code` を加えた受取時点の明細。旧版の再送では品目ID・祝福コードを省略する。
- **成長条件**　所属村の `goal` は次の5刻みのLvで必要な `{level,target_exp,rows:[{source,rarity,required,offered}]}`、条件がなければnull。奉納画面では `next_milestone` が次の節目、`goals` は条件がある未到達の節目をLv順に返す。判定用の `source` は収穫物が `harvest`、ボス素材が `boss`。画像分類の `category` とは別。
- **成長上限**　`remaining_exp` は最高レベルまでの残りEXP。0でも `enabled:true` なら奉納できる。本人の功績に全額の `total_exp` を記録し、精霊樹には実際の増分 `tree_exp` を加算する。Lv100なら `tree_exp:0`。
- **確認と再送**　`enabled` が真のときだけ確定できる。移籍トークンの不一致、在庫不足、単価変更などで409なら候補を再取得する。通信断で結果が不明な場合は同じ `reference`、村、明細で再送する。確定済みなら以前の結果と現在の倉庫使用量を返す。別の村や明細へのUUIDの流用は409。

[詳細・歴史](../web/app/Http/Controllers/Api/SpiritTreeController.php) · [奉納処理](../web/app/Services/SpiritTreeOffering.php) · [功績と成長のルール](VILLAGE_PROGRESSION.md#tree-achievements)

<a id="fairies"></a>
## 妖精・移動

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `POST /api/characters` | 設定済 15 | `name, specialty`（1または2）、`character_id?`（正の整数） | 初期データ。IDなしは初回作成。購入後は `pending_character.id` を指定し確定する。未入村で初回作成は409、他人の枠は404。 |
| `GET /api/characters/{character}/details` | 設定済 | なし | 本人所有の確定済み妖精の詳細。該当しなければ404。 |
| `POST /api/characters/{character}/eagle-collection` | 設定済 | `reference` | **204**。駐屯中かつ空でないバッグが対象。籠持ちの大鷲を1羽消費して全量を倉庫へ。移動・遠征中、空などは409。 |
| `GET /api/characters/{character}/destinations` | 設定済 30 | `mode` は `harvest`（収穫）か `station`（駐屯） | `{hexes: string[], range: number}`。出発不可は409。満杯でも駐屯地移動は可能。 |
| `GET /api/villages/{hex}/travel` | 設定済 15 | なし | `{village_name,characters[]}`。駐屯不可は422。 |
| `POST /api/villages/{hex}/travel/{character}` | 設定済 15 | `origin_id` は数値の駐屯地ID、`seconds` は0以上の整数。`path?` は順序付き配列、`return_home?` は真偽値 | 初期データ。本人の妖精が見つからなければ404。未所属、出発地・秒数・指定経路の不一致、移動中、帰還先と所属村の不一致は409。駐屯不可・範囲外・経路なしは422。 |

### 妖精詳細の例

`GET /api/characters/12/details`

```json
{
  "id": 12, "name": "こはる", "specialty": 2, "level": 10, "avatar_url": null,
  "exp_progress_percent": 35.25, "garrison": "平地", "moving_to": null,
  "expedition_id": null, "has_eagle": true,
  "bag": {
    "weight": 40, "capacity": 127, "full": false,
    "items": [{
      "item_id": 32, "instance_id": null, "code": "mugwort", "name": "麦",
      "category": "material", "rarity": "normal", "quantity": 4, "unit_weight": 10
    }]
  }
}
```

`bag.items` の通常品は `instance_id:null`、運搬中の装備は個体ごとに1行。`has_eagle` はユーザーの未予約在庫の有無。大鷲使用後は初期データと詳細を取り直す。

### 駐屯地移動と帰還

駐屯先は実効 `is_developable` が真のマス。空き地や周囲のマスも対象で、開発不可でも収穫は可能。出発時にサーバーが経路と所要時間を再計算する。帰還時も目的地の駐屯可否を確認する。[到着処理](../web/app/Services/CharacterArrivals.php)で目的地が存在しないか駐屯不可なら、駐屯地は出発元のまま移動状態を解除する。

駐屯は現在地からの `distance` と所属村からの `home_distance` が両方とも `range` 以下（所属村への帰還を除く）。収穫は現在の駐屯地からの `distance` のみを使い、所属村の精霊樹Lv5ごとに `range` が1増える。収穫の範囲外候補は `out_of_range`。ボス討伐は距離上限を設けず、候補に `distance,range` を返さない。経路があれば `seconds`（往路）と `back`（復路）を秒単位で返す。

`GET /api/villages/{hex}/travel` の `characters[]` は各候補の `id, name, level, specialty, origin_id, steps, distance, home_distance, range, seconds, path, unavailable` を歩数順に返す。経路がない場合などは距離・時間・経路がnullになり得る。`unavailable` がnullの候補から選び、提示値をPOSTする。所属村への帰還では `return_home:true` を付けると、確認中の移籍も検出できる。

`seconds` は[進入先ごとの短縮](GAME_RULES.md#travel-discount)と妖精の速度を反映した片道秒数。収穫・討伐の往復も同じ短縮をそれぞれの進行方向に適用する。短縮率の送信は不要。駐屯移動の確認後に理解度が上がり、秒数や経路が変わった場合は409で再選択を求める。

```http
POST /api/villages/882e60eaa1fffff/travel/12
Content-Type: application/json

{"origin_id":9,"seconds":10,"path":["882e60eaa3fffff","882e60eaa1fffff"],"return_home":true}
```

[作成](../web/app/Http/Controllers/Api/CreateCharacterController.php) · [詳細と回収](../web/app/Http/Controllers/Api/CharacterDetailsController.php) · [行き先](../web/app/Http/Controllers/Api/FairyDestinationsController.php) · [駐屯地移動](../web/app/Http/Controllers/Api/CharacterTravelController.php)

<a id="bosses"></a>
## ワールドボス

共通の接頭辞は `/api/world/bosses`。設定済みユーザーが対象。時刻はUNIX秒。`{event}` は1回の出現ID。初めて開くときは地図の `ticket` を `X-Boss-Ticket` ヘッダーで送る。署名は本人と出現に紐づき、現在または直前の15分枠が有効。期限切れは地図を再取得する。派遣済みの本人は履歴から再入場できる。

| API | 条件 | 入力 | 主な成功応答 |
| --- | --- | --- | --- |
| `GET /api/world/bosses/map` | 設定済 120 | `south,north,west,east`。南北10度、東西14度以内。`north > south, east > west` が必須 | 予告・出現中の `[{id,hex,lat,lng,hp,max,name,code,preview,ticket}]` |
| `GET /api/world/bosses/active` | 設定済 30 | なし | `{now,events:[{id,name,place,hex,lat,lng,code,hp,max,starts_at,ends_at,participants}]}`。全国の開催中のみ、終了予定・開催IDの昇順。署名は含まない。 |
| `GET /api/world/bosses/history` | 設定済 | `before?` より小さいID | 本人が参加した `[{id,name,code,start,end,hp,max}]` をID降順で最大30件。未終了の `end` はnull |
| `GET /api/world/bosses/base` | 設定済 | なし | `{fairies,items}` 駐屯地での回復用 |
| `POST /api/world/bosses/base/{fairy}` | 設定済 30 | `code,revision` 回復品とHPの版 | 更新後の `{fairies,items}` |
| `GET /api/world/bosses/{event}` | 設定済 60 | `status=1` なら `fairies,items` を省略 | `{event,now,damage,draws,count,party,rewards,fairies?,items?}`。`party` は自分の派遣。`rewards` は精算前はnull |
| `GET /api/world/bosses/{event}/ranking` | 設定済 | `village=1` で村別、`offset?` | `[{name,damage,count,mine}]` 正のダメージがある参加者・村のみ、上位から最大50件 |
| `POST /api/world/bosses/{event}/sorties` | 設定済 30 | `character,reference`（再送時も同じUUID）、`limit?` は1〜9の整数、`supplies?` は効果ごとに1品、重複なしで最大4コード | `{id}` 派遣ID |
| `PATCH /api/world/bosses/{event}/sorties/{sortie}` | 設定済 30 | `revision,next` は対象派遣の版と次の定刻。`action` は `limit`（`limit` は1〜9の整数）、`heal`（`code` 必須）、`return` | `{ok:true}` |
| `GET /api/world/bosses/{event}/chat` | 設定済・派遣者 | `before?` または `after?` 発言ID | `{until,next,lines:[{id,user_id,body,sent_at,name}]}` ミュート対象を除いて最大60件を古い順に返す。終了案内は `user_id` と `name` がnull |
| `POST /api/world/bosses/{event}/chat` | 設定済 15・派遣者 | `body` 1〜100文字 | 取得と同じ形式。ワールドチャットと独立し、送信禁止は共通 |

**ボス詳細とランキングの読み方**

- 一覧の `participants` は往路・現地の妖精の所有者を重複なしで数えた現在の人数。地域の出現案内は `chat.user.{userId}` の `.boss-appeared` で `{id,name,place,hex,lat,lng}` だけを送信する。一覧と案内から地図へ移動し、現地のピンを選んで詳細へ進む。初回の詳細取得・派遣には地図の署名が必要。

- 詳細と駐屯地の `fairies[].next_recovery_at` は次の自然回復のUNIX秒。満タンまたは回復開始時刻がない場合は `null`。`status=1` では候補を省略するため、回復時には通常の詳細を再取得する。
- [詳細](../web/app/Http/Controllers/Api/BossController.php)の `count` はその開催に派遣された妖精の実数。未攻撃や帰還済みも含み、再派遣は重複して数えない。ランキングの各行の `count` はそのユーザーまたは村の実ダメージが1以上の派遣に限って数えた妖精の実数。村別は派遣ごとの出発時の所属村で集計する。
- 詳細の `damage` は本人の全派遣の累積実ダメージ。`draws` は最大HPに対して[貢献率の基準](../web/app/Services/Bosses/Battle.php)（1・3・7・15・25%）を何段階満たしたかを示す。**時間切れでも `draws` は残る**。例えば貢献率7%なら `draws:3` だが、[精算](../web/app/Services/Bosses/Settlement.php)での貢献抽選は討伐成功なら3回、時間切れなら0回。確定した獲得品は `rewards` で確認する。

`GET /map` の `preview` は出現前なら `true`。予告中も `GET /{event}` で開催時に確定した[ドロップ表](WORLD_BOSSES.md#drop-guide)を取得できる。

- `event.rules.loot` は「参加貢献ドロップ」N品、「討伐ドロップ」M品の順。各品は `id, code, name, rarity, category` を持つ。旧開催・旧履歴で `category` がない場合は `other` を使う。
- `event.rules.rates` は参加・貢献・討伐の順に並ぶ3配列（長さ N, N, M）。`rates[0][i]` と `rates[1][i]` は `loot[i]`、`rates[2][j]` は `loot[N+j]` の百分率。等級や並びは固定しない。`event.rules.terrain_bonus_percent` は本人の攻撃力と報酬に共通の地形ボーナス。派遣前は1撃の予測に1回掛け、派遣後は `party[].stats.hit` の確定値を使う。`rates` は補正後の確率で、初回派遣後は同じ開催中の補正率を固定する。

定刻の確定待ち・更新の競合は409。情報を読み直し、次回分へ自動転用しない。未参加者のチャットは403、討伐終了から6時間後は410。管理画面は `/settings/bosses`。詳しくは[運用と判定](WORLD_BOSSES.md)を参照。

#### ボス討伐の管理画面

以下は管理者専用のWebルート。Basic認証が必要で、POSTにはCSRFトークンを付ける。モーダルの送信は `Accept: application/json` を指定し、入力エラーは422の `errors` を表示する。

| メソッド・パス | 入力 | 応答 |
| --- | --- | --- |
| `GET /settings/bosses` | 任意の `code`、`status`（scheduled / preview / active / settling / won / timeout）、`q`（村名・H3 ID）、`from`・`to`（開始日、日本時間）、`page` | 開催一覧HTML。開始日時の降順で25件ずつ |
| `GET /settings/bosses/form` | `code`、任意の `template` ID、または単独の `copy` 開催ID | 未登録のフォームHTML。ボスとテンプレートの組が違う場合は404 |
| `GET /settings/bosses/cells` | `q`（村名・地形名・H3 IDの一部、1〜64文字） | `[{hex_id,name,terrain_name,latitude,longitude}]`。村名・IDの完全一致優先で最大12件。地図の色分けにはワールドと共通の保存地形を使う |
| `POST /settings/bosses/templates` | 下記の設定と `template_name`（1〜60文字、同一ボス内で一意）。`hex,start,day,hour` は省略可 | 201 `{id,name}`。開催の追加なし |
| `POST /settings/bosses` | 下記の設定 | 201 `{id}`（開催ID）。通常のフォーム送信時は一覧へリダイレクト |

設定は `code`（tomori / shio / gonta / yuki）、`hex`、`start`（YYYY-MM-DDTHH:mm）、`day`（終了日）、`hour`（0〜23）、`period`（15・30・60分）、`lead`（予告なしは0、3〜23時間または1〜7日を時間に換算）、`hp,counter,scale,hunt,gather,exp`、`drop_ids`、`rates`。ボス名・品目情報はサーバー側で決定する。

- 予約とテンプレートに共通で `drop_ids` は参加貢献・討伐の順に品目IDを並べた2配列。各1品以上。同じ表の同一IDや存在しないIDは不可。旧形式で省略した場合のみ標準の4品ずつを使う。
- `rates` は参加・貢献・討伐の順に各表と同じ品目順で指定する。0〜100%の0.1%刻み、各列合計100%。例として `drop_ids=[[21,35],[42]]`、`rates=[[99.9,0.1],[70,30],[100]]` なら、討伐ドロップは必ずID 42。

<a id="gps-harvest"></a>
## 現地収穫

状態取得・プレビュー・確定には認証、プロフィール設定、所属村の確定が必要。未所属は3つとも409。画面は `X-World-User-Id` を送る。サーバーはヘッダーがあり、ログイン中の本人と不一致なら409。測位は2回ともJSON本文に `latitude, longitude, accuracy, measured_at` を数値で送る。精度は0m超100m以内、時刻はUnixミリ秒の整数（60秒前〜30秒先）。

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/world/gps-harvest` | 設定済 60 | なし | `server_time, next_available_at, cell_available_at, drop_rates, last_result`。座標なしのため `cell_available_at` はnull。`drop_rates` は地形補正前。待機なし、初回の結果はそれぞれnull |
| `POST /api/world/gps-harvest/preview` | 設定済 20 | 測位値 | 状態取得と同じ項目に `hex_id, name, terrain_name, personal_bps, tree_bps, warehouse_full, special_items, terrain_bonus_percent` を追加。`drop_rates` は現在地と所属村による補正後。在庫や待機時間を消費しない |
| `POST /api/world/gps-harvest` | 設定済 15 | 新しい測位値と確認済みの `hex_id`、操作ごとのUUID `request_id` | 状態取得と同形式。`last_result` に村名・地形名・成功時刻・獲得品・個人と精霊樹の実増分を含む |

[現地収穫の処理](../web/app/Services/GpsHarvest.php)で解像度8のマスを計算する。測位値不備・マス変更・対象外は422、別の操作で待機中または倉庫満杯なら409、座標変換を実行できない場合は503。直近の成功と同じ受付IDの再送には保存した結果を返す。[抽選ルール](GAME_RULES.md#gps-harvest)

- `next_available_at` は全マス共通の期限（最後の成功から5分）、`cell_available_at` は照会・収穫したマスの期限（そのマスの成功から3時間）。期限切れ・未収穫はnull。両者の遅い方から収穫できる。旧記録は場所が不明のため最後の成功から3時間だけ共通制限を維持する。他のマスの期限は返さない。
- プレビューでの `special_items` は現地収穫で入手可能な独自品の `{code,name,category_code,rarity}` のみ。在庫数や抽選の重みは含まない。
- `last_result` は `name,terrain_name,harvested_at,rewards,personal_gain_bps,tree_gain_bps` を持つ。収穫確定時の所属村で地形ボーナスと精霊樹の加算先を再判定する。確定前に所属が解除された場合は付与せず、待ち時間も開始しない。

[村詳細](#map)の村独自枠には `harvest_method` を返す。通常の範囲取得の `has_village_items` はどちらかで入手可能ならtrue。村選択用の `selection=1` では常にfalse。

<a id="expeditions"></a>
## 収穫遠征

行き先の候補を取得し、選んだ妖精で遠征を作る。合同収穫への参加では一覧で見つけた遠征IDを `join` に渡して候補を絞り、参加用URLに送る。未所属のユーザーによる遠征作成・参加は409。駐屯地の変更は[妖精・移動](#fairies)を使う。

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/villages/{hex}/expeditions` | 設定済 | `join?` 合同遠征ID。同じ行き先の募集が見つからなければ404 | `{destination,terrain_name,terrain_bonus_percent,fairies,full_fairies,busy_fairies,solo_preparation_seconds,harvest_seconds,inventory}` |
| `POST /api/villages/{hex}/expeditions` | 設定済 40 | `reference, character_id, mode`（`solo` か `group`）、`title?` 最大30文字・null可、`minutes?` 合同の待機時間は1・3・5・10・15・30分、既定5分。`supplies?` | `{id}` 作成した遠征ID |
| `POST /api/expeditions/{id}/members` | 設定済 40 | `reference, character_id, supplies?` | `{id}` 参加した遠征ID |
| `PUT /api/expeditions/{id}/members/{fairy}` | 設定済 40 | `supplies` 必須。取り置きを全解除するときは `[]` | 204 |
| `DELETE /api/expeditions/{id}/members/{fairy}` | 設定済 40 | なし | 204。主催者は解散、他の参加者は離脱。 |
| `GET /api/expeditions` | 設定済 | なし | `{now,unread_count,has_older_results,trips,bosses}`。進行中の自分の遠征、募集中の合同、直近の自分の結果20件を合わせてID降順。`bosses` は自分の未帰着の討伐派遣ごとに `{character_id,event_id,name,target,route:{out,back,out_offsets?,back_offsets?,turn_offsets?,turn_from?},sent_at,arrives_at,next_at,return_started_at,returns_at}` を返す配列。`name` はボス名、`target` は出現マスのH3 ID、往復の各経路は両端を含むH3 ID配列。`out_offsets, back_offsets` は `travel_offsets` と同じ形式。`turn_offsets, turn_from` があれば、往路のマス列に対して帰りの所要時間を駐屯地側から累積した配列と、その時間配分での折り返し位置を使う。派遣内の時刻はUNIX秒。次戦がなければ `next_at`、帰還開始前は帰還開始・帰着予定の両方が null。到着前に引き返す場合は `return_started_at` まで進んだ往路を逆にたどる。 |
| `GET /api/expeditions/{id}/state` | 設定済 | なし | `{state}` 自分の遠征または合同の状態。中止済みも対象。 |
| `GET /api/expeditions/results` | 設定済 | `before` 取得済みの自分の結果のうち、帰着順で最も古い遠征のID | `{has_more,trips}` 自分の最終帰着日時、同時ならIDの降順で続き20件。 |
| `GET /api/expeditions/{id}/result` | 設定済 | なし | 遠征1件を直接返す。自分の帰着済み結果がなければ404。 |
| `PUT /api/expeditions/{id}/result/read` | 設定済 | `character_ids?` 重複なしの正整数1〜3件。省略時は自分の帰着済み妖精全員 | `{unread_count}` 残りの未読遠征数 |

### 候補と持ち込み品

- `terrain_name` は収穫先の地形名、`terrain_bonus_percent` は現在の所属村による相対増加率（同じ地形2マスなら10）。合同でも他の参加者の村とは合算しない。
- 出発可能な `fairies[]` には本人の `specialty_bonus_percent` と、本人を含む編成の `hunting_bonus_percent`（速度）・`gathering_bonus_percent`（レア以上）を百分率で返す。`drop_rates` はその妖精の通常抽選1回分の見込みで、`normal, rare, super_rare, epic` の各百分率を小数第5位まで返す。編成や所属村が変われば結果も変わる。村独自枠は別抽選。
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
| `route` | 自分が参加し往路か帰路にあるときの経路。それ以外はnull。`out, back` に `path, steps, seconds, offsets?` を持つ。`offsets` は所要時間確定後の `travel_offsets` と同じ形式。各自の歩行には `members[].route` と到着・帰着の予定時刻を優先する。 |
| `members[]` | `id` は妖精ID。`name, owner`（所有者名）、`mine, host, level, specialty, awaiting_host, departed_at, arrives_at, returns_at, settled_at, route, supplies`。個別経路は自分の未精算の妖精のみ。持ち込み品は `item_id, code, name, rarity, effect, value, quantity`。 |
| 帰着した自分の妖精に追加される項目 | `exp, rewards, unloaded_at_return`。最後の値がtrueなら帰着時に倉庫へ、falseならバッグに保管、nullなら記録なし。現在の所在を確認するには[妖精詳細](#fairies)を使う。 |
| `members[].rewards[]` | `item_id, code, name, category, rarity, quantity, village_bonus`。初収穫には `first_harvest:true`、理解度による追加分には `mastery_bonus`（`personal` または `tree`）が付く。 |

[遠征の入出力](../web/app/Http/Controllers/Api/ExpeditionController.php) · [予約判定](../web/app/Services/ExpeditionBooking.php) · [時間・抽選・経験値](HARVEST_EXPEDITIONS.md)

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
| `POST /api/workshop/crafts` | 設定済 30 | `recipe_id` 正整数、`reference`、討伐工房は表示した必要数 `expected_cost` | 204。製作後は倉庫を再取得する。必要数が変更されていたら409。 |
| `GET /api/world/harvest-collection` | 設定済 | なし | [図鑑](#collection) `{terrain,village}` |
| `POST /api/world/login-bonus` | 設定済 30 | なし | [当日のログインを記録し候補を照会](#login-bonus) |
| `POST /api/world/login-bonus/claim` | 設定済 30 | `date, offer_token, item_ids[]` | [選んだ報酬を倉庫へ付与](#login-bonus) |

### 倉庫の明細と装備の個体

`items[]` の共通項目は `key, item_id, code, name, description, rarity, category, quantity, discardable_quantity`。大きな数量を丸めないよう、数量2項目は**10進数の文字列**で返る。捨てる操作に使える数量は `discardable_quantity`。廃棄不可に設定された品目、装備中の個体、取り置き分は捨てられない。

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
### 通算ログインボーナス

`POST /api/world/login-bonus` は日本時間で当日初回だけログインを記録する。日が空いても通算日数を引き継ぐ。未受取時は候補と選択数を返し、倉庫の在庫は変更しない。個別設定がない日は既定設定（0日目）を使い、有効な候補がなければ503。

`POST /api/world/login-bonus/claim` に、照会時の `date`（YYYY-MM-DD）、`offer_token`（64文字）、`item_ids`（選んだ品目IDの整数配列）を渡す。選択数の過不足・重複・候補外は422。当日未照会・日付や提示内容の変更は409で再照会する。同じ日にすでに確定していれば元の明細を返し、再付与しない。

- 両APIで `date` は日本時間の日付、`day` は通算日数。`received` が偽なら `items` は当日の候補、`select_count` は選ぶ種類数、`rewards` は空配列。確定後は `items` と `rewards` は受取品、`offer_token` は null。`tomorrow` は次のログイン日の候補。
- 未受取の当日候補（照会応答直下の `items[]`）には、1個あたりの効果・使用条件を並べた `effects: string[]` と `description: string | null` を付ける。効果が空なら説明文を表示する。どちらも表示専用で、受取明細やカレンダーには含めない。
- `calendar[]` は当日を含む50日区切りの先頭から100日分。51日目なら51〜150日目。各要素は `day, received, items, select_count`。過去の未受取日は候補なし・選択数0。受領済みは当時の明細を返す。`items, rewards, tomorrow` の各要素は `id, code, name, category, rarity, quantity`。
- `server_now` と `next_reset_at` の差が次の確認までの時間。画面で別の50日を見ても、当日の品名は変わらない。

応答例（当日の明細を抜粋）。

```json
{
  "date": "2026-12-13",
  "day": 7,
  "received": true,
  "offer_token": null,
  "select_count": 1,
  "rewards": [
    {"id": 7, "code": "twin_harvest_bell", "name": "喜びの稲鈴", "category": "consumable", "rarity": "normal", "quantity": 1}
  ],
  "server_now": "2026-12-13T09:00:00+09:00",
  "next_reset_at": "2026-12-14T00:00:00+09:00"
}
```

[インベントリ](../web/app/Services/UserInventory.php) · [装備と製作](../web/app/Http/Controllers/Api/CharacterWeaponController.php) · [図鑑](../web/app/Services/HarvestCollection.php) · [ログイン報酬](../web/app/Services/LoginBonus.php) · [所持品の仕様](INVENTORY.md)

## ガイドの進捗・初回報酬・デイリー・贈り物

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/adventure` | 設定済 | なし | `steps` は項目名と達成フラグの組、`day` は日本日付、`rewards` は初回・帰着・奉納・未受取の配布（先頭50件）、`recipes` は討伐工房の完成品・必要数・使用可能数。 |
| `POST /api/adventure/claim` | 設定済 30 | `key` は一覧で受け取った識別子 | 204。受取済みの再送も204。未達成・別人・配布前・期限切れ・日付の違う未受取分は409。 |

運営配布では `key` が配布回ごとのUUID。追加項目は `message`、無償分の `coins`、`items[]`（`item_id, name, code, category, rarity, quantity`）、`available_at`、`expires_at`（日本時間の日時、無期限なら null）。単一品目の互換欄 `item, item_id, quantity` は0種類・複数種類で null、null、0。付与内容と個数はサーバーが再照合する。

管理用の `/settings/gifts` はBasic認証、更新はCSRF保護。GETで一覧（`state=active|done|stopped`）、`GET /settings/gifts/recipients?q=...` は候補を最大10人返す。POSTは以下のとおり。

| パス | 主な入力 |
| --- | --- |
| `/settings/gifts` | `reference`（再送用UUID）、`title, message, coins, items[{item_id,quantity}]`、`audience`（one は user_id、all は confirm_all 必須）、`mode`（now / once / weekly）。予約の `starts_at` と任意の `expires_at` は日本時間の YYYY-MM-DDTHH:mm、毎週の `last_on` は任意の YYYY-MM-DD。JSON成功時204。 |
| `/settings/gifts/templates` | `name` とタイトル・メッセージ・無償コイン・アイテム。201で `name,contents` を返す。重複名は422。 |
| `/settings/gifts/{id}/stop` | 予約や今後の繰り返しを停止し、一覧へ戻る。 |

報酬は `{key,label,item,item_id,quantity,ready,claimed}`。製作は既存の `POST /api/workshop/crafts` を使用する。遠征・GPS収穫の結果は宝箱発見時だけ報酬行に `treasure`（箱名）が付く。配置候補と次の位置は返さない。

<a id="shop"></a>
## ショップ

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/shop` | 設定済 | なし | `{balance,paid_balance,gachas,products,fairy_offer,bundles,packs,mock_payments,stripe_payments,lots:[{remaining,expires_at}],legacy_paid}` |
| `POST /api/shop/orders` | 設定済 30 | `reference, kind, code, quantity`。種類に応じて `unit_coins, quote` も必須 | 注文明細1件。Stripeで支払い可能な保留注文には checkout_url を追加。 |
| `GET /api/shop/orders/{reference}` | 設定済 | パスに注文時のUUID | 自分の注文明細1件。見つからなければ404 |
| `POST /api/shop/orders/{reference}/verify` | 設定済 12 | パスに注文時のUUID、本文不要 | 本人のStripeコイン注文だけを照合して明細を返す。対象外は404。セッションを新規作成せず、決済URLも返さない |
| `GET /api/shop/orders` | 設定済 | `kind` 必須。`topup` はコイン購入、`item` はそれ以外すべて。`page?` 1以上 | ID降順20件。`{current_page,data,per_page,next_page_url,prev_page_url,…}`。`data` が明細配列で、総件数は含まない。 |
| `POST /api/stripe/webhook` | Stripe署名 | 生のイベント本文と `Stripe-Signature` | 受理・処理済み・対象外は204。署名不正400、注文不一致409、署名鍵未設定503。 |

### 商品から注文を組み立てる

`balance` は総残高、`paid_balance` は有料ガチャに使える残高。`code` は文字列100文字以内。`quantity` は1〜2147483647の整数で、種類ごとに次の制約がある。`unit_coins` は1以上の整数。`quote` は対象商品の一覧応答にある64文字の値をそのまま渡す。

| `kind` | `code` の参照先 | `quantity` | `unit_coins` | 注意点 |
| --- | --- | --- | --- | --- |
| `topup` | `packs[].code` | 1 | 省略 | Stripeは `amount_jpy` と `bonus_coins` を照合する。支払いを確認するまで pending。販売停止中は503。 |
| `item` | `products[].code` | 個数 | `price` | 通常購入 |
| `bulk` | `products[].code` | **実際の個数**。`bulk_offer.size` の倍数 | **単品の `price`** | `bulk_offer` がある品のみ。10個ごとに9個分の支払い。 |
| `fairy` | `fairy_offer.code` | 1 | `fairy_offer.price` | 購入した枠の妖精作成は[妖精・移動](#fairies)を参照。 |
| `bundle` | `bundles[].code` | 1 | `price` | `quote` 必須。期間とユーザーごとの残り回数を再判定。 |
| `gacha` | `gachas[].code` | 1か10 | 1回の `price` | `quote` 必須。10連は9回分。有料残高のみ使用。 |

一覧で参照できる主な値は次のとおり。

- `products[]` は `id, code, name, description, category, rarity, price, filter, weapon, boss_effect, image, owned_quantity, bulk_offer`。まとめ買いがあるときの `bulk_offer` は `{size,regular_price,price}`。`regular_price` とその隣の `price` はそれぞれ1セットの通常総額と割引総額。
- [ボス討伐用品](SHOP.md#boss-supplies)は `category=consumable`、`filter=boss`。`boss_effect` は単品・まとめ買い共通の1個あたりの効果（例「攻撃回数＋2回」）。対象外の商品は null。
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

決済から戻ったときの明細がStripeの保留注文なら、`verify` を呼ぶ。保存済みのセッションで支払いを確認し、通知と同じ処理で一度だけ付与する。`can_resume` が真の場合だけ同じ注文の支払いを再開できる。未払いで開いているセッション、またはセッション番号が未保存で注文から23時間未満のときが対象。決済を再開するには本人の操作で元の注文を同じ番号で再送する。

- セットの `bundle_details` は `contents, note, quote`、ガチャの `gacha_details` は `quote, prizes, wins`。`wins` は当選順の品目ID配列で重複し得る。
- 妖精の購入と単一注文の再照会では、未作成枠があれば `pending_character:{id,slot}`、なければnull。履歴にはこの追加項目はない。
- 同じ注文を同じ `reference` で再送すると既存の明細を返す。内容の異なる使い回しは409。価格変更、残高不足、在庫上限などは422。変更後の条件を確認してから新たに注文する。

[注文API](../web/app/Http/Controllers/Api/ShopController.php) · [決済](../web/app/Services/ShopCheckout.php) · [商品仕様](SHOP.md)

<a id="chat"></a>
## チャット

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/chat/messages` | 公開 | 任意の `filter` は `all`（既定）・`village`・`plaza`・`direct`・`global`・`normal`。交流は `village_id`（村の中心）、個人は `user_id`（相手）で絞れる。不正値は422 | `{messages,village_id,unread_direct_ids}`。閲覧権限・ミュート・指定タブで絞ってから最新50件をID昇順で返す。個人は本人の送受信を合わせる。ゲストは全体のみ。通常は送信時に閲覧資格があった人だけ。未読IDはどのタブでも個人の最新50件に含まれる自分宛の未読分。所属村なしは `village_id:null`。 |
| `GET /api/chat/rooms` | 設定済 60 | 任意の `history=1` で参加中の討伐の直近50件も取得 | `{user_id,now,village_id,plazas,bosses,boss_messages,hidden,latest,reads}`。時刻はUnix秒。[部屋と絞り込み](#chat-rooms) |
| `PUT /api/chat/preferences` | 設定済 60 | `room,hidden`（真偽値）。初回移行時だけ `initial`（非表示の部屋キー配列） | `{hidden}`。アカウント単位の表示設定。`X-World-User-Id` が本人と異なれば409。 |
| `PUT /api/chat/rooms/read` | 設定済 90 | `room`（`village:12`、`plaza:12`、`boss:34` 等）、`message_id`（正整数） | `{message_id}`。その部屋で読める他者の発言まで既読。古い位置への更新は無視し、対象外は403。`X-World-User-Id` が本人と異なれば409。 |
| `POST /api/chat/reactions/query` | 設定済 120 | `chat?`、`boss?`（各100件以内の重複しない正整数の発言ID配列） | `{chat,boss}`。発言IDをキーとする[リアクション集計](#chat-reactions)。 |
| `PUT /api/chat/reactions` | 設定済 30 | `source`（`chat` または `boss`）、`message_id`（正整数）、`reaction`（種類またはnull） | `{counts,mine}`。現在読める発言だけを更新。茶禁を適用する。 |
| `GET /api/chat/recipient` | 設定済 60 | `text_id` 半角英数字・`_`・`-` の3〜255文字。先頭の `@` は含めない | `{recipient:{id,name,text_id}}`。自分や見つからない相手は422。 |
| `PUT /api/chat/location` | 設定済 30 | `location_id`（画面ごとのUUID）、`cell`（解像度8のH3セル） | 204。通常の現在地を更新。最後の登録から75秒で失効。 |
| `DELETE /api/chat/location` | 設定済 30 | `location_id`（登録時のUUID） | 204。本人の一致する登録を解除。 |
| `POST /api/chat/send` | 設定済 15 | `type, message`（本文1〜100文字）と下表の追加項目 | **201** `{message: メッセージ1件}` |
| `PUT /api/chat/messages/read` | 設定済 | `ids` メッセージIDの配列、正整数1〜200件 | `{"ok":true}`。ミュート中の発言者を除き、自分宛ての未読DMを既読にし、未読メールの送信予定を解除。 |

送信時は文字列、応答は数値で種類を表す。宛先は**ユーザー**。本文中の記号や妖精名から送り先を推測しない。

| 送信時の `type` | 応答の `type` | 追加項目と条件 |
| --- | --- | --- |
| `village` | 2 | 画面で開いた所属村の `village_id` が必須。送信時の所属と違えば409、未所属なら422。任意の `mention_user_id` は自分以外の同村の1人。村と交流は応答・履歴・配信に `village_id` を含める。 |
| `plaza` | 9 | `village_id`（広場の村の中心ID）が必須。所属または妖精の駐屯を保存時に再確認。不一致は422。 |
| `global` | 3 | 追加なし。 |
| `direct` | 4 | `recipient_text_id, recipient_user_id` の両方が必要。公開IDと相手の数値IDが一致しなければ422。 |
| `normal` | 1 | `location_id` 必須。送信者の現在地を含め5マス先までで通常に参加中の人と本人に届く。 |

個人宛ての2項目は `direct` だけに指定する。`normal` には現在地登録で使用した `location_id` を指定する。未登録・期限切れ・ID不一致は422。`origin_h3` による送信は受け付けない。旧区分5〜8は配信・履歴の対象外。

`/api/chat/location` は更新・解除ともにJSON本文と `X-World-User-Id` ヘッダー（ログイン中のユーザーID）が必要。アカウントの不一致は409。更新・解除で毎分30回の枠を共有する。直近の登録のみ有効。測位結果の緯度・経度は送らず、セルIDはチャット本文、受信データ、履歴へ記録しない。

<a id="chat-rooms"></a>
### メインチャットの部屋と絞り込み

- `messages` の `all` と `direct` は、個人の直近50件の相手を `direct_partners: [{id,name,text_id}]` で返す。相手で絞っても候補と未読は全相手が対象。相手を開いて受信行が見えたときだけ `messages/read` に送る。
- `rooms` の `plazas[]` は `village_id,name,is_home,stationed_count`。中心と周囲の駐屯数を合算する。所属村の広場と村民限定の履歴は別。`bosses[]` は開催ID、名前、場所、マス、開始・終了予定のほか `next`（次回戦闘）と `until`（終了後の閉室時刻）を返す。集計中は一覧に部屋を残し、発言と履歴取得を一時停止する。
- 表示設定の `hidden` は部屋キーの配列。初期値は `global` と `normal` を除外し、未保存ならAPIはnullを返す。`initial` は既存設定を上書きしない。通常は `room` に `village`、`normal`、`global`、`plaza:12`、`direct:34`、`boss:56` のいずれか1つを指定する。`hidden=true` で「すべて」と縮小欄から外す。
- 非表示は最大200件。履歴取得の `hidden` は任意のカンマ区切り。`messages?filter=all` には討伐以外の部屋キーを、`rooms?history=1` には討伐の開催IDを指定する。非表示の会話を50件の抽出前に除く。選択候補・参加権限・未読には影響しない。
- `latest` と `reads` は部屋ごとの他者の最新発言IDと既読位置。既読のキーは村も中心ID付きで、`village:12` と `plaza:12` は別。`latest` が `reads` を超えたら未読。発言・既読のない部屋の省略値は0。本人の `chat.user.{id}` に `.chat-rooms-changed` が届いたら、参加先と表示設定を再取得する。
- 討伐の発言は[開催別のAPI](#bosses)で読み書きする。`boss_messages[]` と本人の `chat.user.{id}` の `.boss-chat-message` は `id,event_id,user_id,name,body,sent_at`。発言者のないシステム行も含む。配信には `until` も付く。地域限定の出現案内 `.boss-appeared` とは別に扱う。

### 村民へのメンション

`POST /api/chat/send` に `{"type":"village","village_id":12,"mention_user_id":34,"message":"今夜の奉納をお願いできますか？"}` を送ると、応答・履歴・配信に `mention:{id,name}` が加わる。名前は送信時のもの。対象が移籍済み、自分自身、村以外の発言に宛名を指定した場合は422。本文中の `@` は宛名として解釈しない。村民全員への発言なので、個人の未読やメールは発生しない。

<a id="chat-reactions"></a>
### リアクション

絵文字は `like`（👍）、`thanks`（🙏）、`cheer`（🔥）、`laugh`（😄）、`wow`（✨）、`leaf`（🌱）。同じ発言に1人1種類で、別の値なら変更、nullなら解除。同じ値の再送で反転しない。集計例は `{"chat":{"801":{"counts":{"thanks":2},"mine":"thanks"}},"boss":{}}`。反応ゼロや閲覧対象外の行は一括照会の結果から省く。システム行への操作は422。

`.chat-reaction-changed` の内容は `{source,message_id}`。全体は `chat.global`、ほかは閲覧権限を確認した本人のチャンネルから受け取る。表示中の行だけまとめて再照会する。[部屋と既読](../web/app/Http/Controllers/Api/ChatRoomController.php)・[リアクション](../web/app/Http/Controllers/Api/ChatReactionController.php)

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
    "sender_avatar_url": null,
    "sender_user_text_id": "sample-a",
    "recipient_user_id": 102,
    "recipient_user_name": "みどり",
    "recipient_avatar_url": null,
    "recipient_user_text_id": "sample-b",
    "message": "一緒に収穫しませんか？",
    "created_at": "2026-12-13T10:20:00+09:00"
  }
}
```

履歴の `messages[]` も内側のオブジェクトと同じ形。画像はユーザーのプロフィール画像。全体発言の送信者画像と個人宛て以外の受信者画像はnull。個人宛て以外は受信者欄がnullになり得る。受信者が読んだら `PUT /api/chat/messages/read` に `{"ids":[801]}` を送る。通知一覧の既読APIとは別に扱う。

[送信の入力規則](../web/app/Http/Requests/Api/StoreChatMessageRequest.php) · [履歴と送信](../web/app/Http/Controllers/Api/ChatController.php) · [応答の組み立て](../web/app/Models/ChatMessage.php)

<a id="social"></a>
## 交流とお知らせ

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /api/world/users/{user}` | 設定済 | なし | 村民手帳のユーザー情報（公開の `bio` を含む）・フォロー情報・所属村・記録・妖精を1オブジェクトで返す |
| `GET /api/world/users/{user}/hunting-grounds` | 設定済 60 | `source` 任意 | `{grounds:[{hex_id,mastered}]}`。`fairy` は妖精、`gps` は本人のGPS収穫（他人への照会は403）。省略時は本人は全収穫先、他人は妖精の収穫実績がある狩場のみ。個人熟練度が100%なら `mastered` は true。個別の熟練度・回数は返さない。 |
| `GET /api/world/users/{user}/connections` | 設定済 | `list` は `following` または `followers`。`before?` 正整数のユーザーID | `{members,has_more}` ユーザーID降順30人。各要素は下記のユーザー情報。 |
| `PUT /api/world/users/{user}/follow` | 設定済 60 | なし | `{following,followers,is_following}`。初めてフォローしたときだけ相手に通知。 |
| `DELETE /api/world/users/{user}/follow` | 設定済 60 | なし | `{following,followers,is_following}`。フォロー解除。 |
| `GET /api/world/mutes` | 設定済 | なし | `{users:[{id,name,text_id,avatar_url}]}`。自分がミュート中の相手を登録日時の新しい順に返す。 |
| `PUT /api/world/users/{user}/mute` | 設定済 60 | なし | `{ok:true,user:{id,name,text_id,avatar_url}}`。片方向にミュートし、相手からの未読DMのメール予約を取り消す。 |
| `DELETE /api/world/users/{user}/mute` | 設定済 60 | なし | `{ok:true,user:{id,name,text_id,avatar_url}}`。ミュート解除。取り消したメール予約は復元しない。 |
| `POST /api/world/users/{user}/reports` | 設定済 10 | `reason, source, message_id?, details?`。[通報の入力](#report-input) | `{"ok":true}`。新規は201、重複は200。 |
| `GET /api/world/notifications` | 設定済 | `before?` 正整数の通知ID | `{notices,has_more}` 通知ID降順30件 |
| `GET /api/world/notifications/unread` | 設定済 | なし | `{unread_count}` |
| `PUT /api/world/notifications/read` | 設定済 | `ids` 重複しない正整数の通知IDを1〜30件 | `{unread_count}` |
| `PUT /api/world/notifications/read-all` | 設定済 | なし | `{read_at,unread_count}` 全件既読処理の時刻と残りの未読数 |

<a id="report-input"></a>

### 通報の入力

- `reason` は `abuse`（暴言・誹謗中傷）、`spam`（迷惑行為・連続投稿）、`profile`（不適切な名前・画像・自己紹介）、`solicitation`（出会い目的・勧誘）、`cheating`（不正行為）、`other`（その他）。`details` は任意の補足で1,000文字以内。
- `source` は `profile`（プロフィール）、`chat`（ワールドチャットの発言）、`boss`（討伐チャットの発言）。プロフィールは `message_id` を省略する。発言では照合用に正整数の `message_id` を渡す。発言本文は送らず、通報に本文や発言IDは保存しない。
- 自分へのミュート・通報は422。対象者と発言者が違う場合や、発言の閲覧条件を満たさない場合も422。ミュート中でも、閲覧資格があれば発言を通報できる。
- 通報者・対象者・対象種別・理由・補足がすべて同じ未対応の通報があれば重複扱いにする。旧形式の発言ID付き通報とは区別する。[通報の処理](../web/app/Http/Controllers/Api/UserModerationController.php)・[発言の照合](../web/app/Services/ReportEvidence.php)

### 村民手帳の応答

- ユーザー情報は `id, name, text_id, avatar_url, bio`。自己紹介が未設定なら `bio` はnull。フォロー一覧には含めない。`following, followers` は対象者のフォロー数・フォロワー数。`is_following` は閲覧者が対象者をフォロー中かどうか。自分をフォローする操作は422。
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

[フォロー](../web/app/Http/Controllers/Api/UserFollowController.php) · [探索実績](../web/app/Services/ResidentRecord.php) · [通知API](../web/app/Http/Controllers/Api/WorldNotificationController.php) · [通知の内容](../web/app/Models/Notification.php)

<a id="admin"></a>
## 管理用API

`/settings/api` は [管理ルート](../web/routes/settings.php) に掲載。管理画面のHTMLやフォームの遷移は対象外。[管理用の認証](../web/app/Http/Middleware/AuthenticateSettings.php)が必要で、未認証時は401のテキスト応答、認証情報未設定時は503。更新時はWebのCSRFトークンも送る。

| API | 条件 | 入力 | 成功応答 |
| --- | --- | --- | --- |
| `GET /settings/api/villages` | 管理 | なし | [登録マス全件](#map)の各要素に中心・周囲の判定と上書き値、保護状態を追加した配列 |
| `PATCH /settings/api/villages/{hex}/developability` | 管理 | `is_developable` または `is_territory_eligible` のいずれか1項目（真偽値/null） | `hex_id, terrain_code, terrain_name, terrain_color` と下記の設定値 |
| `PATCH /settings/api/terrains/{terrain}/territory` | 管理 | 地形コードをパスに指定。新しい `is_territory_eligible` と変更前の `expected_is_territory_eligible`（両方とも真偽値） | `{code,name,is_developable,is_territory_eligible,settlement_locked}`。ほかの操作で既定値が変わった場合や、既存村の周囲が不可になる場合は409。 |
| `POST /settings/api/villages` | 管理 | `mode, prefecture_id, terrain_code, villages, neighbors?` | 更新後の管理用の登録村全件 |

- `is_developable` は中心、`is_territory_eligible` は周囲の実効値。各キーに `terrain_` を付けた値が地形の既定値、末尾に `_override` を付けた値がマスの個別設定。個別設定にnullか地形と同じ値を送ると、その項目だけ地形を継承する。
- [村に含められない6地形](ARCHITECTURE.md#fantasy-terrains)は `settlement_locked=true`。マスのPATCHで中心・周囲を許可する操作と、地形のPATCHで周囲を許可する操作はいずれも409。一括保存でこの6地形に変更すると、マスの通行・中心・周囲の個別設定をすべてnullに戻す。
- `territory_role` は中心 `center`、周囲 `surrounding`、未占有null。`disable_reason` は村人・駐屯中の妖精・開村済みの中心を保護する理由。周囲として使われているマスは、周囲不可に変更できない。
- マスのPATCHと一括保存（`mode: save`）は保存時にも判定する。中心・周囲の保護条件に反する変更なら409を返し、`message` に該当のH3セルIDと理由を含める。保護された土地でも、条件を維持する変更は可能。一括保存の拒否時は新規登録や隣接関係を含めて全件中止する。[判定範囲（U-030）](DECISIONS.md#village-disable)
- 一括操作の `mode` は `save` または `delete`。`prefecture_id` は既存の整数ID、`terrain_code` は既存の地形コード。`villages` は1件以上で、各要素は `hex_id`（32文字以内）、`latitude, longitude`（数値）。削除時にもこれらの入力が必要。
- `save` はH3ごとに登録・更新する。`neighbors` は任意で `[[起点H3,隣接H3],…]`。各文字列は32文字以内。対象内の起点と存在する別の村の組を双方向に登録する。**`delete` は村と関係する隣接情報を削除する**。 開村済みの中心・周囲を含む削除は409。

[地図の取得と管理用更新処理](../web/app/Http/Controllers/Api/VillageController.php)

<a id="maintenance"></a>
## 更新方法

1. [ゲームルート](../web/routes/api.php) と [管理ルート](../web/routes/settings.php) を変更したら、プロジェクト直下のPHP実行環境で登録内容を確認する。
2. `php artisan test --filter=ApiReferenceTest` でメソッドとパスの過不足・重複を照合する。入力・権限・応答の変更は次の手順で別途確認する。表示上の `GET|HEAD` はGET 1件、`PUT|DELETE` などは各メソッド1件ずつと数える。URLの `{village:hex_id}` は本書で `{hex}` とする。
3. 認証・回数制限、入力規則、コントローラとサービスが組み立てるJSON、モデルの公開項目、フロントの受け取りを確認し、表と例を一緒に更新する。特に `null` とキーの省略、204の空応答を区別する。
4. 本書の例は仕様を読むためのサンプル。購入・付与・削除などを伴う動作確認はテスト環境のデータで行う。

```sh
php artisan route:list --path=api -v
php artisan route:list --json
```

リアルタイム配信先は [チャンネル定義](../web/routes/channels.php)、画面の全体構成は [技術構成](ARCHITECTURE.md) を参照。
