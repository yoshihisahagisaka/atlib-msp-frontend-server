# Zabbix Proxy PSKローテーション手順書

最終更新: 2026-07-12
対象: 顧客拠点のSensor Edge上で稼働するZabbix ProxyのPSK（事前共有鍵）
関連ドキュメント: [Sensor Edge/運用手順書_顧客追加フロー.md](../Sensor%20Edge/運用手順書_顧客追加フロー.md)（手順3・手順5・手順10）

## 前提となる構成

- 対象: 顧客ごとに個別のZabbix Proxy（例: `atlib-proxy-01`）が持つPSK identity・PSK value
- PSK identityの命名規則: `PSK-CUSTOMER-<顧客ID>`（`Sensor Edge/運用手順書_顧客追加フロー.md`手順3の`NEW_PSK_ID`）
- PSK valueの保管場所: Sensor Edge上の`/etc/zabbix/zabbix_proxy.psk`（32バイトの16進数文字列、`openssl rand -hex 32`で生成）
- Zabbix Server側の設定場所: Administration > Proxies > 該当Proxy > Encryptionタブ

**推奨頻度**: atladmin・DBパスワードと同様、3〜6ヶ月に1回、または以下のタイミングで都度実施。
- 封印シールの破損・改ざんを検知した時
- 契約終了・機器返却時（この場合はローテーションではなく失効。`運用手順書_顧客追加フロー.md`手順10を参照）
- その他、不正な持ち出し・転用の疑いが生じた時

---

## 前提条件（重要）: Sensor Edgeへのリモートアクセス経路

このローテーション作業は、**Sensor Edge本体にログインして`/etc/zabbix/zabbix_proxy.psk`を書き換える必要がある**。Sensor Edgeは顧客先のプライベートネットワーク内にあり、`運用手順書_顧客追加フロー.md`が前提とする通り直接SSHはできない。

`InfraVision_Launcher_Template.bat`のコメントにある通り、Sensor Edge自身が動かすtinyproxy（HTTP CONNECTプロキシ）経由で、**Sensor Edge自身のLAN IPアドレスのSSHポート(22)へ折り返して接続する**ことで到達できる（tinyproxyはSensor Edgeのネットワーク位置から任意の宛先へCONNECTするため、宛先にSensor Edge自身のLAN IPを指定すれば自分自身のsshdに到達する）。

PuTTYの設定例:
- Session: Host=`<Sensor EdgeのLAN IP>`, Port=`22`
- Connection > Proxy: Proxy type=`HTTP`, hostname=`zabbix.atlib.jp`, Port=`<当該顧客のCHISEL_PORT>`

**課題**: この方法には、Sensor Edge自身の現在のLAN IPアドレスを事前に知っている必要があるが、現状DHCPで自動取得する構成（`運用手順書_顧客追加フロー.md`手順3のF項）のため、台帳にこのIPが記録されていない場合は把握できない。

**恒久対応の推奨**: 今後の新規展開時は、顧客のルーターでSensor EdgeのMACアドレスに対しDHCP予約（固定IP割当）を設定してもらうか、`netplan`側で固定IPを設定し、そのIPを顧客台帳（`customer_ledger.csv`と同様の管理台帳）に記録しておくことを推奨する。既存展開済みの機器でIPが不明な場合は、顧客に依頼してルーターのDHCPクライアント一覧から該当機器（ホスト名`NEW_HOSTNAME`で設定した名前、例: `atlib-proxy-01`）のIPを確認してもらう。

---

## 手順1: 新しいPSKを生成する

Sensor Edgeへの接続後、**Sensor Edge上で**実行する（`運用手順書_顧客追加フロー.md`のconfig.txt E項と同じ方法）。

```bash
sudo sh -c "openssl rand -hex 32 > /etc/zabbix/zabbix_proxy.psk.new"
sudo chown zabbix:zabbix /etc/zabbix/zabbix_proxy.psk.new
sudo chmod 600 /etc/zabbix/zabbix_proxy.psk.new
echo "生成完了（内容は表示しない）"
```

新しい値を確認するため、この時点で一度だけ内容を表示してメモする（作業完了後は画面・履歴から消すこと）。

```bash
sudo cat /etc/zabbix/zabbix_proxy.psk.new
```

---

## 手順2: Zabbix Server側でPSK valueを更新する

1. `https://zabbix-admin.atlib.jp/`（Cloud IAP経由）にアクセスし、Zabbix管理画面にログインする
2. **Administration（管理） > Proxies（プロキシ）** を開き、対象のProxy名（例: `atlib-proxy-01`）をクリック
3. **Encryption**タブを開く
4. **PSK value**を、手順1で生成した新しい値に書き換える（**PSK identityは変更しない**、value（鍵の値）のみ更新する）
5. **Update**（更新）をクリックして保存する

> 保存した瞬間から、Zabbix ServerはこのProxyに対して新しいPSK valueでの認証を要求する。手順3でSensor Edge側を更新するまでの間、当該Proxyは「Unavailable」表示になる（想定内の一時的な状態）。

---

## 手順3: Sensor Edge側にPSKを反映する

**Sensor Edge上で**実行する。

```bash
# 既存ファイルを新しい値で置き換える
sudo mv /etc/zabbix/zabbix_proxy.psk.new /etc/zabbix/zabbix_proxy.psk
sudo chown zabbix:zabbix /etc/zabbix/zabbix_proxy.psk
sudo chmod 600 /etc/zabbix/zabbix_proxy.psk

# zabbix-proxyサービスを再起動して新しいPSKで再接続させる
sudo systemctl restart zabbix-proxy
sleep 3
sudo systemctl status zabbix-proxy --no-pager | head -10
```

---

## 手順4: 動作確認

Zabbix管理画面の **Administration > Proxies** 一覧で、該当Proxyのステータスが数分以内に「Available（使用可能）」に戻ることを確認する。

`Unavailable`のまま変化しない場合は手順5（トラブルシューティング）を参照。

---

## 手順5: トラブルシューティング

### `Unavailable`のまま戻らない

- 手順2のPSK identityを誤って変更していないか確認する（identityは変更不要、valueのみ）
- Sensor Edge側で`sudo journalctl -u zabbix-proxy -n 30 --no-pager`を確認し、`ZBX_TCP_READ() failed`や認証エラーが出ていないか確認する
- `/etc/zabbix/zabbix_proxy.psk`のパーミッション（`zabbix:zabbix`、600）が崩れていないか確認する

### ロールバック（変更前の状態に戻す）

手順1で生成した新しい値のみ破棄し、旧PSK valueに戻す。旧値を事前にメモしておらず破棄済みの場合、Zabbix Server側で新規に別のPSK valueを再生成し、手順2〜4を最初からやり直す（PSKには「以前の値に戻す」直接的な機能はないため、旧値をどこかに残していない限り実質的に「もう一度ローテーションする」形になる）。

---

## 手順6: 後片付け

- 新PSK valueをメモした場合は破棄する
- Sensor Edge側のコマンド履歴に新PSK valueが残っている場合、`history -c`でクリアする

---

## 変更履歴

- 2026-07-12: 初版作成。atladmin・DBパスワードのローテーション手順書と同じ構成で新設。Sensor Edgeへのリモートアクセス経路（tinyproxy折り返し）が現状LAN IP未把握のため確立していない課題を明記し、恒久対応（DHCP予約・台帳記録）を推奨事項として記載した。
