# msp-frontend-server 顧客向けセルフサービス機能 設計仕様書

## 概要

atLIB InfraVision MSPサービスにおける顧客向けセルフサービスポータルの設計方針。
顧客がZabbix標準UIに直接アクセスすることは許可せず、専用ポータルのみを窓口とする。

---

## インフラ配置方針（2026-07-04 決定）

セルフサービスポータルは **msp-frontend-server上には構築せず、新規に分離したサービスとして構築する。**

### 決定に至った経緯

現行GCP環境（project: `msp-zabbix`, リージョン: `asia-northeast1-a`）を確認した結果：

| サーバー | マシンタイプ | 公開状況 |
|---|---|---|
| msp-frontend-server | e2-micro（共有1vCPU・メモリ1GB） | `http-server`/`https-server`タグにより80/443が**0.0.0.0/0に公開済み** |
| zabbix-server | e2-medium（2vCPU・4GB） | 上記（80/443, nginx＝Zabbix Web UI）に加え8080（chisel＝顧客Sensor Edge向けトンネル制御ポート）・10051（Proxy trapper）・20001-30000（Chiselトンネル）も0.0.0.0/0 |

msp-frontend-serverは既にインターネット公開されたatLIBスタッフ向けの月次レポート生成ツール（`atlib_monthly_report.html` + `api-bridge.php`）専用サーバーであり、以下の理由から顧客向けログイン機能の同居は避けることとした。

1. **信頼境界の分離**：同居させると、顧客向け認証（JWT・パスワードリセット）の攻撃対象面に、api-bridge.phpが保持するZabbixサービスアカウントトークンが巻き込まれる。
2. **スペック不足**：e2-micro（メモリ1GB・共有CPU）は、bcryptによるパスワードハッシュ、DBサーバー、SMTP送信といった追加ワークロードには小さすぎる。顧客数のスケールに伴いCPUクレジット枯渇のリスクがある。

### 新構成

```
顧客ブラウザ
    ↓ HTTPS
msp-customer-portal（Cloud Run, 新規）
    ↓ Serverless VPC Access コネクタ経由・内部IP
    ↓ Zabbix API（JSON-RPC 2.0） https://10.146.0.3/api_jsonrpc.php
zabbix-server（GCP: asia-northeast1-a, e2-medium）
    ↓ SNMP / ICMP
Zabbix Proxy（顧客環境）
    ↓
監視対象機器

customers / password_reset_tokens 等 → Cloud SQL（新規、最小tier）
```

- **Compute**: Cloud Run（リクエスト課金・スケールtoゼロ）。数社運用の低トラフィック時はコストをほぼ抑えつつ、顧客増加に応じて自動スケールする。
- **DB**: Cloud SQL 最小tier（`customers` / `password_reset_tokens` テーブルは後述のDB設計を参照）。
- **Zabbix APIへの接続**: Serverless VPC Access コネクタを経由し、zabbix-serverの内部IP（`10.146.0.3`）上のnginx（80/443、`api_jsonrpc.php`）に接続する。**公開されている外部エンドポイント経由では叩かない。**（※8080はchiselのトンネル制御ポートでありZabbix APIとは無関係。触らない）
- msp-frontend-serverは既存の月次レポート生成用途に専念させ、変更しない。

### 派生対応：既存ファイアウォールのハードニング

上記の分離に伴い、zabbix-serverの80/443（nginx＝Zabbix Web UI、本番DBで確認）を0.0.0.0/0公開のままにする理由がなくなる。社内スタッフのテレワークアクセスも考慮し、IP制限ではなく **Cloud IAP（Identity-Aware Proxy）** で保護する方針とした（詳細は次項）。**8080（chisel）・10051（Proxy trapper）・20001-30000（Chiselトンネル）は顧客拠点との通信に必須のため対象外。**

---

## 社内スタッフアクセス制御：Cloud IAP（2026-07-04 決定）

msp-frontend-server（レポートツール、80/443）およびzabbix-server の80/443（nginx＝Zabbix Web UI本体）は、テレワーク社員が拠点を問わずアクセスできる必要があるため、IPアローリストではなく **Cloud IAP** で保護する。

- HTTPS Load Balancerを新設し、msp-frontend-serverとzabbix-server(80/443のZabbix Web UI)の両方をバックエンドとしてぶら下げ、IAPで一括保護する。
- 認証はGoogle Workspaceアカウント（`@atlib.jp`ドメイン、または個別許可したメールアドレス）。`roles/iap.httpsResourceAccessor` を付与された者のみアクセス可能。
- VPN不要・ソースIP不問でテレワークに対応。退職・異動時はIAM権限剥奪で即座にアクセス遮断。アクセスログはCloud Loggingに記録される。
- アプリ側（api-bridge.php・Zabbix本体）の改修は不要。
- 概算コスト：HTTPS LB用の転送ルール分で月$18〜20程度の固定費増。
- 本設定にはOAuth同意画面の設定等、Google Workspace管理者権限が必要な作業を含むため、実施時は別途調整する。
- 上記IAP導入後、zabbix-serverの`default-allow-http`/`default-allow-https`（80/443、nginx＝Zabbix Web UI）はGoogleのタグ付けを見直し、LB/IAP経由のヘルスチェック・プロキシ送信元レンジのみに絞る。`allow-zabbix-web`（8080、chisel）と`allow-zabbix-proxy`（10051）は顧客拠点との通信に必須のため**変更しない**。`allow-infravision-proxy`（20001-30000、Chiselトンネル）も同様に変更しない。

