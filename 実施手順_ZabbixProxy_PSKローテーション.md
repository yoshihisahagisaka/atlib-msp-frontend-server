# 実施手順（かんたん版）: Zabbix Proxy PSKローテーション

最終更新: 2026-07-12
対応する詳細仕様書: `msp-frontend-server/運用手順書_ZabbixProxy_PSKローテーション.md`

## これは何の作業か

顧客拠点のSensor Edge機器が使っている認証用の鍵（PSK）を、新しいものに交換する作業。

## いつやるか

3〜6ヶ月に1回、または以下のいずれかが起きたとき。

- 封印シールの破損・改ざんを見つけた
- 契約終了・機器返却時（この場合はローテーションではなく「失効」。`Sensor Edge/実施手順_顧客追加フロー.md`の手順10を参照）
- 不正な持ち出し・転用の疑いがある

## 始める前に

**重要**: この作業には、Sensor Edge本体にログインする必要がある。Sensor Edgeは顧客先のネットワーク内にあり直接SSHできないため、少し特殊な接続方法（下記）を使う。**対象機器の現在のLAN IPアドレスが台帳に記録されていない場合、この接続方法自体が使えない**。その場合は自己判断で進めず、担当エンジニアに相談すること（顧客にルーターのDHCP一覧確認を依頼する等の対応が必要になる）。

- Zabbix管理画面（`https://zabbix-admin.atlib.jp/`）にログインできること
- PuTTY等のSSHクライアント
- 対象Sensor EdgeのLAN IPアドレス（台帳を確認、無ければ担当エンジニアに相談）
- 対象顧客のCHISEL_PORT（顧客追加時の台帳を確認）

**Sensor Edgeへの接続方法**:
1. PuTTYの「Session」で Host=`<Sensor EdgeのLAN IP>`、Port=`22` を設定
2. 「Connection > Proxy」で Proxy type=`HTTP`、hostname=`zabbix.atlib.jp`、Port=`<当該顧客のCHISEL_PORT>` を設定
3. 接続する

---

## 手順1: 新しいPSKを作る

**Sensor Edge上で**（上記の接続方法でログイン後に）実行する。

1. **画面/コマンド**: 以下をそのまま実行する
   ```bash
   sudo sh -c "openssl rand -hex 32 > /etc/zabbix/zabbix_proxy.psk.new"
   sudo chown zabbix:zabbix /etc/zabbix/zabbix_proxy.psk.new
   sudo chmod 600 /etc/zabbix/zabbix_proxy.psk.new
   echo "生成完了（内容は表示しない）"
   ```
2. **操作**: 以下を実行し、生成された値を一度だけ画面に表示してメモする
   ```bash
   sudo cat /etc/zabbix/zabbix_proxy.psk.new
   ```
3. **注意**: メモした値は作業完了後に画面・コマンド履歴から消すこと

---

## 手順2: Zabbix管理画面側を更新する

1. **画面**: `https://zabbix-admin.atlib.jp/` にログインする
2. **操作**: **Administration（管理） > Proxies（プロキシ）** を開き、対象のProxy名（例: `atlib-proxy-01`）をクリックする
3. **操作**: **Encryption**タブを開く
4. **操作**: **PSK value**を、手順1でメモした新しい値に書き換える。**PSK identityは変更しない**（valueだけを変える）
5. **操作**: **Update**をクリックして保存する
6. **注意**: 保存した瞬間から、このProxyは一時的に「Unavailable」表示になる（手順3を終えるまでの想定内の状態）

---

## 手順3: Sensor Edge側に反映する

**Sensor Edge上で**実行する。

1. **画面/コマンド**: 以下をそのまま実行する
   ```bash
   sudo mv /etc/zabbix/zabbix_proxy.psk.new /etc/zabbix/zabbix_proxy.psk
   sudo chown zabbix:zabbix /etc/zabbix/zabbix_proxy.psk
   sudo chmod 600 /etc/zabbix/zabbix_proxy.psk
   sudo systemctl restart zabbix-proxy
   sleep 3
   sudo systemctl status zabbix-proxy --no-pager | head -10
   ```
2. **確認**: エラーなく再起動していること

---

## 手順4: 動作確認

1. **画面**: Zabbix管理画面の **Administration > Proxies** 一覧を開く
2. **確認**: 該当プロキシのステータスが数分以内に **「Available」** に戻ること
3. **うまくいかない場合**: 「Unavailable」のまま変わらない場合は、以下の「うまくいかない場合」を参照

---

## 手順5: 後片付け

- **操作**: メモした新PSK valueを破棄する
- **操作**: Sensor Edge側のコマンド履歴に新PSK valueが残っている場合は消す
  ```bash
  history -c
  ```

---

## うまくいかない場合

### 「Unavailable」のまま戻らない

- 手順2でPSK identityを誤って変更していないか確認する（valueのみ変更が正しい）
- Sensor Edge上で以下を実行し、認証エラーが出ていないか確認する
  ```bash
  sudo journalctl -u zabbix-proxy -n 30 --no-pager
  ```
- `/etc/zabbix/zabbix_proxy.psk`の所有者・権限（`zabbix:zabbix`、600）が崩れていないか確認する
- 解決しない場合は担当エンジニアに連絡する

### 旧い値に戻したい

旧PSK valueをメモしていなかった場合、元に戻すことはできない。担当エンジニアに連絡し、手順1からやり直す（Zabbix Server側で新しいPSK valueを再度生成し直す）。
