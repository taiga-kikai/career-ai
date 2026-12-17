# Career AI アーキテクチャ案内

Career AIがどの部品で動き、ブラウザーの操作が画面表示やデータ保存につながるまでに何が起きるのかを、初めて読む人にも追えるように説明します。コードの場所を探すときは[ファイル案内](CODE_MAP.md)、人に機能を紹介するときは[機能紹介ガイド](FEATURE_TOUR.md)、起動や環境変数を設定するときは[README](../README.md)も参照してください。

## 1. まず全体像

Career AIは、Laravelを中心にしたサーバー側レンダリングのWebアプリです。画面、入力確認、データベース処理、外部サービス接続を1つのLaravelアプリケーションにまとめています。

利用者のブラウザーがLaravelへページ表示や保存を依頼します。Laravelはログイン状態と入力内容を確認し、必要に応じてデータベースや外部サービスと通信します。その後、Bladeという画面テンプレートからHTMLを作ってブラウザーへ返します。

```mermaid
flowchart LR
    person[利用者] --> browser[ブラウザー]
    browser -->|ページ表示、登録、編集| render[Render上のWebアプリ]
    subgraph app[Laravelアプリケーション]
        apache[ApacheとPHP]
        routes[ルート定義]
        middleware[認証などの共通処理]
        controllers[コントローラー]
        models[モデルとデータ処理]
        blade[Blade画面]
        assets[CSSとJavaScript]
        parser[ES整理処理]
        calendar[カレンダー連携処理]
    end
    render --> apache --> routes --> middleware --> controllers
    controllers --> models
    controllers --> blade --> browser
    browser --> assets
    controllers --> parser
    controllers --> calendar
    models -->|通常の保存先| neon[(Neon PostgreSQL)]
    parser -->|ES整理を依頼した場合| gemini[Google Gemini API]
    calendar -->|本人が連携した場合| google[Google Calendar API]
```

この図の「CSSとJavaScript」はブラウザーで動くファイルです。Laravelの画面の一部として配信されます。Career AIには、独立して動くReactアプリや別のフロントエンドAPIサーバーはありません。

### リポジトリに記録されている実行環境

| 場所 | 現在の設定 |
| --- | --- |
| `composer.json` | PHPは`^8.3`、Laravelは`^13.17`を要求します。 |
| `Dockerfile` | RenderのPHP実行環境は`php:8.5.13-apache-bookworm`です。Node.js 26はCSS・JavaScriptのビルド段階で使います。 |
| `render.yaml` | RenderのDocker Web ServiceとしてSingaporeリージョン、Freeプランを指定しています。 |
| `package.json` | ViteとTailwind CSSを使って公開用フロントエンドアセットを生成します。 |

これらはリポジトリ内の設定値です。稼働中のサービスが同じ設定で動いているかは、Renderのデプロイ履歴と環境設定でも確認してください。

## 2. 何がどこを担当するか

| 部品 | 初心者向けの役割 | 主なファイル |
| --- | --- | --- |
| ブラウザー | 画面を表示し、入力内容を送ります。 | 利用者のPC・スマートフォン |
| ApacheとPHP | RenderでWebリクエストを受け取り、Laravelを実行します。 | `Dockerfile`、`public/index.php` |
| ルート | URLとHTTPメソッドを、実際の処理へ結び付けます。 | `routes/web.php` |
| Middleware | コントローラーの前後に共通処理を行います。ログイン確認やNeon利用時間の推定記録などがあります。 | `bootstrap/app.php`、`app/Http/Middleware/` |
| Controller | 入力を検証し、必要な処理を呼び出し、画面またはJSONを返します。 | `app/Http/Controllers/` |
| Model | データベースの表をPHPから読み書きし、データ同士の関係を表します。 | `app/Models/` |
| Migration | データベースに必要な表・列・関連をコードで定義します。 | `database/migrations/` |
| Blade | Laravelがブラウザー向けHTMLを組み立てるテンプレートです。 | `resources/views/` |
| CSS・JavaScript | 見た目や、入力補助・一部の画面内更新を担当します。 | `resources/css/app.css`、`resources/js/app.js`、画面別Blade内の処理 |
| Service・Parser | Googleとの通信など、まとまった外部連携処理をControllerから分離します。 | `app/Services/`、`app/EsQuestionParser.php` |
| Vite・npm | CSSとJavaScriptを公開用ファイルへまとめる開発・ビルド用の仕組みです。 | `package.json`、`vite.config.js` |

