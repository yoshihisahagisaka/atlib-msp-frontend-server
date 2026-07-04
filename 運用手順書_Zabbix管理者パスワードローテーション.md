# Zabbix管理者アカウント（atladmin）パスワードローテーション手順書

最終更新: 2026-07-04
関連ファイル: `/var/www/html/api-bridge.php`（msp-frontend-server、ローカル控え: `backups/api-bridge.php`）
関連ドキュメント: [msp_frontend_design.md](./msp_frontend_design.md)

## 前提となる構成

- 対象アカウント: Zabbixユーザー `atladmin`（サービスアカウント、月次レポートツールが使用）
- 認証情報の保管場所: GCP Secret Manager（project: `msp-zabbix`）
  - `zabbix-api-user`（ユーザー名。通常は変更不要）
  - `zabbix-api-password`（パスワード。本手順でローテーションする対象）
- 認証情報を使うアプリ: `api-bridge.php`（msp-frontend-server上、`/var/www/html/api-bridge.php`）が実行時にSecret Managerから取得
- セッションキャッシュ: `/tmp/atlib_zbx_token.cache`（msp-frontend-server上、Zabbixログインセッショントークンを6時間キャッシュ）
- msp-frontend-serverへのSSH: `gcloud compute ssh msp-frontend-server --zone=asia-northeast1-a --tunnel-through-iap`（またはOpenSSH + `~/.ssh/google_compute_engine`鍵）

**推奨頻度**: 3〜6ヶ月に1回、または担当者の異動・退職時、認証情報の漏洩が疑われる場合は都度実施。

---

## 手順1: 新しいパスワードを生成する

作業端末で以下を実行し、強固なパスワードを生成する（例: 24文字のランダム文字列）。

```powershell
-join ((48..57)+(65..90)+(97..122) | Get-Random -Count 24 | ForEach-Object {[char]$_})
```

生成した値は、手順2・手順3で使うまで一時的にのみメモし、作業完了後は破棄する（Slack等の恒久的に残る場所に貼らない）。

---

## 手順2: Zabbix側でパスワードを変更する

1. `https://zabbix-admin.atlib.jp/`（Cloud IAP経由）にアクセスし、Googleログイン後、Zabbix管理画面にログインする
2. **管理（Administration） > ユーザー（Users） > ユーザー（Users）** を開く
3. `atladmin` をクリック
4. 「パスワード変更」（Change password）から、手順1で生成した新しいパスワードを入力して保存する

※ atladmin以外の管理者アカウントでログインして変更すること（自分自身のパスワードを変更する形にならないよう注意）。

---

## 手順3: Secret Managerのシークレットを更新する

作業端末（gcloud認証済み）で実行する。

### 手順3-0: gcloud認証を確認する

Secret Managerへの書き込み権限を持つアカウントでログインし直す。

```powershell
gcloud.cmd auth login
```

**注意（パスワード入力プロンプトが出た場合）**: `gcloud secrets versions add`などの機密操作を実行すると、`Reauthentication required. Please enter your password:`という**Googleアカウントのパスワード**を求めるプロンプトが表示されることがある（Windowsのパスワードではない）。これに何度入力しても通らない場合は、`Ctrl+C`で中断し、上記の`gcloud.cmd auth login`でブラウザ経由の再認証をやり直すこと。2段階認証・SSOを使っているアカウントでは、この場でのパスワード直接入力では通らないことがある（2026-07-05に実際に発生）。

### 手順3-1: シークレットを更新する

```powershell
# 新しいパスワードをファイルに書き出す（BOMなしで書き出すこと。文字化け・認証失敗の原因になる）
$passBytes = [Text.Encoding]::UTF8.GetBytes("ここに手順1で生成した新パスワード")
[IO.File]::WriteAllBytes("$env:TEMP\zabbix_pass_new.txt", $passBytes)

# 新バージョンとして登録（既存バージョンは自動的に無効化されず残る。ロールバック用に保持される）
gcloud.cmd secrets versions add zabbix-api-password --data-file="$env:TEMP\zabbix_pass_new.txt" --project=msp-zabbix

# ローカルの一時ファイルを削除
Remove-Item "$env:TEMP\zabbix_pass_new.txt" -Force
```

**重要**: `-Encoding utf8`を指定した`Out-File`ではなく、上記のように`[IO.File]::WriteAllBytes`を使うこと。Windows PowerShell 5.1の`Out-File -Encoding utf8`はUTF-8 BOM付きで書き出すため、Secret Managerに登録した値の先頭に不可視文字が混入し、Zabbixログインが失敗する原因になる（2026-07-04に実際に発生した障害）。