### 実施状況（2026-07-04）

GCP側のLBリソースはプロビジョニング済み。残りはDNS切り替えとIAP有効化のみ。

| 項目 | 値 | 状態 |
|---|---|---|
| LB用固定IP | `136.68.254.85` | 確保済み（リソース名: `msp-iap-lb-ip`） |
| msp-frontend-server用ホスト名 | `topology.zabbix.atlib.jp`（**新規のreport.atlib.jpは使わず、既存の稼働中ホスト名をそのまま転用**） | URLマップ・SSL証明書とも設定済み |
| zabbix-server用ホスト名 | `zabbix-admin.atlib.jp` | URLマップ・SSL証明書とも設定済み（新規ホスト名、DNS未登録） |
| 管理用SSL証明書 | `msp-iap-cert-v2`（Google管理、上記2ドメイン） | PROVISIONING（DNS切り替え後に自動検証） |
| バックエンドサービス | `msp-frontend-bes`（HTTPS/443）, `zabbix-admin-bes`（HTTP/80） | 両方 HEALTHY |
| 転送ルール | `msp-iap-https-fr`（443）, `msp-iap-http-fr`（80→443リダイレクト） | 作成済み |

**判明した重要事項**：msp-frontend-serverのnginxは`topology.zabbix.atlib.jp`という既存の本番ホスト名専用に設定されており（Let's Encrypt証明書も同名で発行済み、DNSは現在このVMの外部IP `34.84.83.113` を直接指している）、これがスタッフが現在使っている実際のURLだった。ポート80のvhostはこのホスト名以外だと404を返す作りのため、新規に`report.atlib.jp`を用意しても素通りできない。結論として、既存の`topology.zabbix.atlib.jp`のDNS参照先をVM直指定からLBの固定IPに切り替える方式を採用し、`report.atlib.jp`は使わないことにした。アプリ側・証明書側の変更は不要。

### 完了（2026-07-04）

上記すべて完了し、本番運用に切り替え済み。

1. DNS変更：`topology.zabbix.atlib.jp` / `zabbix-admin.atlib.jp` とも `136.68.254.85`（LB固定IP）に向け済み
2. Cloud IAP有効化：
   - OAuthブランド作成（`orgInternalOnly: true`＝Google Workspace組織内のみ）
   - IAP OAuthクライアント作成、両バックエンドサービス（`msp-frontend-bes`, `zabbix-admin-bes`）にIAP有効化済み
   - アクセス許可はGoogle Groupを新規作成する方式を採用（セキュリティグループとして作成、投稿権限はオーナー/管理者のみに制限）。グループ名: `msp-staff@atlib.jp`。`roles/iap.httpsResourceAccessor` を両バックエンドサービスに付与済み
   - 実ログインでの動作確認済み（`topology.zabbix.atlib.jp/atlib_monthly_report.html` ・ `zabbix-admin.atlib.jp` とも、Googleログイン→アプリ画面表示まで確認）
3. ファイアウォール締め込み：`default-allow-http`/`default-allow-https` の送信元を `130.211.0.0/22,35.191.0.0/16`（GCP LB/ヘルスチェック専用レンジ）のみに変更済み。VM直接アクセス（外部IP直指定）は遮断確認済み。LB経由のアクセスは影響なし。

**途中で発覚した副次的な問題と対応**：zabbix-serverの実際のZabbix管理画面vhostは`server_name zabbix.atlib.jp`（`/etc/nginx/conf.d/zabbix.conf`）で、これは顧客Sensor Edge向けChiselトンネルの接続先ホスト名と同一だったため、このDNSは変更せず据え置いた。`zabbix-admin.atlib.jp`向けには、既存設定を一切変更せず新規vhostファイル（`/etc/nginx/conf.d/zabbix-admin-iap.conf`）を追加する形でエイリアス化し、chisel（ポート8080）には無影響であることを確認済み。このファイルのコピーは `backups/zabbix-admin-iap.conf` を参照。

**残る軽微なハードニング項目**：`zabbix-admin-bes`はLB-VM間がHTTP（暗号化なし）のままIAPを有効化している。Google内部ネットワーク内の通信のため緊急性は低いが、将来的にはzabbix-server側もHTTPS化してLB-VM間を暗号化することが望ましい。

### 追補：api-bridge.phpの認証情報をGoogle Secret Managerへ移行（2026-07-04）

ファイアウォール締め込み後、`api-bridge.php`が使う Zabbix 管理者アカウントのID/パスワードが**ソースコードに平文でハードコードされている**問題が発覚したため、Secret Manager移行を実施した。

- シークレット `zabbix-api-user` / `zabbix-api-password` を作成（project: `msp-zabbix`）
- msp-frontend-serverのデフォルトサービスアカウント（`135863453696-compute@developer.gserviceaccount.com`）に、この2シークレットのみへの `roles/secretmanager.secretAccessor` を付与
- **前提として、msp-frontend-serverのVMサービスアカウントに`cloud-platform`スコープが必要**（Secret Manager APIは狭いスコープでは呼べない）。付与にはVMの再起動が必要で、実施済み（IAP保護下の内部ツールのため影響は限定的と判断し、ユーザー承認のうえ実施）
- `api-bridge.php`はメタデータサーバー経由でアクセストークンを取得し、Secret Manager APIから認証情報を実行時に取得する方式に変更。ソースコード・設定ファイルのいずれにも平文の認証情報を持たない
- 旧バージョンのバックアップ（平文の認証情報を含む）は `/root/backups/`（Webルート外、root:rootパーミッション600）に隔離済み。現行版（認証情報を含まない）のコピーは `backups/api-bridge.php` を参照
- パスワードローテーション手順は [運用手順書_Zabbix管理者パスワードローテーション.md](./運用手順書_Zabbix管理者パスワードローテーション.md) を参照

