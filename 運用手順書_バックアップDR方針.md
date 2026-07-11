# バックアップ・災害復旧（DR）方針

最終更新: 2026-07-12
対象プロジェクト: `msp-zabbix`（GCP）

## 目的

本サービスが依存する永続データ（Zabbix ServerのDB、顧客ポータルのDB、各VMの状態）について、現状のバックアップ設定を棚卸しし、災害・誤操作・機器故障時の復旧方針を明文化する。

---

## 現状のバックアップ設定（2026-07-12時点、`gcloud`で確認済み）

### 1. `msp-customer-portal-db`（Cloud SQL, PostgreSQL）

顧客ポータルの顧客アカウント・ホストグループ対応・パスワードリセットトークン等を保持する。

- **自動バックアップ**: 有効
- **保持世代数**: 7世代
- **実行時刻**: 毎日 18:00
- **トランザクションログ保持**: 7日間（ポイントインタイムリカバリ＝PITR可能。障害発生の数分前など、任意の時点への復元ができる）

確認コマンド:
```bash
gcloud sql instances describe msp-customer-portal-db --format="yaml(settings.backupConfiguration)"
```

**評価**: Cloud SQLの標準機能により適切に設定済み。追加対応は不要（既定のまま）。

### 2. `zabbix-server`（GCE VM、自己管理PostgreSQL）

Zabbix Server本体のDB（監視データ・トリガー・ホスト設定等）は、Cloud SQLではなくVM上で自己管理されているPostgreSQLで運用されている（`運用手順書_zabbix-server_DBパスワードローテーション.md`参照）。

- **バックアップ方式**: VMディスクの自動スナップショット（`default-schedule-1`ポリシー）
- **実行時刻**: 毎日 17:00
- **保持期間**: 14日間
- **重要な制約**: `guestFlush: false`（**クラッシュコンシステント**なスナップショット。PostgreSQLのアプリケーションレベルの整合性は保証されない。リストア後はPostgreSQLの通常のクラッシュリカバリ（WALリプレイ）に委ねる形になり、理論上は最後のチェックポイント以降の直近データが失われる可能性がある）

確認コマンド:
```bash
gcloud compute disks describe zabbix-server --zone=asia-northeast1-a --format="yaml(resourcePolicies)"
gcloud compute resource-policies describe default-schedule-1 --region=asia-northeast1 --format="yaml(snapshotSchedulePolicy)"
```

**評価**: ディスクレベルのバックアップは存在するが、DB専用のバックアップ（`pg_dump`等）は別途無い。監視データという性質上、数分〜十数分程度のデータ欠損は許容範囲と考えられるが、**リストア手順自体は未検証**（下記「未実施事項」参照）。

### 3. `msp-frontend-server`（GCE VM）

月次報告書ツール（`atlib_monthly_report.html`他）、`api-bridge.php`、nginx設定等をホストする。`/opt/atlib-msp-dev`はgitリポジトリのsparse-checkoutのため、コード自体はGitHub側に本体がある（VM側の状態はいつでも`git clone`で再現可能）。VM固有の状態（nginx設定、Let's Encrypt証明書等）はリポジトリ管理外。

- **バックアップ方式**: VMディスクの自動スナップショット（`default-schedule-1`ポリシー、zabbix-serverと共通）
- **実行時刻・保持期間**: 上記2と同じ（毎日17:00、14日保持）

**評価**: コード資産はGitHubにあるため実質的な問題は小さいが、nginx設定・証明書等のVM固有設定はディスクスナップショットのみが復旧手段。

### 4. `msp-customer-portal`（Cloud Run）

コンテナイメージはソースからその都度ビルドされ、コード本体はGitHubにある（`gcloud run deploy --source=.`）ため、Cloud Run自体に「バックアップ」という概念は不要（再デプロイで復元可能）。環境変数・シークレット参照等の設定はサービス定義に含まれ、Cloud Run側で保持される。

**評価**: 追加対応不要。

---

## 死活監視（関連事項）

上記バックアップとは別に、`msp-customer-portal`および`topology.zabbix.atlib.jp`が実際にダウンしたことに気づく仕組みが無かったため、2026-07-12にGCP Cloud Monitoringの**Uptime Check**を新設した。

- 監視対象: `https://msp-customer-portal-135863453696.asia-northeast1.run.app/healthz/`、`https://topology.zabbix.atlib.jp/healthz`
- チェック間隔: 5分
- 通知先: メール通知チャネル「atLIB Ops Alert (Yoshihisa)」（`yoshihisa.hagisaka@atlib.jp`）
- アラートポリシー: `Portal and Topology Uptime Failure`（いずれかのチェックが失敗したら通知）

> **既知の誤検知（2026-07-11発生・解消済み）**: `msp-customer-portal`（Cloud Run）側で「Uptime Monitoring fired」のアラートが発報したが、実際にはアプリは正常稼働していた。原因はCloud Runのプラットフォーム層が、末尾スラッシュなしの完全一致パス`/healthz`へのGETリクエストをアプリに届く前に横取りし、独自の404を返す挙動（`/healthz/`とスラッシュを付ける、または他のパス名にすると発生しない）。`msp-customer-portal healthz`のUptime Check設定の`httpCheck.path`を`/healthz`→`/healthz/`に変更して解消した（`topology.zabbix.atlib.jp`側はnginx配信のため対象外・問題なし）。同種のアラートが再発した場合は、まずアプリ自体が生きているか（`/`や`/login.html`等の別パスで確認）を先に疑うこと。

確認コマンド:
```bash
gcloud monitoring uptime list-configs --format="table(displayName,name)"
```

Cloud Consoleでの確認: [Monitoring > Uptime checks](https://console.cloud.google.com/monitoring/uptime?project=msp-zabbix) / [Monitoring > Alerting](https://console.cloud.google.com/monitoring/alerting?project=msp-zabbix)

---

## 未実施事項・今後の推奨対応

- **実際のリストア訓練が未実施**：Cloud SQLの自動バックアップ・VMディスクスナップショットともに「設定は存在する」ことは確認したが、実際に復元して正常に起動するかは検証していない。特にzabbix-serverはクラッシュコンシステントなスナップショットのため、復元後にPostgreSQLが正常起動するかを一度確認しておくことを推奨する（別インスタンスへの復元テストなど、本番に影響しない方法で実施）。
- **zabbix-serverのDB専用バックアップの検討**：ディスクスナップショットに加えて、`pg_dump`による論理バックアップを定期取得しGCSに保管する等の追加対策を検討する余地がある（ディスク破損以外の要因、例えば誤ったDDL実行等からの復旧に有効）。
- **RTO/RPOの目標値が未設定**：「障害発生からどれくらいの時間で復旧すべきか（RTO）」「どれくらいのデータ欠損まで許容するか（RPO）」の具体的な目標値が事業判断として未確定。現状のバックアップ設定（日次・14日保持）が事業要件に対して十分かどうかは、この目標値が決まってから再評価するのが望ましい。

---

## 変更履歴

- 2026-07-12: 初版作成。既存のCloud SQL自動バックアップ・VMディスクスナップショット設定を`gcloud`で確認・記録。あわせてポータル・topologyページのUptime Check／アラートポリシーを新設。
