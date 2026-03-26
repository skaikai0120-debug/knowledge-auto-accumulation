# ナレッジ自動蓄積システム

Slack `#knowledge-inbox` チャネルに投稿されたURL付きナレッジを、WordPress カスタム投稿タイプとして自動保存するシステム。

## システム構成

```
Slack → (Cloudflare Tunnel) → WordPress (Docker) → MySQL → 保存
```

| コンテナ | ポート | 用途 |
|---------|--------|------|
| wordpress | localhost:8888 | WordPress本体 |
| db | localhost:3306 | MySQL 8.0 |
| phpmyadmin | localhost:8081 | DB管理画面 |

## セットアップ手順

### 1. リポジトリをクローン

```bash
cd ~/Desktop
git clone https://github.com/skaikai0120-debug/knowledge-auto-accumulation.git
cd knowledge-auto-accumulation
```

### 2. .env を作成

```bash
cp .env.example .env
```

開發から Slack で共有される以下の値を `.env` に設定：

| 変数名 | 説明 | 誰が用意するか |
|--------|------|---------------|
| `SLACK_SIGNING_SECRET` | Slack App 署名シークレット | **開發から共有** |
| `SLACK_TARGET_CHANNEL_ID` | 対象チャンネル ID | **開發から共有** |
| `SLACK_BOT_TOKEN` | Bot Token（`xoxb-` で始まる） | **開發から共有** |
| `CLOUDFLARE_TUNNEL_TOKEN` | Cloudflare Tunnel トークン | **設定不要**（ローカル開発時） |
| その他 DB 系 | `.env.example` のまま | そのまま |

### 3. Docker 起動

```bash
docker compose up -d
```

### 4. 起動確認

```bash
docker compose ps
```

3つのコンテナ（wordpress, db, phpmyadmin）が `running` になっていればOK。

### 5. WordPress 初期設定

ブラウザで http://localhost:8888 にアクセス。

| 項目 | 値 |
|------|-----|
| サイトのタイトル | ナレッジ自動蓄積システム（任意） |
| ユーザー名 | admin |
| パスワード | 任意（忘れないもの） |
| メールアドレス | 任意 |

### 6. 動作確認チェックリスト

- [ ] WordPress 管理画面 http://localhost:8888/wp-admin/ が開ける
- [ ] 左メニューに「ナレッジ」が表示されている
- [ ] phpMyAdmin http://localhost:8081 でDBが見える

## ポート競合に注意

todo-list-system と同時に起動する場合、以下のポートが別になっています：

| システム | WordPress | MySQL | phpMyAdmin |
|---------|-----------|-------|------------|
| ナレッジ（本リポ） | 8888 | 3306 | 8081 |
| ToDo | 8889 | 3307 | 8082 |

MySQL 3306 が他で使われている場合は `docker-compose.yml` のポートを変更してください。

## 開発フロー

```
1. main を最新に: git pull origin main
2. ブランチ作成:   git checkout -b feature/○○
3. 実装・テスト
4. コミット → プッシュ → PR 作成
5. レビュー → マージ
```

### ブランチ命名規則

```
feature/機能名   … 新機能追加
fix/修正内容     … バグ修正
docs/内容        … ドキュメント
```

## ファイル構成

```
├── docker-compose.yml          # Docker構成
├── .env.example                # 環境変数テンプレート
├── wp-content/
│   └── mu-plugins/
│       └── slack-knowledge-collector.php  # メインプラグイン（76KB）
├── tests/
│   └── test-core-functions.php # テスト
└── ナレッジ自動蓄積システムの仕様書v4.txt  # 最新仕様書
```