### 画面を表示する一般的な順番

```mermaid
sequenceDiagram
    actor User as 利用者
    participant Browser as ブラウザー
    participant Route as routes/web.php
    participant Middleware as Middleware
    participant Controller as Controller
    participant Model as Model
    participant DB as データベース
    participant Blade as Blade

    User->>Browser: 画面を開く、またはフォームを送信
    Browser->>Route: URLとHTTPメソッドを送る
    Route->>Middleware: 認証などを確認
    Middleware->>Controller: 対象の処理へ渡す
    Controller->>Controller: 入力を検証し必要な処理を決める
    Controller->>Model: データの取得または保存を依頼
    Model->>DB: SQLを実行
    DB-->>Model: 保存結果または検索結果
    Model-->>Controller: PHPのデータとして返す
    Controller->>Blade: 画面に必要なデータを渡す
    Blade-->>Browser: HTMLを返す
    Browser-->>User: 画面を表示
```

これはよく使われる経路です。Geminiのようにブラウザー内のJavaScriptから非同期に呼び出し、結果を画面の一部へ反映する処理もあります。

## 3. 利用者のデータがどのようにつながるか

利用者は企業・応募記録を中心に、ES、面接準備、予定を関連付けて管理します。企業プロフィールは応募先と結び付きますが、同じ利用者が同じ会社に複数の応募記録を持つ場合はプロフィールを共有できます。

```mermaid
erDiagram
    USERS ||--o{ CAREER_APPLICATIONS : owns
    USERS ||--o{ APPLICATION_DOCUMENTS : owns
    USERS ||--o{ INTERVIEW_PREPARATIONS : owns
    USERS ||--o{ SCHEDULE_EVENTS : owns
    USERS ||--o{ COMPANY_PROFILES : owns
    USERS ||--o{ APPLICATION_STATUS_OPTIONS : owns
    USERS ||--o{ USER_INVITATIONS : creates
    CAREER_APPLICATIONS ||--o{ APPLICATION_DOCUMENTS : has
    CAREER_APPLICATIONS ||--o| INTERVIEW_PREPARATIONS : has
    CAREER_APPLICATIONS ||--o{ SCHEDULE_EVENTS : may_link
    CAREER_APPLICATIONS }o--o| COMPANY_PROFILES : may_share
    USERS ||--o{ RESEARCH_CONVERSATIONS : owns_legacy
    CAREER_APPLICATIONS o|--o{ RESEARCH_CONVERSATIONS : may_reference_legacy
```

図の`||`や`o{`はデータの個数を表す記号です。たとえば`USERS ||--o{ CAREER_APPLICATIONS`は、1人の利用者が応募記録を複数持てることを示します。面接準備は応募記録ごとに最大1件です。予定は応募記録に結び付けず、個人予定として登録することもできます。