**注意（ファイル転送時の文字化けに注意）**：Windows PowerShell 5.1からSSH経由でPHPファイルをアップロードする際、`Get-Content`でエンコーディング指定なしに読み込むと日本語コメントが文字化けし、コメント行と後続コードが結合されて構文的に壊れることがある（`//`コメントが行末までを飲み込むため）。ファイル転送時は`[IO.File]::ReadAllBytes()`でバイト列として読み込み、テキストとしてデコードしないこと。

**残タスク**：今回Secret Manager移行の過程で、Zabbix管理者アカウントのパスワードが一時的に複数箇所（作業ログ・バックアップファイル）に平文で残った。移行完了後、Zabbix側でこのアカウントのパスワードをローテーション（変更）することを推奨する。

---

## システム構成（既存・msp-frontend-server側は変更なし）

```
atLIBスタッフブラウザ
    ↓ HTTPS（Cloud IAP経由）
msp-frontend-server（GCP: asia-northeast1-a, e2-micro）
    ↓ Zabbix API（JSON-RPC 2.0、api-bridge.php経由でサーバー側にトークン保持）
zabbix-server（GCP: asia-northeast1-a）
    ↓ SNMP / ICMP
Zabbix Proxy（顧客環境）
    ↓
監視対象機器
```

- Zabbix バージョン：7.0.27
- Zabbix Proxy バージョン：7.0.27
- APIエンドポイント：`http://<zabbix-server>/api_jsonrpc.php`
- 認証方式：Bearer トークン（Zabbix 7.0標準）

> **注記（2026-07-04訂正）**：既存の`atlib_monthly_report.html`は`api-bridge.php`経由でZabbix APIを呼んでおり、APIトークンはサーバー側（api-bridge.php）に保持されている。ブラウザにトークンが露出する状態ではないことをコード確認済み。本書末尾の「未解決事項」にあった当該記載は誤りのため削除する。

---

## マルチテナント設計の原則

### ホストグループ命名規則（2026-07-04 実態確認により修正）

zabbix-serverの本番DBを直接確認したところ、`{顧客ID}_hosts`というフラットな命名ではなく、**既に階層形式 `MSP/{顧客名}` が運用に乗っていた。**

```
MSP/atLIB株式会社様
MSP/atLIB株式会社様 エントリープラン
```

現状はパイロットとしてatLIB自社のみが登録されており、上記のように **1顧客が複数グループ（本体＋プラン別サブグループ）を持つケースが既に存在する。** 他の実顧客はまだ未登録。

この実態に合わせ、設計を以下のとおり変更する。

- 顧客とZabbixホストグループの対応は **1対1ではなく1対多** として扱う（`customers`テーブルの`zabbix_groupid`は単一値ではなく配列/関連テーブルで持つ）。
- 新規顧客オンボーディング時のグループ作成規則は `MSP/{顧客名}` を基本とし、プラン別サブグループが必要な場合は `MSP/{顧客名} {プラン名}` を追加作成する。
- バックエンドのフィルタ強制（`groupids`付与）は、顧客に紐づく**全グループIDのリスト**をJWTの顧客IDから解決し、それらをまとめて渡す。

> **注記（2026-07-22訂正）**：ここで観測された「atLIB株式会社様 エントリープラン」自体、機器を一切追加する仕組みが無いまま作られた未使用の空グループだったと判明した（ディスカバリ等どの仕組みもプラン別サブグループにホストを追加しない設計になっていた）。これに合わせて実装していた新規顧客オンボーディング時の「プラン別サブグループを追加作成する」機能は廃止した（`create_customer.ts`参照）。`customer_hostgroups`テーブル自体（1顧客が複数グループを持てる設計）は他の用途にも使える汎用的な構造のため引き続き有効。
- `顧客名`に日本語・スペースを含むため、DB内部の`customer_code`（英数字ID、ログイン等の内部キー）と、Zabbix上の表示名としての`顧客名`は明確に分離して管理する（`customer_code`から`顧客名`への対応表を持つ）。

### バックエンドの責務

顧客からのすべての操作リクエストに対し、バックエンドが以下を必ず実施する。

1. JWTから顧客IDを取得
2. 顧客IDからホストグループ名を解決
3. Zabbix APIへのリクエストに `groupids` または `hostids` のフィルタを強制付与
4. レスポンスの顧客グループ外データを除去してから返却

**顧客は自社ホストグループの存在すら意識しない設計とする。**

---

## 認証設計

### セッション管理

- ログイン：msp-frontend-server が独自の認証を持つ（Zabbixのセッションを顧客に直接渡さない）
- 内部的にZabbix APIを呼ぶ際はサービスアカウント（atLIB管理用）のAPIトークンを使用
- 顧客セッションはJWT（有効期限24時間）で管理

### 顧客アカウント仕様

- **1顧客1アカウント（会社アカウント）**
- 顧客自身がログインIDとパスワードを管理
- msp-frontend-server 側のDBで顧客アカウントを管理（Zabbixのユーザー管理は使わない）

### パスワードリセット

- 「パスワードを忘れた」リンクからメールでリセットURLを送付
- リセットURLの有効期限：1時間
- Phase 1 で必ず実装する（「ログインできない」問い合わせ防止のため）

---

## 実装フェーズ

