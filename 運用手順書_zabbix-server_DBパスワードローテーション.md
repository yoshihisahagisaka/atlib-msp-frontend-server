# zabbix-server DBパスワード（PostgreSQL zabbixユーザー）ローテーション手順書

最終更新: 2026-07-05
対象: zabbix-server（GCP, asia-northeast1-a）上のPostgreSQL `zabbix`ユーザーのパスワード

## 背景

作業中の事故で、このDBパスワードがClaude Codeのローカル設定ファイル（`.claude/settings.local.json`）に平文でコマンド履歴として残ってしまっていた。GitHubにpushする前に発見・除外はしたが、念のため実際のパスワードもローテーションしておく。

## 影響を受けるファイル（2箇所、両方更新が必要）

- `/etc/zabbix/zabbix_server.conf`（`DBPassword=`）
- `/etc/zabbix/web/zabbix.conf.php`（`$DB['PASSWORD']`）※`/usr/share/zabbix/conf/zabbix.conf.php`はこのファイルへのシンボリックリンクなので実体は1つ

## リスク

設定ミスがあると **zabbix-serverがDBに接続できなくなり、全顧客の監視が停止する**。必ずバックアップを取り、変更後は起動確認をしてから作業完了とすること。業務影響の少ない時間帯での実施を推奨する。

---

## 手順1: zabbix-serverにSSH接続する

```powershell
ssh -i "$env:USERPROFILE\.ssh\google_compute_engine" yoshihisa_hagisaka@34.85.69.73
```

（IPは変わっている可能性があるため、`gcloud compute instances describe zabbix-server --zone=asia-northeast1-a --format="value(networkInterfaces[0].accessConfigs[0].natIP)"`で最新のIPを確認してもよい）

## 手順2: 新しいパスワードを生成する

```bash
NEWPASS=$(openssl rand -base64 24 | tr -dc 'A-Za-z0-9' | head -c 32)
echo "生成完了（長さ: ${#NEWPASS}）"
```

※ `echo $NEWPASS` などでパスワード自体を画面に表示しないこと。長さの確認だけに留める。

## 手順3: 設定ファイルをバックアップする

```bash
sudo mkdir -p /root/backups
sudo cp /etc/zabbix/zabbix_server.conf /root/backups/zabbix_server.conf.bak_$(date +%Y%m%d_%H%M%S)
sudo cp /etc/zabbix/web/zabbix.conf.php /root/backups/zabbix.conf.php.bak_$(date +%Y%m%d_%H%M%S)
```

## 手順4: PostgreSQL側のパスワードを変更する

```bash
sudo -u postgres psql -c "ALTER USER zabbix WITH PASSWORD '${NEWPASS}';"
```

## 手順5: 設定ファイルを更新する

```bash
sudo sed -i "s/^DBPassword=.*/DBPassword=${NEWPASS}/" /etc/zabbix/zabbix_server.conf
sudo sed -i "s|\\\$DB\['PASSWORD'\].*=.*|\$DB['PASSWORD']\t\t\t= '${NEWPASS}';|" /etc/zabbix/web/zabbix.conf.php
```

反映内容を確認する（値は表示せず、行が存在することだけ確認）。

```bash
sudo grep -c "^DBPassword=" /etc/zabbix/zabbix_server.conf
sudo grep -c "DB\['PASSWORD'\]" /etc/zabbix/web/zabbix.conf.php
```

## 手順6: zabbix-serverを再起動し、接続確認する

```bash
sudo systemctl restart zabbix-server
sleep 3
sudo systemctl status zabbix-server --no-pager | head -10
sudo tail -20 /var/log/zabbix/zabbix_server.log
```

`Zabbix Server ... started`のようなログが出て、DB接続エラー（`database is down` 等）が出ていなければ成功。

## 手順7: Webフロントエンドの動作確認

```bash
sudo systemctl reload php8.3-fpm
```

その後、ブラウザで `https://zabbix-admin.atlib.jp/`（Cloud IAP経由）にアクセスし、Zabbixのログイン画面が正常に表示されること、ログインできることを確認する。

## 手順8（問題発生時のロールバック）

```bash
# 設定ファイルを復元
sudo cp /root/backups/zabbix_server.conf.bak_<タイムスタンプ> /etc/zabbix/zabbix_server.conf
sudo cp /root/backups/zabbix.conf.php.bak_<タイムスタンプ> /etc/zabbix/web/zabbix.conf.php

# PostgreSQL側も旧パスワードに戻す（旧パスワードを別途安全な場所から確認できる場合のみ）
sudo -u postgres psql -c "ALTER USER zabbix WITH PASSWORD '<旧パスワード>';"

sudo systemctl restart zabbix-server
sudo systemctl reload php8.3-fpm
```

## 手順9: 後片付け

- ターミナルの入力履歴に新パスワードが残っている場合、コマンド履歴をクリアする（`history -c`など）
- `NEWPASS`変数はセッション終了で自動的に消えるが、気になる場合は`unset NEWPASS`

---

## 変更履歴

- 2026-07-05: 初版作成。`.claude/settings.local.json`への平文混入が発覚したことを契機に作成。
