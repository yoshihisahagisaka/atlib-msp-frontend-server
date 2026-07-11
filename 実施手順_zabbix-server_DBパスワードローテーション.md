# 実施手順（かんたん版）: zabbix-server DBパスワードローテーション

最終更新: 2026-07-12
対応する詳細仕様書: `msp-frontend-server/運用手順書_zabbix-server_DBパスワードローテーション.md`

## ⚠️ 先に読むこと

この作業を間違えると**全顧客の監視が停止する**。手順6（起動確認）で問題が見つかった場合は、自己判断で先に進めず、必ず担当エンジニアに連絡すること。初めて実施する場合は、担当エンジニアと一緒に（画面を見せながら）行うことを推奨する。業務影響が少ない時間帯（夜間など）に実施すること。

## これは何の作業か

Zabbix本体が使うデータベース（PostgreSQL）のパスワードを、新しいものに変更する作業。

## 始める前に

- `zabbix-server`にSSH接続できる端末・鍵
- 作業前に「今の時刻」をメモしておく（何かあったときに、バックアップファイルのタイムスタンプを特定するため）

---

## 手順1: サーバーにSSH接続する

1. **画面/コマンド**: PowerShellで以下を実行する
   ```powershell
   ssh -i "$env:USERPROFILE\.ssh\google_compute_engine" yoshihisa_hagisaka@34.85.69.73
   ```
2. **うまくいかない場合**: IPアドレスが変わっている可能性がある。以下で最新のIPを調べてから同じコマンドを試す
   ```powershell
   gcloud compute instances describe zabbix-server --zone=asia-northeast1-a --format="value(networkInterfaces[0].accessConfigs[0].natIP)"
   ```

---

## 手順2: 新しいパスワードを作る

1. **画面/コマンド**: 接続したサーバー上で以下を実行する
   ```bash
   NEWPASS=$(openssl rand -base64 24 | tr -dc 'A-Za-z0-9' | head -c 32)
   echo "生成完了（長さ: ${#NEWPASS}）"
   ```
2. **確認**: 「生成完了（長さ: 32）」のように表示される
3. **注意**: `echo $NEWPASS` のようにパスワードそのものを画面に表示しないこと（長さの確認だけに留める）

---

## 手順3: 今の設定をバックアップする

1. **画面/コマンド**: 以下をそのまま実行する
   ```bash
   sudo mkdir -p /root/backups
   sudo cp /etc/zabbix/zabbix_server.conf /root/backups/zabbix_server.conf.bak_$(date +%Y%m%d_%H%M%S)
   sudo cp /etc/zabbix/web/zabbix.conf.php /root/backups/zabbix.conf.php.bak_$(date +%Y%m%d_%H%M%S)
   ```
2. **確認**: エラーが出ずに完了すること（このバックアップが手順8のロールバックで使われる）

---

## 手順4: データベース側のパスワードを変更する

1. **画面/コマンド**: 以下をそのまま実行する
   ```bash
   sudo -u postgres psql -c "ALTER USER zabbix WITH PASSWORD '${NEWPASS}';"
   ```
2. **確認**: `ALTER ROLE`と表示されること

---

## 手順5: 設定ファイルを新しいパスワードに書き換える

1. **画面/コマンド**: 以下をそのまま実行する
   ```bash
   sudo sed -i "s/^DBPassword=.*/DBPassword=${NEWPASS}/" /etc/zabbix/zabbix_server.conf
   sudo sed -i "s|\\\$DB\['PASSWORD'\].*=.*|\$DB['PASSWORD']\t\t\t= '${NEWPASS}';|" /etc/zabbix/web/zabbix.conf.php
   ```
2. **確認**: 以下を実行し、両方とも `1` と表示されること（パスワードの値そのものは表示しない）
   ```bash
   sudo grep -c "^DBPassword=" /etc/zabbix/zabbix_server.conf
   sudo grep -c "DB\['PASSWORD'\]" /etc/zabbix/web/zabbix.conf.php
   ```

---

## 手順6: サーバーを再起動して接続確認する（最重要）

1. **画面/コマンド**: 以下をそのまま実行する
   ```bash
   sudo systemctl restart zabbix-server
   sleep 3
   sudo systemctl status zabbix-server --no-pager | head -10
   sudo tail -20 /var/log/zabbix/zabbix_server.log
   ```
2. **確認**: `Zabbix Server ... started` のようなログが出ていて、`database is down` のようなエラーが**出ていない**こと
3. **問題があった場合**: 自己判断せず、すぐに担当エンジニアに連絡し、手順8（ロールバック）を一緒に実施する

---

## 手順7: Web画面の動作確認

1. **画面/コマンド**: 以下をそのまま実行する
   ```bash
   sudo systemctl reload php8.3-fpm
   ```
2. **画面**: ブラウザで `https://zabbix-admin.atlib.jp/` を開く
3. **確認**: ログイン画面が正常に表示され、実際にログインできること

---

## 手順8（問題発生時のみ）: ロールバック

**この手順は担当エンジニアと一緒に行うこと。**

```bash
sudo cp /root/backups/zabbix_server.conf.bak_<タイムスタンプ> /etc/zabbix/zabbix_server.conf
sudo cp /root/backups/zabbix.conf.php.bak_<タイムスタンプ> /etc/zabbix/web/zabbix.conf.php
sudo -u postgres psql -c "ALTER USER zabbix WITH PASSWORD '<旧パスワード>';"
sudo systemctl restart zabbix-server
sudo systemctl reload php8.3-fpm
```

`<タイムスタンプ>`は手順3でバックアップした際のファイル名から特定する。`<旧パスワード>`が分からない場合は担当エンジニアに確認する。

---

## 手順9: 後片付け

- **操作**: ターミナルの入力履歴に新パスワードが残っている場合は消す
  ```bash
  history -c
  ```

---

## うまくいかない場合

すべて自己判断せず、担当エンジニアに連絡すること。特に手順6でエラーが出た場合は、監視全体が止まっている可能性があるため最優先で連絡する。
