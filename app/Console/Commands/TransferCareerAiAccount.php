<?php
// 別のDBへアカウントと応募データを移すコマンド

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** ローカルMySQLの利用者と所有データを別接続のPostgreSQLへコピーする運用コマンド。 */
class TransferCareerAiAccount extends Command
{
    protected $signature = 'career-ai:transfer-account {email? : Email address of the local account to transfer} {--all-users : Transfer every local account and its owned career data}';

    protected $description = 'Copy local MySQL accounts and their private career data to PostgreSQL';

    private const TARGET_CONNECTION = 'career_ai_transfer';

    private const DEMO_ACCOUNT_EMAIL = 'demo@career-ai.local';

    /**
     * @var array<int, string>
     */
    private const USER_OWNED_TABLES = [
        'career_applications',
        'application_status_options',
        'schedule_events',
        'application_documents',
        'interview_preparations',
        'company_researches',
        'research_conversations',
    ];

    /** 接続先とテーブルを検証し、ユーザーIDや応募IDを対応付けながら一括移行する。 */
    public function handle(): int
    {
        $source = DB::connection();
        $target = DB::connection(self::TARGET_CONNECTION);

        if ($source->getDriverName() !== 'mysql') {
            $this->error('移行元のDB_CONNECTIONをmysqlにしてください。');

            return self::FAILURE;
        }

        if (! config('database.connections.'.self::TARGET_CONNECTION.'.url')) {
            $this->error('移行先URLが未設定です。.envにCAREER_AI_TRANSFER_DB_URLを設定してください。');

            return self::FAILURE;
        }

        if ($target->getDriverName() !== 'pgsql' || ! Schema::connection(self::TARGET_CONNECTION)->hasTable('migrations')) {
            $this->error('移行先PostgreSQLにアプリのテーブルがありません。先に career_ai_transfer 接続へマイグレーションを実行してください。');

            return self::FAILURE;
        }

        $targetSchema = Schema::connection(self::TARGET_CONNECTION);
        foreach (['users', ...self::USER_OWNED_TABLES] as $tableName) {
            if (! $targetSchema->hasTable($tableName)) {
                $this->error('移行先のテーブルが不足しています。先に career_ai_transfer 接続へマイグレーションを実行してください。');

                return self::FAILURE;
            }
        }
        $email = mb_strtolower((string) $this->argument('email'));
        if ($this->option('all-users') && $email !== '') {
            $this->error('全アカウント移行とメールアドレス指定は同時に使えません。');

            return self::FAILURE;
        }

        if (! $this->option('all-users') && $email === '') {
            $this->error('移行するメールアドレスを指定するか、--all-users を付けてください。');

            return self::FAILURE;
        }

        $sourceUsers = $this->option('all-users')
            ? $source->table('users')->orderBy('id')->get()
            : $source->table('users')->where('email', $email)->get();

        if ($sourceUsers->isEmpty()) {
            $this->error($this->option('all-users') ? 'ローカルMySQLにアカウントがありません。' : 'ローカルMySQLに指定アカウントが見つかりません。');

            return self::FAILURE;
        }

        $reusedUserIdMap = [];
        foreach ($sourceUsers as $sourceUser) {
            $existingTargetUser = $target->table('users')->where('email', $sourceUser->email)->first();
            if (! $existingTargetUser) {
                continue;
            }

            if ($sourceUser->email !== self::DEMO_ACCOUNT_EMAIL || $this->userHasOwnedData($target, (int) $existingTargetUser->id)) {
                $this->error('移行先に同じメールアドレスのアカウントがあります。重複防止のため中止しました。: '.$sourceUser->email);

                return self::FAILURE;
            }

            $reusedUserIdMap[(int) $sourceUser->id] = (int) $existingTargetUser->id;
        }

        $counts = ['users' => 0];
        $userIdMap = $reusedUserIdMap;
        $target->transaction(function () use ($source, $target, $sourceUsers, &$counts, &$userIdMap): void {
            foreach ($sourceUsers as $sourceUser) {
                $sourceUserId = (int) $sourceUser->id;
                if (isset($userIdMap[$sourceUserId])) {
                    $targetUserId = $userIdMap[$sourceUserId];
                    $counts['reused_users'] = ($counts['reused_users'] ?? 0) + 1;
                } else {
                    $userAttributes = array_intersect_key((array) $sourceUser, array_flip(Schema::connection(self::TARGET_CONNECTION)->getColumnListing('users')));
                    unset($userAttributes['id'], $userAttributes['remember_token'], $userAttributes['google_calendar_refresh_token']);
                    $targetUserId = (int) $target->table('users')->insertGetId($userAttributes);
                    $userIdMap[$sourceUserId] = $targetUserId;
                }
                $counts['users']++;

                $applicationIdMap = $this->copyApplications($source, $target, $sourceUserId, $targetUserId);
                $counts['career_applications'] = ($counts['career_applications'] ?? 0) + count($applicationIdMap);

                foreach (array_slice(self::USER_OWNED_TABLES, 1) as $tableName) {
                    $counts[$tableName] = ($counts[$tableName] ?? 0) + $this->copyOwnedRows(
                        $source,
                        $target,
                        $tableName,
                        (int) $sourceUser->id,
                        $targetUserId,
                        $applicationIdMap,
                    );
                }
            }

            $counts['user_invitations'] = $this->copyInvitations($source, $target, $userIdMap);
        });

        $this->info('アカウントと紐づくデータをPostgreSQLへ移しました。');
        foreach ($counts as $tableName => $count) {
            $this->line($tableName.': '.$count.'件');
        }
        $this->warn('Googleカレンダーの認証情報は暗号化キーが異なるため移していません。移行後に再連携してください。');

        return self::SUCCESS;
    }