### Phase 1（優先実装）
- パスワードリセット
- 通知先メール管理

### Phase 2
- メンテナンス設定

### Phase 3
- ホスト管理（追加・無効化・削除）

---

## Phase 1：通知先メール管理

### 画面仕様

```
通知設定

通知先メールアドレス一覧
┌─────────────────────────────┬──────────────┐
│ メールアドレス               │              │
├─────────────────────────────┼──────────────┤
│ tanaka@example.com          │ [削除]       │
│ sato@example.com            │ [削除]       │
│ it-alert@example.com        │ [削除]       │
└─────────────────────────────┴──────────────┘

[+ メールアドレスを追加]

通知レベル
  ○ 重大（災害・高）のみ
  ● 警告以上（警告・重大）        ← デフォルト
  ○ すべての問題

通知スケジュール
  ● 24時間（常時）               ← デフォルト
  ○ 営業時間のみ（平日 9:00〜18:00）
```

### Zabbix APIマッピング

| 操作 | Zabbix API | 備考 |
|---|---|---|
| メール一覧取得 | `user.get`（selectMedias） | 顧客専用Zabbixユーザーのmediaを取得 |
| メール追加 | `user.update`（medias配列に追加） | mediatypeid はメール用を固定 |
| メール削除 | `user.update`（medias配列から除去） | |
| 通知レベル変更 | `user.update`（media.severity を更新） | severity はビットマスク（後述） |
| スケジュール変更 | `user.update`（media.period を更新） | |

### severity ビットマスク仕様（Zabbix）

```
Not classified : 1  (bit 0)
Information    : 2  (bit 1)
Warning        : 4  (bit 2)
Average        : 8  (bit 3)
High           : 16 (bit 4)
Disaster       : 32 (bit 5)

顧客選択肢のマッピング：
  「重大のみ」     → severity: 48  (High + Disaster)
  「警告以上」     → severity: 60  (Warning + Average + High + Disaster)
  「すべて」       → severity: 63  (全ビット)
```

### period（通知スケジュール）仕様

```
24時間    → "1-7,00:00-24:00"
営業時間  → "1-5,09:00-18:00"
```

### 実装上の注意

- 顧客用の Zabbix ユーザーを顧客オンボーディング時に自動作成するスクリプトが必要
- 顧客専用 Action（アクション）も同時に作成すること
  - Action のホストグループフィルタを顧客グループに設定
  - Action が他顧客と共有されていると、通知設定変更が他顧客に影響する
- mediatypeid はZabbix環境のメール用メディアタイプのIDを環境変数で管理

---

## Phase 2：メンテナンス設定（実装・E2E動作確認完了 2026-07-05）

`msp-customer-portal/src/routes/maintenance.ts` ・ `services/zabbixClient.ts` に実装済み。
一覧取得・作成・更新・削除・所有権チェック（他顧客のmaintenanceidを操作できないこと）まで
実際にデプロイされたCloud Run環境で動作確認済み。Zabbix側ロール（`msp-customer-portal-service`,
roleid=5）の許可APIメソッドに `maintenance.get/create/update/delete` と `host.get` を追加済み。


### 画面仕様

```
メンテナンス設定

登録済みメンテナンス
┌──────────┬────────────┬────────────┬──────────┬──────────┐
│ 名前      │ 開始       │ 終了       │ 対象     │          │
├──────────┼────────────┼────────────┼──────────┼──────────┤
│ 定期点検  │ 2026/07/05 │ 2026/07/05 │ 全機器   │ [編集]   │
│           │ 09:00      │ 12:00      │          │ [削除]   │
└──────────┴────────────┴────────────┴──────────┴──────────┘

[+ メンテナンスを追加]

── 追加フォーム ──────────────────────────────────
名前         [               ]
開始日時     [2026/07/05] [09:00]
終了日時     [2026/07/05] [12:00]

メンテナンス種別
  ● アラート通知を停止する（監視は継続）
  ○ 監視自体を停止する

対象機器
  ☑ router01        ☑ ap01
  ☑ printer01       ☐ ap02
  ☑ すべての機器を対象にする

                              [登録する]
```

### Zabbix APIマッピング

| 操作 | Zabbix API | 備考 |
|---|---|---|
| 一覧取得 | `maintenance.get` | groupids で顧客グループに限定 |
| 作成 | `maintenance.create` | groupids を強制で顧客グループのみ |
| 更新 | `maintenance.update` | 事前に所有権確認（顧客グループ内か） |
| 削除 | `maintenance.delete` | 事前に所有権確認 |
| 対象ホスト選択肢取得 | `host.get` | groupids で顧客グループに限定 |

### maintenance.create パラメータ仕様

```json
{
  "name": "顧客入力の名前",
  "active_since": 1720137600,   // UNIXタイムスタンプ
  "active_till":  1720148400,
  "maintenance_type": 0,        // 0: 通知停止のみ, 1: 監視停止
  "timeperiods": [
    {
      "timeperiod_type": 0,     // 0: ワンタイム
      "start_date": 1720137600,
      "period": 10800           // 秒数（終了 - 開始）
    }
  ],
  "groupids": ["<顧客ホストグループID>"],  // バックエンドで強制付与
  "hostids": ["<選択されたhostid>"]
}
```

### セキュリティ注意点

メンテナンス作成時の `groupids` は **バックエンドで強制的に顧客グループのIDを設定する**。
フロントエンドから渡された groupid をそのまま使用してはならない（他顧客グループへの影響を防ぐ）。

---

