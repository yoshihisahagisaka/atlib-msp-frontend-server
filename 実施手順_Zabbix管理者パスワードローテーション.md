# 実施手順（かんたん版）: Zabbix管理者アカウント（atladmin）パスワードローテーション

最終更新: 2026-07-12
対応する詳細仕様書: `msp-frontend-server/運用手順書_Zabbix管理者パスワードローテーション.md`

## これは何の作業か

月次レポートツールが使う共通アカウント（`atladmin`）のパスワードを、定期的に新しいものに変更する作業。

## いつやるか

3〜6ヶ月に1回、または担当者の異動・退職時、パスワード漏洩の疑いがある場合はすぐに実施する。

## 始める前に

- `atladmin`以外のZabbix管理者アカウントでログインできること（自分自身のパスワードを変える形にはできないため）
- GCP（`msp-zabbix`プロジェクト）のSecret Managerに書き込める権限のアカウントでログインできること
- `msp-frontend-server`にSSH接続できる端末

---

## 手順1: 新しいパスワードを作る

1. **画面/コマンド**: PowerShellを開き、以下をそのまま実行する
   ```powershell
   -join ((48..57)+(65..90)+(97..122) | Get-Random -Count 24 | ForEach-Object {[char]$_})
   ```
2. **確認**: ランダムな24文字の文字列が表示される
3. **操作**: この値を一時的にメモ帳に控える（作業完了後は必ず破棄する。Slack等の残る場所には貼らない）

---

## 手順2: Zabbix側でパスワードを変更する

1. **画面**: `https://zabbix-admin.atlib.jp/`（Googleログイン）にアクセスし、`atladmin`**以外**の管理者アカウントでログインする
2. **操作**: 左メニューの **Administration（管理） > Users（ユーザー）> Users** を開く
3. **操作**: 一覧から `atladmin` をクリックする
4. **操作**: 「Change password」から、手順1で作った新しいパスワードを入力して保存する

---

## 手順3: Secret Managerの値を更新する

作業端末（gcloud認証済み）で行う。

1. **画面/コマンド**: PowerShellで以下を実行し、書き込み権限のあるアカウントでログインし直す
   ```powershell
   gcloud.cmd auth login
   ```
   **注意**: ここで「Googleアカウントのパスワードを入力してください」という画面が出たら、それは通常のWindowsパスワードではない。何度入力してもうまくいかない場合は`Ctrl+C`で中断し、上記コマンドをもう一度実行してブラウザ経由でログインし直すこと
2. **操作**: 以下を1行ずつ実行する（`ここに手順1で生成した新パスワード`の部分を実際の値に置き換える）
   ```powershell
   $passBytes = [Text.Encoding]::UTF8.GetBytes("ここに手順1で生成した新パスワード")
   [IO.File]::WriteAllBytes("$env:TEMP\zabbix_pass_new.txt", $passBytes)
   gcloud.cmd secrets versions add zabbix-api-password --data-file="$env:TEMP\zabbix_pass_new.txt" --project=msp-zabbix
   Remove-Item "$env:TEMP\zabbix_pass_new.txt" -Force
   ```
3. **確認**: エラーなく完了すること
4. **注意**: 上記のコマンドは**必ずそのままコピーして使う**こと。他の方法（`Out-File`など）で書き出すと、見えない文字が混入してログイン失敗の原因になることが過去に実際に起きている

---

## 手順4: 古いセッションをクリアする

1. **画面/コマンド**: 以下をそのまま実行する（`<msp-frontend-serverの外部IP>`は担当エンジニアに確認する）
   ```powershell
   ssh -i "$env:USERPROFILE\.ssh\google_compute_engine" yoshihisa_hagisaka@<msp-frontend-serverの外部IP> "sudo rm -f /tmp/atlib_zbx_token.cache"
   ```
2. **わからない場合**: 以下で最新の外部IPを調べる
   ```powershell
   gcloud compute instances describe zabbix-server --zone=asia-northeast1-a --format="value(networkInterfaces[0].accessConfigs[0].natIP)"
   ```

---

## 手順5: 動作確認

1. **画面**: ブラウザで `https://topology.zabbix.atlib.jp/atlib_monthly_report.html` を開く
2. **確認**: 「顧客選択」ドロップダウンにホストグループの一覧が表示されること
3. **うまくいかない場合**: 本ページの「うまくいかない場合」を参照

---

## 手順6: 後片付け

- **操作**: メモした新パスワードを破棄する

---

## うまくいかない場合

### 「Not authorized」「Incorrect user name or password」エラーになる

- 手順3のコマンドをそのままコピーして使ったか確認する（別の方法で書き出すと文字化けの原因になる）
- 手順2でZabbix側のパスワード変更が実際に保存されているか、Zabbix管理画面で再確認する
- 解決しない場合は担当エンジニアに連絡する

### 前の状態に戻したい（ロールバック）

自分で判断せず、担当エンジニアに連絡する。Secret Manager側とZabbix側の両方を正しい組み合わせに戻す必要があり、片方だけ戻すと不整合が起きる。
