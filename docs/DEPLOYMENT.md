# Web 版の配置切り替え

## Windows と Docker Desktop

既存の `D:\data\git\docker\hivee-g.com\docker-compose.yml` を [compose.yaml](../compose.yaml) から読み込む。別の場所にある場合は PowerShell で `$env:HIVEE_DOCKER_DIR` に既存の Compose ファイルがあるディレクトリを指定する。

初回は PowerShell で以下を実行する。旧環境とプロジェクト名・ネットワーク・Redis ボリュームを共有する。外部の旧 YAML だけで起動するとマウントが元に戻るので、一括起動やブックマークにも新しいファイルを指定する。

```powershell
# パスはリポジトリ直下の compose.yaml を指定する。
$f = '\\wsl.localhost\Ubuntu\var\www\hivee-g.com\compose.yaml'
docker compose -f $f config --quiet
if ($LASTEXITCODE -ne 0) { throw 'Docker 設定を確認してください' }
docker compose -f $f stop vite cron horizon reverb web php
if ($LASTEXITCODE -ne 0) { throw '既存コンテナの停止を確認してください' }
# 旧 node_modules は残し、Linux 用の依存を web/ に用意する。
docker compose -f $f run --rm --no-deps php sh -ec 'test -f .env && test -f vendor/autoload.php && (test -x node_modules/.bin/vite || npm ci)'
if ($LASTEXITCODE -ne 0) { throw 'web/.env、vendor、npm の実行結果を確認してください' }
docker compose -f $f up -d
docker compose -f $f ps
docker compose -f $f exec -T php php artisan about --only=environment
```

2回目以降は同じ `$f` で `docker compose -f $f up -d` を使う。停止は `docker compose -f $f stop`。ローカルの [ゲーム画面](https://local.hivee-g.com:8081/) と管理画面、Vite、画像、WebSocket が利用できることを確認する。

ホストの `web/` がコンテナ内の `/data/hivee-g.com` に対応する。コンテナの作業場所、Nginx の公開先、cron の Artisan パスは従来通り。PHP コンテナからは `/data/docs`、`/data/AGENTS.md`、`/data/README.md` を読み取り専用で参照できる。

## 本番の事前調査

SSH 接続後、実際に稼働している Hivee のリポジトリで確認する。次のコマンドは変更を加えない。秘密情報や .env の中身は共有しない。

```bash
# 本番で使われている配置とリビジョンを特定する。
pwd
git status --short --branch
git rev-parse HEAD
ls -ld .env storage public/storage public/game-data/terrain vendor public/build
readlink -f public/storage
df -h .
sudo grep -RIl 'hivee-g.com' /etc/nginx /etc/apache2 /etc/supervisor /etc/systemd/system /etc/cron.d /etc/crontab 2>/dev/null
crontab -l 2>/dev/null | grep -c 'hivee-g.com'
sudo crontab -l 2>/dev/null | grep -c 'hivee-g.com'
```

## 本番切り替え

本番サーバーのソフトウェア、ユーザー、配置は事前調査で確定する。旧公開先が稼働中のディレクトリで直接 pull すると `public/index.php` が先に移動してしまう。別のリリースディレクトリで準備してから切り替える。

1. 本番のコミット、稼働中の設定、タイマーやワーカーの名前、所有者を記録する。DB、設定、アップロード、地形データのバックアップと復元方法を確認する。対象コミットとの差分に別の機能変更があれば切り分ける。
2. リポジトリ直下で `git fetch origin main` を実行し、対象のコミットを確認する。`git worktree add --detach <新しい配置先> <確認したコミット>` で公開領域外に展開する。既存のリリース管理があればその手順を優先する。
3. 下表に沿って本番固有のファイル・永続データを引き継ぐ。設定ファイルとデータは旧版への切り戻し後も使えるようにする。ストレージを共有する場合は旧版と同じ実体を指すことを確認する。書き込み中のデータをコピーする場合は停止後に最終同期する。
4. 新配置の `web/` で `composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction` を実行する。`public/storage` が未作成の場合は `php artisan storage:link` を実行する。古い絶対パスや開発用の `public/hot` が残っていないこと、`public/build/manifest.json` と参照先があることを確認する。配布済みのビルドを使う場合、今回の移動のみで再ビルドは不要。
5. 新しい `web/` から `php artisan about --only=environment` と `php artisan migrate:status` で本番環境と差分を確認する。配置変更自体に DB 変更や APP_KEY 再発行は不要。設定キャッシュは旧配置からコピーせず、運用に合わせて新しいパスで再生成する。
6. Hivee のスケジューラと常駐処理を停止し、必要に応じてメンテナンス表示に切り替える。フロントと管理画面の公開先、PHP-FPM のスクリプトパス、ジョブの起動先を変更する。Nginx なら `sudo nginx -t` 成功後に reload する。対象の PHP-FPM、Horizon、Reverb、スケジューラを新しい配置で再開する。別サービスを一括停止したり、旧版と新版のジョブを二重起動したりしない。
7. メンテナンス解除後に `curl -fsS -o /dev/null -w '%{http_code}\n' https://hivee-g.com/up` とトップ画面、管理画面、ログイン、地図、アップロード画像、チャット、キュー、定期処理、エラーログを確認する。旧版は動作確認が完了するまで保持する。

| 確認先 | 旧配置 | 新配置 |
| --- | --- | --- |
| フロントと管理の公開先 | `public/` | `web/public/` |
| Laravel の設定と保存先 | `.env`、`storage/` | `web/.env`、`web/storage/` |
| 画像の公開リンク | `public/storage` | `web/public/storage` → 新配置で使用する `storage/app/public` |
| 地形配信 | `public/game-data/terrain/` | `web/public/game-data/terrain/` |
| cron、Supervisor、systemd | `artisan` | `web/artisan`、作業ディレクトリも `web/` |
| デプロイとバックアップ | リポジトリ直下 | Git は直下、Composer・Artisan・npm は `web/` |

障害時は新しいジョブを止め、旧版の公開先・常駐設定・スケジューラを復元して設定を検査し、再読み込みする。永続データは最新の実体を参照し、旧版で同じ疎通確認を行う。