## Phase 3：ホスト管理（実装・E2E動作確認完了 2026-07-05）

`msp-customer-portal/src/routes/hosts.ts` ・ `services/zabbixClient.ts` に実装済み。
ICMP/SNMP両方式での追加、一覧取得、無効化（status更新）、削除、所有権チェックまで
実際にデプロイされたCloud Run環境で動作確認済み。

**実装時に判明した注意点**：Zabbixの内部技術名（`host`フィールド）は日本語等の
マルチバイト文字を受け付けない（`Incorrect characters used for host name`エラー）。
表示名（`name`）には顧客入力をそのまま使い、技術名は`host-{ランダムhex}`で自動生成する
方式に変更した。

テンプレートID：ICMP Ping=10564、Network Generic Device by SNMP=10226（このZabbix環境での値。
環境が変わる場合は`template.get`で再確認すること）。

## Phase 3：ホスト管理

### 画面仕様（一覧）

```
機器管理

登録済み機器
┌─────────────┬──────────────┬──────────┬────────┬──────────────┐
│ 機器名       │ IPアドレス   │ 監視種別 │ 状態   │              │
├─────────────┼──────────────┼──────────┼────────┼──────────────┤
│ atl-router02│ 192.168.0.1  │ SNMP     │ 正常   │ [無効化][削除]│
│ atLIB-ap01  │ 192.168.0.251│ SNMP     │ 警告   │ [無効化][削除]│
│ printer01   │ 192.168.0.196│ SNMP     │ 正常   │ [無効化][削除]│
└─────────────┴──────────────┴──────────┴────────┴──────────────┘

[+ 機器を追加]
```

### 機器追加フォーム

```
機器を追加する

機器名（表示用）  [                    ]
IPアドレス        [                    ]

監視種別
  ● 死活監視（ICMPによる疎通確認のみ）
  ○ SNMP（機器情報・トラフィック量・CPU使用率なども取得）
      ※ SNMPは死活監視も含みます

↓ SNMPを選択した場合のみ表示
コミュニティ文字列  [public              ]

                              [追加する]
```

### バックエンドで自動設定する項目（顧客には非表示）

| 項目 | 死活監視 | SNMP |
|---|---|---|
| テンプレート | `ICMP Ping` | `Network Generic Device by SNMP` |
| インターフェースタイプ | Agent（IP only） | SNMP v2c |
| SNMPポート | - | 161 |
| ホストグループ | 顧客専用グループ（強制） | 顧客専用グループ（強制） |
| Proxy | 顧客環境のProxyID | 顧客環境のProxyID |
| インベントリモード | 自動 | 自動 |

### Zabbix APIマッピング

| 操作 | Zabbix API | 備考 |
|---|---|---|
| 一覧取得 | `host.get` | groupids で顧客グループに限定、selectInterfaces付与 |
| 追加 | `host.create` | groupids・monitored_by/proxyid はバックエンドで強制付与 |
| 無効化 | `host.update` | `status: 1`（0=有効, 1=無効） |
| 有効化 | `host.update` | `status: 0` |
| 削除 | `host.delete` | 確認ダイアログ2段階。過去データも消える旨を警告 |

### host.create パラメータ仕様

```json
// 死活監視（ICMP Ping）
{
  "host": "顧客入力の機器名（スペースをアンダースコアに変換）",
  "name": "顧客入力の機器名（表示用）",
  "interfaces": [
    {
      "type": 1,        // 1: Agent（ICMP用に流用）
      "main": 1,
      "useip": 1,
      "ip": "192.168.0.x",
      "dns": "",
      "port": "10050"
    }
  ],
  "groups": [{ "groupid": "<顧客グループID>" }],
  "templates": [{ "templateid": "<ICMP PingのテンプレートID>" }],
  "monitored_by": 1,        // 1: プロキシ経由で監視（Zabbix 7.0でproxy_hostidから変更）
  "proxyid": "<顧客環境のProxyID>",
  "inventory_mode": 1
}

// SNMP
{
  "host": "顧客入力の機器名",
  "name": "顧客入力の機器名（表示用）",
  "interfaces": [
    {
      "type": 2,        // 2: SNMP
      "main": 1,
      "useip": 1,
      "ip": "192.168.0.x",
      "dns": "",
      "port": "161",
      "details": {
        "version": 2,   // SNMPv2c
        "bulk": 1,
        "community": "顧客入力のコミュニティ文字列"
      }
    }
  ],
  "groups": [{ "groupid": "<顧客グループID>" }],
  "templates": [{ "templateid": "<Network Generic Device by SNMPのテンプレートID>" }],
  "monitored_by": 1,        // 1: プロキシ経由で監視（Zabbix 7.0でproxy_hostidから変更）
  "proxyid": "<顧客環境のProxyID>",
  "inventory_mode": 1
}
```

### 削除の仕様

- **無効化**（推奨）：`host.update` で `status: 1`。過去データは保持される。
- **削除**：`host.delete`。過去データ（トレンド・ヒストリ）も完全に消えることを警告する。
- 確認ダイアログは2段階（「無効化しますか？」→「本当に削除しますか？データは復元できません」）。

---

## 環境変数・設定値の管理

実装時に環境変数で管理すべき値。ハードコードしないこと。