| 表 | 何を保存するか | 主なつながり |
| --- | --- | --- |
| `users` | アカウント、PINのハッシュ、Googleカレンダー更新トークン | 利用者所有の記録すべての親 |
| `career_applications` | 企業名、応募区分、選考状況、メモ、結果予定日 | ES、面接準備、予定、企業プロフィール |
| `application_documents` | ES原文と、整理後の設問・回答 | 1つの応募記録に複数の書類を付けられます |
| `interview_preparations` | 自己紹介、志望動機、強み、練習質問など | 1つの応募記録につき最大1件です |
| `schedule_events` | 面接・説明会・締切などの日時、場所、完了状態 | 応募記録との関連は任意です |
| `company_profiles` | 初任給、年収、残業、休日、福利厚生など | 利用者ごとに会社名を一意にし、応募記録から参照します |
| `application_status_options` | 利用者が追加した選考状況の表示名 | 利用者と選考区分に属します |
| `user_invitations` | 招待リンクのトークンハッシュ、有効期限、使用日時 | 発行した利用者に結び付きます |
| `research_conversations`、`company_researches` | 以前の企業研究機能向けのデータ構造 | 現在の企業情報比較画面は`company_profiles`を使います |
| `neon_usage_estimates` | Neon Freeプランの利用時間を推定するための記録 | 就活データとは別の運用補助です |
| `sessions`、`cache`、`jobs`など | Laravelが用意するセッション・キャッシュ・キューの標準テーブル | 現在のRender設定はファイルセッション、ファイルキャッシュ、同期キューを使うため、これらのDBテーブルを通常のWeb処理では使いません |

正確な列名や型は各Migrationを参照してください。代表的な入口は`database/migrations/`です。Migrationはデータベースの設計履歴なので、コードを読む際は古いMigrationと後から列を加えたMigrationを合わせて確認します。

## 4. アカウントとデータ分離

1. ログイン画面でメールアドレスと4桁または6桁のPINを入力します。
2. `AuthController`が形式を検証し、短時間の連続試行を制限します。
3. Laravelの認証機能でPINに対応するハッシュを照合します。PINそのものは平文で保存しません。
4. 認証成功後にセッションIDを更新します。保護されたURLには`routes/web.php`の`auth` Middlewareが必要です。
5. 就活データのModelには`OwnedByCurrentUser`という共通処理が使われています。検索時にログイン利用者の`user_id`を絞り込み、新規登録時に所有者IDを付けます。

```mermaid
flowchart TD
    input[メールとPINを入力] --> auth[AuthControllerで検証]
    auth -->|成功| session[ログインセッションを更新]
    session --> route[auth付きルートへアクセス]
    route --> scope[Modelのuser_id条件]
    scope --> own[(本人のデータだけ取得)]
```

データ分離は複数の場所で支えています。Modelの共通スコープ、Controllerの入力検証、関連IDの所有者確認、データベースの外部キーを組み合わせています。素のDBクエリを使う箇所は共通スコープが自動で付かないため、Controller側で`user_id`を明示的に条件へ加えます。

この仕組みは、対象Modelで共通スコープが有効になることを前提にしています。新しい利用者データを追加するときは、Migrationに所有者列と外部キーを設け、Modelのスコープ適用とControllerの所有者確認を合わせて確認してください。

## 5. 企業・応募情報を保存するとき

応募先を追加・編集する代表的な流れです。

1. `resources/views/applications.blade.php`で企業名や選考状況を入力します。
2. `routes/web.php`の`POST /applications`または`PATCH /applications/{application}`がControllerを選びます。
3. `ApplicationManagementPreviewController`がカテゴリ、企業名、選考状況、メモなどを検証します。
4. 同名または似た企業名が見つかれば、ブラウザー上で保存前の確認を表示します。最終的な保存判断は利用者が行います。
5. `CareerApplication`が応募情報を保存します。企業プロフィールが必要な場合は、利用者のプロフィールから検索または作成して応募記録へ結び付けます。
6. 応募先の変更と関連プロフィール・予定の同期が必要な更新では、DBトランザクションでまとめて扱います。途中で失敗した場合は、変更をまとめて取り消します。
7. 成功時は応募一覧へ戻り、更新内容を表示します。