    /** 同じメールの移行先ユーザーに既存データがあれば、誤った上書きを避けるため検出する。 */
    private function userHasOwnedData(Connection $connection, int $userId): bool
    {
        foreach (self::USER_OWNED_TABLES as $tableName) {
            if ($connection->table($tableName)->where('user_id', $userId)->exists()) {
                return true;
            }
        }

        return Schema::connection(self::TARGET_CONNECTION)->hasTable('user_invitations')
            && $connection->table('user_invitations')->where('created_by', $userId)->exists();
    }

    /**
     * 招待リンクを、移行先に対応する作成者IDへ置き換えてコピーする。
     *
     * @param  array<int, int>  $userIdMap
     */
    private function copyInvitations(Connection $source, Connection $target, array $userIdMap): int
    {
        $sourceSchema = Schema::connection($source->getName());
        $targetSchema = Schema::connection(self::TARGET_CONNECTION);

        if (! $sourceSchema->hasTable('user_invitations') || ! $targetSchema->hasTable('user_invitations')) {
            return 0;
        }

        $targetColumns = $targetSchema->getColumnListing('user_invitations');
        $sourceRows = $source->table('user_invitations')->whereIn('created_by', array_keys($userIdMap))->orderBy('id')->get();

        foreach ($sourceRows as $sourceRow) {
            $attributes = array_intersect_key((array) $sourceRow, array_flip($targetColumns));
            unset($attributes['id']);
            $attributes['created_by'] = $userIdMap[(int) $sourceRow->created_by];
            $target->table('user_invitations')->insert($attributes);
        }

        return $sourceRows->count();
    }

    /**
     * 応募先をコピーし、関連テーブルの外部キー変換に使うID対応表を作る。
     *
     * @return array<int, int>
     */
    private function copyApplications(Connection $source, Connection $target, int $sourceUserId, int $targetUserId): array
    {
        $idMap = [];
        $sourceRows = $source->table('career_applications')->where('user_id', $sourceUserId)->orderBy('id')->get();
        $targetColumns = Schema::connection(self::TARGET_CONNECTION)->getColumnListing('career_applications');

        foreach ($sourceRows as $sourceRow) {
            $attributes = array_intersect_key((array) $sourceRow, array_flip($targetColumns));
            unset($attributes['id']);
            $attributes['user_id'] = $targetUserId;
            $sourceId = (int) $sourceRow->id;
            $idMap[$sourceId] = (int) $target->table('career_applications')->insertGetId($attributes);
        }

        return $idMap;
    }

    /**
     * 所有者IDと応募先IDを移行先に置き換え、指定された所有データ行をコピーする。
     *
     * @param  array<int, int>  $applicationIdMap
     */
    private function copyOwnedRows(
        Connection $source,
        Connection $target,
        string $tableName,
        int $sourceUserId,
        int $targetUserId,
        array $applicationIdMap,
    ): int {
        $sourceSchema = Schema::connection($source->getName());
        if (! $sourceSchema->hasTable($tableName) || ! $sourceSchema->hasColumn($tableName, 'user_id')) {
            return 0;
        }

        $targetColumns = Schema::connection(self::TARGET_CONNECTION)->getColumnListing($tableName);
        $sourceRows = $source->table($tableName)->where('user_id', $sourceUserId)->orderBy('id')->get();

        foreach ($sourceRows as $sourceRow) {
            $attributes = array_intersect_key((array) $sourceRow, array_flip($targetColumns));
            unset($attributes['id']);
            $attributes['user_id'] = $targetUserId;

            if (array_key_exists('career_application_id', $attributes) && $attributes['career_application_id'] !== null) {
                $attributes['career_application_id'] = $applicationIdMap[(int) $attributes['career_application_id']] ?? null;
            }

            if ($tableName === 'schedule_events' && array_key_exists('google_calendar_event_id', $attributes)) {
                $attributes['google_calendar_event_id'] = null;
            }
            $target->table($tableName)->insert($attributes);
        }

        return $sourceRows->count();
    }
}
