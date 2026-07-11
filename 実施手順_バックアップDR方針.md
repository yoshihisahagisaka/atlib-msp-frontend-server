# 実施手順（かんたん版）: バックアップ・DR方針の定期確認

最終更新: 2026-07-12
対応する詳細仕様書: `msp-frontend-server/運用手順書_バックアップDR方針.md`

## これは何の作業か

このドキュメントは、他の手順書のような「顧客が増えるたびに行う作業」ではなく、**バックアップ設定が今も正しく機能しているかを定期的に確認するためのチェックリスト**。設計判断そのもの（バックアップ方式の見直し等）は担当エンジニアの領域のため、ここでは「定期的に確認する操作」だけを扱う。

## 始める前に

- `gcloud`コマンドが使える端末（`msp-zabbix`プロジェクトへのアクセス権限）

---

## チェック1: 顧客ポータルDBのバックアップ設定

1. **画面/コマンド**: 以下を実行する
   ```bash
   gcloud sql instances describe msp-customer-portal-db --format="yaml(settings.backupConfiguration)"
   ```
2. **確認**: `enabled: true`、`startTime: '18:00'`、保持世代が7になっていること
3. **もし違っていたら**: 担当エンジニアに連絡する（誰かが設定を変えてしまった可能性がある）

---

## チェック2: zabbix-serverのディスクバックアップ設定

1. **画面/コマンド**: 以下を実行する
   ```bash
   gcloud compute disks describe zabbix-server --zone=asia-northeast1-a --format="yaml(resourcePolicies)"
   ```
2. **確認**: `default-schedule-1`というポリシーが設定されていること
3. **画面/コマンド**: 続けて以下を実行する
   ```bash
   gcloud compute resource-policies describe default-schedule-1 --region=asia-northeast1 --format="yaml(snapshotSchedulePolicy)"
   ```
4. **確認**: 毎日17:00・14日保持の設定になっていること

---

## チェック3: サイトが落ちていないかの死活監視

1. **画面/コマンド**: 以下を実行する
   ```bash
   gcloud monitoring uptime list-configs --format="table(displayName,name)"
   ```
2. **確認**: `msp-customer-portal-healthz`と`topology-zabbix-atlib-jp-healthz`の2件が表示されること
3. **画面（ブラウザで見る場合）**: [Monitoring > Uptime checks](https://console.cloud.google.com/monitoring/uptime?project=msp-zabbix) を開き、両方が緑色（正常）であることを確認する
4. **もし赤色（異常）があれば**: 実際にサイトを開いて確認し、担当エンジニアに連絡する

---

## 覚えておくこと（判断が必要なので実施しない・担当エンジニアの領域）

- zabbix-serverのバックアップは「クラッシュコンシステント」という方式で、復元後に必ず正常起動する保証はない。実際の復元テストは未実施（担当エンジニアが別途計画する）
- 復旧にかけられる時間（RTO）・許容できるデータ欠損（RPO）の目標値はまだ決まっていない

このチェックで異常が見つかった場合、対応方針の判断は担当エンジニアが行う。ここでは「気づいて連絡する」ところまでを行う。

---

## うまくいかない場合

`gcloud`コマンドがエラーになる場合、認証が切れている可能性がある。以下を実行してから再度試す。

```bash
gcloud auth login
```

それでも解決しない場合は担当エンジニアに連絡する。