```mermaid
sequenceDiagram
    actor User as 利用者
    participant View as applications.blade.php
    participant Route as routes/web.php
    participant Controller as ApplicationManagementPreviewController
    participant DB as PostgreSQLまたはローカルDB

    User->>View: 応募先を入力して保存
    View->>Route: POSTまたはPATCH
    Route->>Controller: 認証済みリクエストを渡す
    Controller->>Controller: 入力、区分、選考状況を検証
    Controller->>DB: トランザクション内で応募情報を更新
    Controller->>DB: 企業プロフィールや関連予定を同期
    DB-->>Controller: 成功またはデータベース例外
    Controller-->>View: 成功メッセージまたはエラー応答
```

応募先の保存エラーを調べるときは、`ApplicationManagementPreviewController.php`の`store()`と`update()`、関連するMigration、Renderのアプリケーションログを順に確認します。ログには原因調査に必要な段階やSQLSTATEを残す場合があります。APIキーや入力したES本文などの秘密情報をログへ追加しないことが重要です。

## 6. ESを設問ごとに整理するとき

現在のGemini機能は、ESの添削や採点ではなく、貼り付けた文章を設問と回答の組に分ける補助です。AIに送る前にLaravel側で設問ごとへ分割する設計ではありません。

```mermaid
sequenceDiagram
    actor User as 利用者
    participant Browser as documents/form.blade.php
    participant Controller as ApplicationDocumentController
    participant Parser as EsQuestionParser
    participant Gemini as Google Gemini API

    User->>Browser: ESの全文を貼り付け、整理を実行
    Browser->>Controller: POST /documents/parseで全文を送る
    Controller->>Controller: raw_textの型と長さを検証
    Controller->>Parser: 検証済みの全文を渡す
    alt APIキーが設定されている
        Parser->>Gemini: モデル、指示文、JSON形式を送信
        Gemini-->>Parser: 設問と回答を含む応答
        Parser->>Parser: 応答JSONを読み画面用データに整える
    else APIキー未設定、通信失敗、応答エラー
        Parser->>Parser: ローカルの簡易ルールで分割
    end
    Parser-->>Controller: questions、source、message
    Controller-->>Browser: JSON形式の整理結果
    Browser-->>User: 結果を入力欄へ反映し、編集可能にする
    User->>Browser: 内容を確認・修正して保存
```

処理を担当する主な場所は次のとおりです。

| 順番 | 場所 | 役割 |
| --- | --- | --- |
| 1 | `resources/views/documents/form.blade.php` | 全文をブラウザーから送信し、読み込み表示や二重送信防止を行います。返った設問を画面へ反映します。 |
| 2 | `routes/web.php` | `POST /documents/parse`をParser処理へつなぎます。 |
| 3 | `ApplicationDocumentController::parse()` | 本文を最大50,000文字で検証し、Parserを呼びます。 |
| 4 | `app/EsQuestionParser.php` | Gemini API呼び出し、JSON読み取り、エラー時のローカル整理を行います。 |
| 5 | `config/services.php` | `GEMINI_API_KEY`、モデル名、APIバージョンの設定を読みます。 |
| 6 | `ApplicationDocumentController::store()`または`update()` | 利用者が確認したES原文と質問・回答をDBへ保存します。 |

GeminiリクエストはLaravelサーバーからGoogleへ送ります。APIキーをブラウザーへ渡しません。APIリクエストには`store: false`を指定しています。無料枠のデータ取り扱いはGoogle側の規約や設定にも関係するため、個人情報や送信したくない情報を除いて利用してください。Google側の地域制限、利用上限、通信障害などで失敗した場合は、ログへモデル名と安全なエラー情報を記録し、ローカル簡易整理へ切り替えます。結果は誤ることがあるため、保存前の確認が必要です。

## 7. Googleカレンダーへ予定を登録するとき