```env
# Zabbix接続
ZABBIX_API_URL=http://<zabbix-server>/api_jsonrpc.php
ZABBIX_API_TOKEN=<サービスアカウントのAPIトークン>

# テンプレートID（Zabbix環境に依存するため要確認）
ZABBIX_TEMPLATE_ICMP=<ICMP PingのテンプレートID>
ZABBIX_TEMPLATE_SNMP=<Network Generic Device by SNMPのテンプレートID>

# メディアタイプID
ZABBIX_MEDIATYPE_EMAIL=<メール用メディアタイプID>

# JWT
JWT_SECRET=<ランダムな秘密鍵>
JWT_EXPIRES_IN=24h

# メール送信（パスワードリセット用）
SMTP_HOST=
SMTP_PORT=587
SMTP_USER=
SMTP_PASS=
SMTP_FROM=noreply@atlib.jp
```

---

## DB設計（msp-frontend-server側）

Zabbixのユーザー管理を使わず、msp-frontend-server側のDBで顧客アカウントを管理する。

```sql
-- 顧客アカウント
CREATE TABLE customers (
  id              VARCHAR(36) PRIMARY KEY,  -- UUID
  customer_code   VARCHAR(20) UNIQUE NOT NULL,  -- 内部管理用の英数字ID（命名規則: atlse+6桁連番、例: atlse000001）。Zabbix上の表示名（日本語可）とは別管理
  company_name    VARCHAR(255) NOT NULL,        -- Zabbix側のホストグループ名に使う表示名（例: atLIB株式会社様）
  email           VARCHAR(255) UNIQUE NOT NULL,  -- ログインID兼連絡先
  password_hash   VARCHAR(255) NOT NULL,
  zabbix_userid   VARCHAR(20) NOT NULL,     -- 顧客通知用ZabbixユーザーID
  zabbix_proxy_id VARCHAR(20),              -- 顧客環境のZabbix Proxy ID
  zabbix_actionid VARCHAR(20),              -- 顧客専用Action ID
  status          ENUM('active','suspended') DEFAULT 'active',
  created_at      DATETIME NOT NULL,
  updated_at      DATETIME NOT NULL
);

-- 顧客とZabbixホストグループの対応（1顧客が複数グループを持つケースに対応。例: 本体 + プラン別サブグループ）
CREATE TABLE customer_hostgroups (
  id              VARCHAR(36) PRIMARY KEY,  -- UUID
  customer_id     VARCHAR(36) NOT NULL REFERENCES customers(id),
  zabbix_groupid  VARCHAR(20) NOT NULL,     -- 例: MSP/atLIB株式会社様 の groupid
  group_name      VARCHAR(255) NOT NULL,    -- 例: "MSP/atLIB株式会社様 エントリープラン"
  created_at      DATETIME NOT NULL
);

-- パスワードリセットトークン
CREATE TABLE password_reset_tokens (
  id          VARCHAR(36) PRIMARY KEY,
  customer_id VARCHAR(36) NOT NULL REFERENCES customers(id),
  token_hash  VARCHAR(255) NOT NULL,
  expires_at  DATETIME NOT NULL,
  used_at     DATETIME,
  created_at  DATETIME NOT NULL
);
```

バックエンドが `groupids` フィルタを付与する際は、`customer_hostgroups` から当該顧客に紐づく全`zabbix_groupid`を取得し、配列としてZabbix APIに渡す（1件のみの顧客も配列長1として扱えば実装上の分岐が不要になる）。

---

## 顧客オンボーディング時の自動セットアップ（スクリプト化推奨）

新規顧客追加時に以下をZabbix APIで自動作成する。手動作業を排除することで、MSPのスケールアップに対応する。

```
1. ホストグループ作成（本番の命名慣習 MSP/{顧客名} に合わせる）
   hostgroup.create: name = "MSP/{company_name}"
   ※ プラン別サブグループが必要な場合は追加で
      hostgroup.create: name = "MSP/{company_name} {プラン名}"
      を必要な数だけ実行し、customer_hostgroups に全件登録する

2. 通知用Zabbixユーザー作成
   user.create: alias = "notify_{customer_code}"
                usrgrpids = [通知専用グループID]
                medias = [] （初期は空、顧客が後から追加）

3. 顧客専用アクション作成
   action.create: name = "{customer_code}_alert"
                  eventsource = 0 （Trigger）
                  filter.conditions に groupid = 手順1で作成した全グループID を設定（OR条件）
                  operations に user.userid = 上記ユーザーID を設定

4. msp-frontend-server DBにレコード挿入
   customers テーブルに上記IDを保存し、customer_hostgroups に手順1の全グループを保存

5. 顧客に初期パスワード通知メールを送信
```

---

## セキュリティ要件

| 項目 | 要件 |
|---|---|
| 認証 | JWT（HttpOnly Cookie推奨、LocalStorageは使用しない） |
| HTTPS | 必須（msp-frontend-server へのアクセスは全てHTTPS） |
| APIトークン | Zabbix APIトークンはバックエンド環境変数のみに保持（フロントエンドに露出させない） |
| ホストグループ検証 | 全Zabbix API呼び出しで顧客グループIDの一致を検証してからリクエスト実行 |
| レート制限 | ログインエンドポイントに試行制限（5回失敗で15分ロック） |
| ログ | 操作ログ（誰がいつ何をしたか）をmsp-frontend-server側で記録 |

---

## Phase 5：リアルタイムトポロジー・障害可視化（実装 2026-07-11、Cloud Run反映済み）

`msp-customer-portal/src/routes/topology.ts` ・ `services/zabbixClient.ts`（`getTopologyData`）・
`public/topology.html` に実装。役割別カラーリング（`atlib_monthly_report.html`の`_renderTopologyMap`
を踏襲）に加え、アクティブなトリガーを持つホストへ赤枠オーバーレイを表示する。30秒ごとのポーリングで
`vis-network`の`DataSet.update()`により差分更新する。