**注意（実行ポリシーエラー）**: 通常のPowerShellウィンドウでは実行ポリシーが既定で`Restricted`相当になっており、`gcloud`（実体は`gcloud.ps1`）が「このシステムではスクリプトの実行が無効になっている」エラーで弾かれることがある。その場合は上記のように`gcloud`の代わりに`gcloud.cmd`を使うか、事前に`Set-ExecutionPolicy -Scope CurrentUser -ExecutionPolicy RemoteSigned`を実行しておくこと。

---

## 手順4: セッションキャッシュをクリアする

パスワード変更前にキャッシュされた古いセッショントークンが残っていると、最大6時間、切り替わりが遅れる可能性がある。即座に切り替えるため、キャッシュファイルを削除する。

```powershell
ssh -i "$env:USERPROFILE\.ssh\google_compute_engine" yoshihisa_hagisaka@<msp-frontend-serverの外部IP> "sudo rm -f /tmp/atlib_zbx_token.cache"
```

---

## 手順5: 動作確認

1. ブラウザで `https://topology.zabbix.atlib.jp/atlib_monthly_report.html`（Cloud IAP経由）を開き、「顧客選択」ドロップダウンにホストグループ一覧が表示されることを確認する
2. うまく表示されない場合は、手順6のトラブルシューティングを参照

サーバー上で直接確認したい場合は、msp-frontend-server内から以下を実行する（IAPを経由しない、ローカル確認用）。

```bash
curl -sk -X POST https://localhost/api-bridge.php \
  -H 'Host: topology.zabbix.atlib.jp' \
  -H 'Content-Type: application/json' \
  -d '{"jsonrpc":"2.0","method":"hostgroup.get","params":{"output":["groupid","name"]},"id":1}'
```

`"result":[...]` が返れば成功。`"error"`が返る場合は手順6を参照。

---

## 手順6: トラブルシューティング

### `"Not authorized"` または `"Incorrect user name or password"` エラーになる

- 手順3のSecret Manager登録時にBOM付きで書き出していないか確認する（`[IO.File]::WriteAllBytes`を使ったか）
- 以下で実際に取得される値の文字数を確認し、想定と一致するか確認する（値そのものは出力しないこと）

```bash
# msp-frontend-server上で実行
TOKEN=$(curl -s -H 'Metadata-Flavor: Google' 'http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/token' | python3 -c 'import sys,json;print(json.load(sys.stdin)["access_token"])')
curl -s -H "Authorization: Bearer $TOKEN" 'https://secretmanager.googleapis.com/v1/projects/msp-zabbix/secrets/zabbix-api-password/versions/latest:access' \
  | python3 -c 'import sys,json,base64; d=json.load(sys.stdin); print("pass_len=" + str(len(base64.b64decode(d["payload"]["data"]))))'
```

- 手順2でZabbix側の変更が正しく保存されているか、Zabbix管理画面で再確認する

### ロールバック（変更前の状態に戻す）

Secret Managerは旧バージョンを自動削除しないため、直前のバージョンに戻すことで即座にロールバックできる。

```powershell
# バージョン一覧を確認
gcloud.cmd secrets versions list zabbix-api-password --project=msp-zabbix

# 特定の旧バージョンを再度「latest」として使いたい場合は、そのバージョンの内容を新バージョンとして追加し直す
# （Secret Managerには「特定バージョンをlatestに戻す」直接的な機能はないため、
#   旧バージョンの内容を取得し、新バージョンとして再登録する）
```

ただし、Zabbix側のパスワード自体を手順2で既に変更している場合、Secret Manager側だけ戻しても不整合になる。ロールバックする場合は、Zabbix側のパスワードも手順2の操作で旧パスワードに戻すこと。

---

## 手順7: 後片付け

- 新パスワードをメモした場合は破棄する
- 必要に応じて、2世代以上前の古いSecret Managerバージョンを無効化する（削除はしない。監査目的で履歴は残す）

```powershell
gcloud.cmd secrets versions disable <古いバージョン番号> --secret=zabbix-api-password --project=msp-zabbix
```

---

## 変更履歴

- 2026-07-04: 初版作成。api-bridge.phpの認証情報をSecret Manager移行した際に、BOM混入による認証失敗を経験したため、その回避策を手順に明記。
- 2026-07-05: 通常のPowerShellウィンドウで`gcloud`実行時にPSSecurityException（実行ポリシー制限）が発生したため、`gcloud.cmd`使用に統一。
- 2026-07-05: 手順3にgcloud認証確認・再認証の手順（手順3-0）を追加。実行時にGoogleアカウントパスワードを求める再認証プロンプトが出るケースがあり、その対処法を明記。