1. `GoogleCalendarController::connect()`がOAuth開始前に、機能設定と利用者を確認します。
2. アプリはランダムな`state`をセッションに置き、本人のGoogle許可画面へ移動します。
3. Googleから戻ったときに、アプリは`state`を照合して認可コードをトークンへ交換します。
4. 更新トークンは`users`表に暗号化して保存します。暗号化にはLaravelの`APP_KEY`が関係するため、本番環境でこの値を紛失するとトークンを復号できません。
5. 予定同期時に`GoogleCalendarService`が一時アクセストークンを取得し、Google Calendar APIへ予定を作成または更新します。
6. Google側の予定IDを`ScheduleEvent`にも保存します。次回の同期では同じGoogle予定を更新するために使います。

OAuthの入口は`routes/web.php`、利用者の同意や戻り処理は`GoogleCalendarController.php`、HTTP通信は`app/Services/GoogleCalendarService.php`にあります。共有デモアカウントでは、個人のGoogleカレンダーへ誤接続しないよう連携を制限しています。

## 8. データベースの種類とデータの保存先

アプリはLaravelのデータベース接続設定を使います。ローカル開発ではSQLiteやMySQLを選べます。公開版ではRenderの環境変数`DB_URL`からNeon PostgreSQLへ接続する構成です。

```mermaid
flowchart LR
    dev[開発PC] -->|.envの接続設定| localdb[(SQLiteまたはMySQL)]
    github[GitHubのmain更新] -->|自動デプロイ設定| render[Render Docker Web Service]
    browser[利用者のブラウザー] --> render
    render -->|DB_URLが設定済み| neon[(Neon PostgreSQL)]
    render -->|DB_URLがない場合| temporary[(一時SQLite /tmp/career-ai.sqlite)]
```

ローカルDBとNeonは別の保存先です。ローカルで加えた変更が公開DBへ自動で反映されることはありません。Renderで`DB_URL`が設定されていないと、起動設定は一時SQLiteを使います。一時領域のデータは再起動や再デプロイで失われる可能性があります。

データベースの設定場所は`config/database.php`、秘密情報を置く場所はローカルの`.env`またはホスティングの環境変数です。Neonの接続URLはパスワードを含むため、GitHubやチャット、公開ログへ貼らないでください。

## 9. GitHubからRenderへ公開するまで

Renderはリポジトリ直下の`render.yaml`をBlueprint設定として使います。現在の構成はDockerを使うWebサービスです。

```mermaid
flowchart TD
    source[GitHub mainブランチ] --> build[RenderがDockerfileを使ってイメージを作成]
    build --> composer[ComposerでPHP依存パッケージを準備]
    build --> vite[NodeとnpmでCSS・JavaScriptをビルド]
    composer --> image[Apache、PHP、Laravel、公開アセットを含むイメージ]
    vite --> image
    image --> start[docker-entrypoint.shでコンテナ起動]
    start --> config[Laravel設定をキャッシュ]
    config --> migrate[マイグレーションとSeederを実行]
    migrate --> apache[Apacheを起動]
    apache --> health[/up ヘルスチェック]
```

| ファイル | 起動・公開時の役割 |
| --- | --- |
| `render.yaml` | Renderのサービス種類、地域、ヘルスチェック、環境変数名を定義します。秘密値そのものはGitHubへ置きません。 |
| `Dockerfile` | Composer依存、npmのフロントエンドビルド、PHP・Apache実行環境を段階的に作ります。 |
| `docker-entrypoint.sh` | RenderのポートをApacheへ設定し、DB接続を選び、設定キャッシュ、Migration、Seeder後にApacheを起動します。 |
| `public/index.php` | ブラウザーから届いたWebリクエストをLaravelへ渡します。 |
| `/up` | Renderが起動確認に使うLaravelのヘルスチェックURLです。 |

`docker-entrypoint.sh`はコンテナ起動時に`php artisan migrate --force --seed`を実行します。Seederはデモ用サンプルがまだない場合だけ応募データを登録し、既存の応募データは上書きしない実装です。