**実装時に判明した注意点**：`getTopologyData`はLLDP隣接関係の取得に`item.get`を呼ぶが、
Zabbix側ロール（`msp-customer-portal-service`, roleid=5）の許可APIメソッド（ホワイトリスト、
`api.mode=1`）に`item.get`が含まれておらず、`Application error. (No permissions to call "item.get".)`
で失敗した。2026-07-11、許可APIメソッドに`item.get`を追加して解消（読み取り専用・ホストグループの
アクセス範囲自体は変更なし）。

検証: `MSP/atLIB株式会社様`（groupid=22、実機4台）をテスト用サンプル顧客アカウントの
`customer_hostgroups`に追加した上で、ポータルの機器管理・トポロジー画面で実機表示を確認。
なお同グループの機器は現状LLDPデータを送出していないため、ノード表示・役割カラーリングの確認までで、
LLDPによる接続線（エッジ）表示の確認は別途LLDP対応機器で行う必要がある。

### Phase 5-b：役割データの一元化とレイアウト安定化（実装 2026-07-11）

`atlib_monthly_report.html`にも独立したトポロジー描画機能が既に存在しており、役割（ルーター/スイッチ/
AP/プリンター等）の手動設定が両ツールともブラウザの`localStorage`にしか保存されず、どちらで設定しても
他方はもちろん同じツールの別ブラウザにも共有されない問題があった（「監視と連動していない」）。

比較の結果、テナント分離・自動更新・障害可視化は顧客ポータルが優位である一方、`atlib_monthly_report.html`
は`vis-network`の`hierarchical`レイアウト（役割別にlevelを固定、physics無効）により**再描画のたびに
配置が変わらない**という利点を持っていた（顧客ポータル側は物理シミュレーションのレイアウトで、更新の
たびにノード位置が変わる問題があった）。両者の良い部分を統合する形で以下を実施した。

1. **役割データをZabbixホストタグ（`tag="role"`）に一元化**。顧客ポータルを唯一の書き込み元とし
   （`zabbixClient.ts`の`setHostRole` / `routes/topology.ts`の`PUT /:hostId/role`）、
   `atlib_monthly_report.html`側は`host.get`の`selectTags`（既存で取得済みだった）から読み取る
   読み取り専用に変更した（`getHostRole()`ヘルパー関数、実機のみ対象。監視外の手動追加機器は
   Zabbixホストが存在しないため、従来どおりlocalStorageのまま）。役割の編集UIは`atlib_monthly_report.html`
   の実機分のみ削除し、「役割は顧客ポータルで設定してください」の表示に置き換えた。
2. **顧客ポータルのレイアウトをhierarchical化**。`public/topology.html`の`vis.Network`オプションを
   `atlib_monthly_report.html`と同じ設定（`layout.hierarchical`、`direction:'UD'`、`physics:false`、
   役割別level固定）に変更し、更新のたびに配置が変わる問題を解消した。

### Phase 5-c：初期ズームの自動フィット、上位接続先・ケーブル種別のポータル移管（実装 2026-07-11）

Phase 5-bの本番反映後、実機確認で3点の追加要望が出た。

1. **初期表示のズームが合わない問題**: `public/topology.html`は永続的な`vis.DataSet`への差分更新方式
   （レイアウトが毎回リセットされないようにするため意図的にそうしている）のため、`network.fit()`を
   一度も呼んでおらず、ページロード直後は既定のズーム率のまま画面が真っ白に見える不具合があった。
   初回のデータ取得成功時のみ`network.once('afterDrawing', () => network.fit(...))`を呼ぶよう修正
   （`atlib_monthly_report.html`の`_renderTopologyMap`が使っている手法と同じ。2回目以降のポーリングでは
   呼ばず、ユーザーのズーム・パン操作を保持する）。
2. **上位接続先・ケーブル種別のポータル移管**: 役割タグと同じパターンで、`tag="uplink"`（接続先ホスト名、
   `atlib_monthly_report.html`の`remote`列と同じ名前ベースの照合方式）・`tag="cableType"`
   （`cat6`/`cat5e`/`wifi`）を追加。`setHostConnection` / `PUT /:hostId/connection`で顧客ポータルが
   書き込み、LLDPで自動検出できない機器（AP配下の無線機器等）向けの手動接続指定に使う。
   `atlib_monthly_report.html`側は`getHostUplink()`/`getHostCableType()`で読み取り専用化した
   （役割と同じく、監視外の手動追加機器は従来どおりlocalStorageのまま）。
3. **接続線のスタイル**: 組織図のような直角の「カギ線」が要望されたが、vis-networkには完全な直角
   （orthogonal/elbow connector）を描く標準機能がないため、まず`smooth:{type:'vertical',roundness:0}`
   （cubicBezierより角ばった近似）に変更して評価してもらう方針とした。完全な直角が必要な場合は
   エッジ座標を自前計算するカスタム実装が別途必要（未着手）。

### Phase 5-d：階層ロジックの接続深さベース化、線種再調整、凡例レイアウト修正、上位ポートのポータル移管（実装 2026-07-11）

Phase 5-cの本番反映後、複数のスイッチが同じ上位機器に接続する構成（スイッチ02・03が両方スイッチ01配下）で
実機検証したところ、3台とも同じ階層（level）に配置され、エッジが隣接ノードの真上を通過して「03が02に
接続しているように見える」誤表示が発生した。

