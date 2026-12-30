# Hivee

現実の地図にH3の六角マスを重ね、妖精と素材を集め、仲間と村の精霊樹を育てるゲームです。

## リポジトリ構成

| ディレクトリ | 管理するもの |
| --- | --- |
| [web/](web/) | Laravel、API、React、管理画面、静的素材、テスト |
| [ios/](ios/) | iOS アプリの開発用。プロジェクトは未作成 |
| [android/](android/) | Android アプリの開発用。プロジェクトは未作成 |
| [docs/](docs/) | ゲーム仕様、API、設計、運用手順 |

Composer・Artisan・npm は `web/` で実行します。Windows の既存 Docker 環境ではリポジトリ直下の [compose.yaml](compose.yaml) を使います。初回の切り替えは [Docker と本番環境の移行手順](docs/DEPLOYMENT.md) を参照してください。

## 目的から探す

| 知りたいこと | 資料 |
| --- | --- |
| 最初の遊び方、所属村と駐屯地の違い | [ゲーム概要](docs/GAME_SPEC.md) |
| 移動・報酬・成長の条件と数値 | [ゲームルール](docs/GAME_RULES.md) |
| 38地形の収穫品と初期マスタ | [狩猟・採集の6枠](docs/terrain_resources_proposal.md)・[共通エピック](docs/TERRAIN_EPICS.md) |
| 遠征の合流・帰着、現地での採集 | [収穫遠征](docs/HARVEST_EXPEDITIONS.md)・[現地収穫](docs/GAME_RULES.md#gps-harvest) |
| ボスの出現設定、定時戦闘、報酬の精算 | [ワールドボス](docs/WORLD_BOSSES.md) |
| 倉庫・装備・村独自品、購入・取引 | [持ち物](docs/INVENTORY.md)・[ショップ](docs/SHOP.md) |
| 村民手帳・熟練度・精霊樹・奉納・交流 | [村の成長と交流](docs/VILLAGE_PROGRESSION.md) |
| 処理の流れ、コードの場所、HTTPの入出力 | [アーキテクチャ](docs/ARCHITECTURE.md)・[API一覧](docs/API.md) |
| DBの構成と定義を確認する手順 | [DBと整合性](docs/ARCHITECTURE.md#database)・[DDL](web/database/schema/current_schema.sql) |
| 決定の理由、保留中の案、残っている作業 | [決定事項](docs/DECISIONS.md)・[ロードマップ](docs/ROADMAP.md) |
| 変更後の仕様と実装の差、再確認する条件 | [整合性点検](docs/CONSISTENCY_REVIEW.md) |

開発時は[開発ガイド](AGENTS.md)と[検証手順](docs/ARCHITECTURE.md#verification)を参照してください。

[デザイン検討用の見本](docs/design-previews)には試作時の画面や架空の数値を含みます。現在の挙動は各機能の資料と、そこからリンクしている実装で確認できます。