フロントエンドはビルド時に`public/build`へまとめられ、Apacheから配信されます。実行時にNode.jsの開発サーバーを起動する構成ではありません。GitHubの`main`更新でRenderの自動デプロイが有効な場合、push後に新しいビルドが始まります。公開版の状態はRenderのデプロイ履歴とログで確認します。

## 10. 環境変数と秘密情報

| 環境変数 | 使う場所 | 内容 |
| --- | --- | --- |
| `APP_KEY` | Laravel起動、暗号化 | セッション等のアプリ暗号化に使います。Google更新トークンの暗号化にも影響します。 |
| `DB_URL` | `config/database.php` | PostgreSQLなどの接続URLです。パスワードが含まれる秘密情報です。 |
| `GEMINI_API_KEY` | `config/services.php` | ES整理をサーバーからGoogleへ依頼するキーです。 |
| `GEMINI_MODEL`、`GEMINI_API_VERSION` | `config/services.php` | GeminiモデルとInteractions APIのバージョンです。未設定時はコード側の既定値を使います。 |
| `GOOGLE_CALENDAR_CLIENT_ID`、`GOOGLE_CALENDAR_CLIENT_SECRET` | `config/services.php` | Google OAuthアプリの認証情報です。 |
| `GOOGLE_CALENDAR_REDIRECT_URI` | `config/services.php` | Google認証後にアプリへ戻るURLです。Google Cloudと一致させます。 |
| `CAREER_AI_WEB_ENABLED` | `config/services.php` | RenderなどでCareer AIのWeb機能を有効にします。 |
| `CAREER_AI_DEMO_LOGIN_ENABLED` | `config/services.php` | 共有デモログインの有効・無効を切り替えます。 |
| `CAREER_AI_GOOGLE_CALENDAR_ENABLED` | `config/services.php` | Googleカレンダー連携を有効にします。 |

秘密値は`.env`またはRenderのEnvironment設定に保存します。`.env`はGitへ登録しません。`APP_DEBUG=false`を公開環境で維持し、エラー画面へ内部情報を表示しないようにします。

## 11. 失敗したときの見方

| 症状 | 最初に見る場所 | 何を切り分けるか |
| --- | --- | --- |
| 画面が開かない、500が出る | RenderのDeploy LogsとApplication Logs | 起動失敗、Laravel例外、DB接続、環境変数を確認します。 |
| 保存できない | 対象Controller、該当Migration、RenderのApplication Logs | 入力検証、SQLSTATE、DBスキーマと接続先を確認します。 |
| ESの整理に失敗する | `EsQuestionParser.php`とGemini関連ログ | APIキー、モデル、GoogleのHTTP状態・エラー内容、地域・利用枠を確認します。ローカル整理へ切り替わったかも確認します。 |
| Google予定を同期できない | `GoogleCalendarController.php`、`GoogleCalendarService.php`、Google Cloud設定 | OAuth設定、許可スコープ、トークン、Google API応答を確認します。 |
| 公開DBが初期化されたように見える | Renderの`DB_URL`、`docker-entrypoint.sh`、Neon接続先 | `DB_URL`が設定されているか、想定したNeonプロジェクトへ接続しているか確認します。 |

エラーを共有するときは、APIキー、DB_URL、PIN、個人情報、ES本文、Googleトークンを取り除いてください。SQLSTATEやHTTP状態、発生時刻、機能名は原因を絞る助けになります。

Neon利用状況カードのCU表示は、Career AIのリクエストを元にした推定値を含みます。Neon管理画面の実測と同じ意味ではありません。実際のDB利用量や接続履歴はNeon側でも確認してください。

## 12. 現在の構成で知っておきたいこと