**原因**: `public/topology.html`の`buildGraph`・`atlib_monthly_report.html`の`_renderTopologyMap`とも、
ノードの`level`を**役割（role）に応じた固定値**（router:0, switch:1, ap:2, printer/other:3）で決めていた。
スイッチ01・02・03は役割が全て"switch"のため強制的に同じ段に並び、実際の親子関係（02・03は01の子）が
レイアウトに反映されていなかった。hierarchicalレイアウトは親→子で段を降りる構造が前提のため、同一階層内の
ノード同士をエッジで結ぶとレイアウトエンジンが横に詰めて配置し、エッジが隣接ノードと重なって見える。

**対応**:
1. **階層を役割ベースから接続深さベースに変更**: 役割は色・サイズの決定にのみ使い、`level`は実際の接続関係
   （LLDPエッジ、または手動指定の上位接続先）を辿った深さで計算する関数（`computeLevels`/
   `_computeTopologyLevels`、循環参照ガードつき）を両ファイルに実装。上位接続先が無いノードはlevel 0。
2. **エッジをより直線的に**: `atlib_monthly_report.html`側もcubicBezierから`smooth:false`（完全な直線）に
   統一（前回`public/topology.html`に適用した`vertical/roundness:0`よりもさらに直線に近づけた）。
3. **`atlib_monthly_report.html`の凡例オーバーレイ修正**: `.map-legend`が`position:absolute`でグラフ上に
   重ねて表示されており、ノードが増えると隠れる問題があった。`#map-container`を`display:flex`に変更し、
   グラフを`flex:1`・凡例を固定幅サイドバー（`position:static`）にして常に重ならないようにした。
4. **「上位ポート」もポータルへ移設**: 役割・上位接続先・ケーブル種別と同じパターンで
   Zabbixホストタグ`tag="uplinkPort"`を追加。LLDP自動検出済みの機器では非表示、手動設定時のみ
   `public/topology.html`にテキスト入力欄を表示。`atlib_monthly_report.html`側は`getHostUplinkPort()`で
   読み取り専用化した（`atlib_monthly_report.html`の既存`port`列と同一概念として統合）。

### Phase 5-e：エッジ矢印の削除、バカハブ自動検出機能の完全廃止（実装 2026-07-11）

1. **エッジの矢印を削除**: 両ツールとも`edges.arrows`設定を削除し、単純な線のみの表示にした。
2. **バカハブ（未管理ハブ）自動検出機能を`atlib_monthly_report.html`から完全に削除**。
   `_detectUnmanagedHubs`（アップリンクポート推定はMAC数最小のポートという緩いヒューリスティック、
   判定はMAC数閾値のみで、トランクポートや仮想化ホスト等の正当な高MAC数ケースを区別できない）・
   警告バナー・トポロジー図へのハブノード描画・関連する凡例項目をすべて削除した。この機能はもともと
   トポロジー図作成のために実装されたもので、通知・アラートには使っていなかったが、判定精度自体が
   低く、より信頼性の高い「新規検出機器の履歴」（ディスカバリベース、`msp-customer-portal`の通知
   トグルとも連携済み）と役割が重複していたため、ユーザー判断で廃止した。KPI「未知デバイス検出」は
   `_loadNewDeviceHistory`内でディスカバリの新規検出件数を表示するよう差し替えた。

---

## 既存システムとの整合性

添付の月次レポート（atlib_monthly_report.html）との関係：

- 既存レポートは `zbxCall()` でZabbix APIを直接叩く構成
- 新機能（通知設定・メンテナンス・ホスト管理）はバックエンド経由に統一する
- 将来的には既存レポートのAPI呼び出しもバックエンド経由に移行することを推奨
  （現状はAPIトークンがブラウザ側に露出しているため）

---

## 参考：Zabbix 7.0 API 主要メソッド一覧

```
認証
  user.login / user.logout（旧方式、7.0ではBearer Token推奨）

ホスト
  host.get / host.create / host.update / host.delete
  host.massadd / host.massupdate

ホストグループ
  hostgroup.get / hostgroup.create

テンプレート
  template.get

メンテナンス
  maintenance.get / maintenance.create / maintenance.update / maintenance.delete

ユーザー（通知設定）
  user.get / user.create / user.update / user.delete

アクション（通知ルール）
  action.get / action.create / action.update

メディアタイプ
  mediatype.get

イベント・問題
  event.get / problem.get

アイテム・トリガー（読み取りのみ）
  item.get / trigger.get

トレンド・ヒストリ（読み取りのみ）
  trend.get / history.get
```

---

## 未解決・後続検討事項

- [ ] アラート閾値の変更機能（「このアラートがうるさい」対応）→ v2で検討
- [ ] Zabbixエージェント監視（Windows Server等）→ 第3の監視種別として追加予定
- [ ] 機器の型番/FW情報とCVE/EoL情報の突合バッチ → 別途設計中
- [x] ホストグループ命名規則の実態確認 → 2026-07-04、zabbix-server本番DBを直接確認。`MSP/{顧客名}`の階層命名が既に運用されており（例: `MSP/atLIB株式会社様`）、1顧客が複数グループを持つケース（本体＋プラン別）も実在した。設計書のマルチテナント設計・DB設計・オンボーディング手順を本実態に合わせて修正済み。
- [ ] Cloud IAP導入（HTTPS LB・OAuth同意画面設定）→ Google Workspace管理者権限が必要な作業のため別途実施
- [ ] msp-customer-portal（Cloud Run）用のVPCコネクタ・Cloud SQL・firewallルールの実プロビジョニング → 設計承認後に実施
