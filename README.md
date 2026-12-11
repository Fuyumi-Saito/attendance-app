# 勤怠管理アプリ

一般ユーザーが出退勤・休憩を記録し、勤怠の確認や修正申請を行えるアプリです。
管理者はスタッフの勤怠を確認・修正し、修正申請を承認できます。

## 主な機能

- 一般ユーザー：メール認証、打刻、勤怠の一覧・詳細、修正申請、マイ勤怠レポート
- 管理者：日別の勤怠一覧、スタッフ別の月次勤怠、勤怠の直接修正、修正申請の承認、CSV出力
- 勤怠API：一覧・詳細の取得、Sanctum認証付きの登録・更新・削除

## 環境構築

Docker Desktopを起動し、このプロジェクトのルートディレクトリで以下を実行してください。
初回セットアップ用の手順です。

### 1. 環境設定を作る

```bash
cp .env.example .env
```

このコマンドは `.env` がまだない場合に実行してください。
LaravelからMySQLへの接続には `DB_HOST=mysql` を使用します。

Sailで使うローカル開発用のDB設定は `.env.example` に含まれています。
新規セットアップでは、`.env` を作成したあとにDBのユーザー名や
パスワードを手動で変更する必要はありません。

### 2. PHPの依存パッケージをインストールする

```bash
docker run --rm \
  -u "$(id -u):$(id -g)" \
  -v "$(pwd):/var/www/html" \
  -w /var/www/html \
  laravelsail/php82-composer:latest \
  composer install --ignore-platform-reqs
```

### 3. Sailを起動し、データベースを準備する

まず、Sailを起動し、アプリキーを作成します。

```bash
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
```

次に、MySQLの起動状態を確認します。

```bash
./vendor/bin/sail ps
```

`mysql` の `STATUS` が `health: starting` の場合は、少し待ってから
`./vendor/bin/sail ps` をもう一度実行してください。

`mysql` が `healthy` になったら、次のコマンドでテーブルを作成し、
動作確認用の初期データを登録します。

```bash
./vendor/bin/sail artisan migrate --seed
```

`migrate --seed` は、新しい開発用データベースにテーブルを作り、
動作確認用のユーザー・勤怠・修正申請データを登録します。
MySQLが起動直後で接続できない場合は、起動を待ってから実行してください。

### 4. Viteを起動する

```bash
./vendor/bin/sail npm ci
./vendor/bin/sail npm run dev
```

`npm run dev` を実行したターミナルは、画面を確認している間は開いたままにしてください。

### 5. ログイン画面を開く

| 画面                   | URL                          |
| ---------------------- | ---------------------------- |
| 一般ユーザーのログイン | http://localhost/login       |
| 管理者のログイン       | http://localhost/admin/login |

### 動作確認用アカウント

初回セットアップの `migrate --seed` で登録される開発用アカウントです。

| 権限         | ログイン画面   | メールアドレス | パスワード     |
| ------------ | -------------- | -------------- | -------------- |
| 一般ユーザー | `/login`       | （確認した値） | （確認した値） |
| 管理者       | `/admin/login` | （確認した値） | （確認した値） |

会員登録後の認証メールは、[Mailpit](http://localhost:8025) で確認できます。

## ER図

![勤怠管理アプリのER図](public/images/attendance-er-diagram.png)