- Web画面はBladeでサーバー側から作るモノリス構成です。機能を追加するときは、既存のController、Model、Migration、Bladeの流れを使います。
- `QUEUE_CONNECTION=sync`のため、バックグラウンドジョブ専用の常駐ワーカーはありません。長いAI通信などはリクエスト処理中に待ちます。
- Renderの設定ではセッションとキャッシュにファイル保存を使います。複数インスタンスへ水平拡張する構成や、再起動をまたいだ一時ファイルの保持を前提にしていません。
- GeminiはES整理の補助機能です。Geminiの障害時にもアプリ全体が停止しないよう、ローカル整理へ切り替えます。
- 企業情報の比較は利用者が入力した値を使います。外部から企業データを自動収集したり、AIで総合順位を決めたりしません。
- `company_researches`や`research_conversations`など旧機能のデータ構造が残っています。現行の企業一覧・比較画面は`CompanyProfile`を使います。
- Renderの無料サービス、一時領域、Neonの無料枠には提供元の制限があります。データの保存継続、バックアップ、停止条件は各サービスの設定と契約内容を確認してください。

## 13. コードを読むおすすめの順番

```text
routes/web.php
  → 対象Controller
  → Model、Service、またはEsQuestionParser
  → database/migrationsの表定義
  → resources/viewsの画面
  → config、Dockerfile、render.yamlで公開設定
```

機能別には次の順番で追うと、画面から保存先までを理解しやすくなります。

| 知りたい機能 | 読む順番 |
| --- | --- |
| ログイン | `routes/web.php` → `AuthController.php` → `User.php` → `welcome.blade.php` |
| 応募管理 | `routes/web.php` → `ApplicationManagementPreviewController.php` → `CareerApplication.php`、`CompanyProfile.php` → 応募関連Migration → `applications.blade.php` |
| ES整理 | `documents/form.blade.php` → `routes/web.php` → `ApplicationDocumentController.php` → `EsQuestionParser.php` → `ApplicationDocument.php` → `application_documents`のMigration |
| 面接準備 | `routes/web.php` → `InterviewPreparationController.php` → `InterviewPreparation.php` → Migration → `resources/views/interviews/` |
| 予定 | `routes/web.php` → `ScheduleController.php` → `ScheduleEvent.php` → Migration → `resources/views/schedule/` |
| Googleカレンダー | `routes/web.php` → `GoogleCalendarController.php` → `GoogleCalendarService.php` → `User.php`、`ScheduleEvent.php` |
| Render起動 | `render.yaml` → `Dockerfile` → `docker-entrypoint.sh` → `bootstrap/app.php` |

## 14. 用語の短い説明

| 用語 | 意味 |
| --- | --- |
| Route | URLと処理先を結び付ける設定です。 |
| Controller | 入力確認、保存処理の呼び出し、応答をまとめる担当です。 |
| Model | データベースの表をPHPから扱う窓口です。 |
| Migration | データベース構造を作成・変更する履歴です。 |
| Middleware | Controllerの前後で共通処理を行う仕組みです。 |
| Blade | Laravel用のHTMLテンプレートです。 |
| Service | 外部APIなど、まとまった処理をControllerから分けたクラスです。 |
| OAuth | 利用者がパスワードをアプリへ渡さず、Googleなどへのアクセスを許可する仕組みです。 |
| Environment variable | 環境ごとの設定や秘密値を、ソースコードと分けて渡す仕組みです。 |
| Docker image | アプリのコード、実行環境、依存パッケージをまとめた配布単位です。 |
| Transaction | 複数のDB変更をひとまとまりとして扱い、途中失敗時に全体を取り消す仕組みです。 |

## 関連資料

- [README](../README.md) - アプリ概要、ローカル起動、環境変数、公開デモ
- [ファイル案内](CODE_MAP.md) - PHP、Blade、Migration、Markdownのファイル別索引
- [機能紹介ガイド](FEATURE_TOUR.md) - デモや説明で使う機能紹介順とGemini・Google Calendarの詳細
- [変更履歴](../CHANGELOG.md) - バージョンごとの主な更新内容
