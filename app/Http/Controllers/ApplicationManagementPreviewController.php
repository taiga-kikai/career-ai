<?php
// 応募先の登録・編集・削除の処理

namespace App\Http\Controllers;

use App\Models\CareerApplication;
use App\Models\ScheduleEvent;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** 応募先の一覧・登録・更新を担当し、企業プロフィールや予定との関連も保つ。 */
class ApplicationManagementPreviewController extends Controller
{
    /** 応募先を区分ごとに整形し、一覧と追加フォームの初期値を画面へ渡す。 */
    public function __invoke(Request $request): View
    {
        $this->ensureLocalPreview();

        $applications = CareerApplication::query()->orderBy('id')->get();
        $rowsByCategory = $applications->groupBy('category');
        $customStatusOptions = DB::table('application_status_options')
            ->where('user_id', auth()->id())
            ->orderBy('label')
            ->get()
            ->groupBy('category')
            ->map(fn (Collection $categoryOptions): array => $categoryOptions->groupBy('status_group')->map(fn (Collection $groupOptions): array => $groupOptions->map(fn (object $option): array => ['id' => $option->id, 'label' => $option->label])->values()->all())->all())
            ->all();

        return view('applications', [
            'mainApplications' => $this->viewRows($rowsByCategory->get('main', collect())),
            'summerApplications' => $this->viewRows($rowsByCategory->get('summer', collect())),
            'autumnApplications' => $this->viewRows($rowsByCategory->get('autumn', collect())),
            'customStatusOptions' => $customStatusOptions,
            'prefill' => [
                'open' => $request->boolean('add') && is_string($request->query('company')) && trim($request->query('company')) !== '',
                'category' => in_array($request->query('category'), ['main', 'summer', 'autumn'], true) ? $request->query('category') : 'main',
                'company' => mb_substr(trim((string) $request->query('company')), 0, 255),
                'program' => mb_substr(trim((string) $request->query('program')), 0, 255),
            ],
            'activeCategory' => in_array($request->query('category'), ['main', 'summer', 'autumn'], true) ? $request->query('category') : 'main',
        ]);
    }

    /** 応募先と任意の予定を一つのDBトランザクションで新規登録する。 */
    public function store(Request $request): RedirectResponse
    {
        $this->ensureLocalPreview();
        $applicationData = $this->validatedApplication($request);
        $scheduleData = $this->validatedSchedule($request);

        $application = DB::transaction(function () use ($applicationData, $scheduleData): CareerApplication {
            $application = CareerApplication::query()->create($applicationData);
            $this->syncCompanyProfile($application);
            $this->createLinkedSchedule($application, $scheduleData);

            return $application;
        });

        return to_route('applications.preview', ['category' => $application->category])->with('application_saved', $scheduleData ? '応募先とスケジュールを登録しました。' : '応募先を追加しました。');
    }

    /** 応募先、企業プロフィール、任意の予定を更新し、失敗段階だけを個人情報なしで記録する。 */
    public function update(Request $request, CareerApplication $application): RedirectResponse
    {
        $this->ensureLocalPreview();
        $applicationData = $this->validatedApplication($request);
        $scheduleData = $this->validatedSchedule($request);

        $connection = $application->getConnection();
        $databaseStage = 'before_transaction';
        $transactionLevels = [
            'before_transaction' => $connection->transactionLevel(),
        ];

        try {
            $connection->transaction(function () use ($application, $applicationData, $scheduleData, &$databaseStage, &$transactionLevels, $connection): void {
                $databaseStage = 'transaction_started';
                $transactionLevels['transaction_started'] = $connection->transactionLevel();
                // 開始直後の単純な照会で、更新処理に入る前からDB接続が失敗していないか確認する。
                $databaseStage = 'probe_after_begin';
                $connection->selectOne('SELECT 1');

                $databaseStage = 'update_application';
                $application->update($applicationData);
                // 応募先更新直後にも同じ接続を確認し、後続処理との失敗位置を切り分ける。
                $databaseStage = 'probe_after_application_update';
                $connection->selectOne('SELECT 1');
                $databaseStage = 'sync_company_profile';
                $transactionLevels['before_sync_company_profile'] = $connection->transactionLevel();
                $this->syncCompanyProfile($application);

                $databaseStage = 'create_linked_schedule';
                $this->createLinkedSchedule($application, $scheduleData);
            });
        } catch (QueryException $exception) {
            Log::error('Application update database failure', [
                'stage' => $databaseStage,
                'sqlstate' => $exception->errorInfo[0] ?? (string) $exception->getCode(),
                'driver_code' => $exception->errorInfo[1] ?? null,
                'connection' => $exception->getConnectionName(),
                'transaction_levels' => $transactionLevels,
                'transaction_level_after_rollback' => $connection->transactionLevel(),
                'route' => $request->route()?->getName(),
                'method' => $request->method(),
            ]);

            throw $exception;
        }

        return to_route('applications.preview', ['category' => $application->category])->with('application_saved', $scheduleData ? '企業情報を更新し、スケジュールを追加しました。' : '変更を保存しました。');
    }

    /** 応募先を削除し、削除前の区分を保って一覧へ戻す。 */
    public function destroy(CareerApplication $application): RedirectResponse
    {
        $this->ensureLocalPreview();

        $category = $application->category;
        $application->delete();

        return to_route('applications.preview', ['category' => $category])->with('application_saved', '応募先を削除しました。');
    }

    /** 利用者本人が追加した選考状況の選択肢だけを削除する。 */
    public function destroyStatusOption(Request $request, int $statusOption): JsonResponse
    {
        $this->ensureLocalPreview();

        $validated = $request->validate([
            'category' => ['required', Rule::in(['main', 'summer', 'autumn'])],
            'status_group' => ['required', 'string', 'max:40'],
        ]);

        $deleted = DB::table('application_status_options')
            ->where('id', $statusOption)
            ->where('user_id', auth()->id())
            ->where('category', $validated['category'])
            ->where('status_group', $validated['status_group'])
            ->delete();

        abort_unless($deleted === 1, 404);

        return response()->json(['deleted' => true]);
    }

    /**
     * 画面入力を検証し、選考区分・詳細・結果予定日を保存用の形式へ揃える。
     *
     * @return array{category: string, company: string, program: string|null, status: string, detail: string|null}
     */
    private function validatedApplication(Request $request): array
    {
        $validated = $request->validate([
            'category' => ['required', Rule::in(['main', 'summer', 'autumn'])],
            'company' => ['required', 'string', 'max:255'],
            'program' => ['nullable', 'string', 'max:255'],
            'status_group' => ['required', 'string', 'max:40'],
            'status_detail' => ['nullable', 'string', 'max:70'],
            'custom_status_detail' => ['nullable', 'string', 'max:70'],
            'detail' => ['nullable', 'string', 'max:3000'],
            'result_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $allowedGroups = $validated['category'] === 'main'
            ? ['応募予定', '選考中', '結果待ち', '不合格', '内々定', '辞退', 'その他']
            : ['応募予定', '選考中', '結果待ち', '不合格', '参加確定', '辞退', 'その他'];

        if (! in_array($validated['status_group'], $allowedGroups, true)) {
            throw ValidationException::withMessages(['status_group' => 'この区分で選べる選考状況を選択してください。']);
        }

        $statusDetail = trim(($validated['custom_status_detail'] ?? '') ?: ($validated['status_detail'] ?? ''));
        $needsStatusDetail = in_array($validated['status_group'], ['選考中', '結果待ち', '不合格', 'その他'], true)
            || ($validated['category'] !== 'summer' && $validated['status_group'] === '応募予定');

        if ($needsStatusDetail && $statusDetail === '') {
            throw ValidationException::withMessages(['status_detail' => '選考状況の種類を選択してください。']);
        }

        $builtInStatusDetails = match ($validated['status_group']) {
            '応募予定' => ['普通応募', '選考優遇枠', '早期選考', '推薦応募'],
            '選考中' => ['説明会', '面接', '適性検査', 'ES', 'GD', 'ES・適性検査'],
            '結果待ち' => ['ES', '面接', '適性検査', 'GD'],
            '不合格' => ['ESで', '面接で', '適性検査で', 'GDで'],
            'その他' => ['参加済み', '応募状況未更新', '選考終了'],
            default => [],
        };

        if (($validated['custom_status_detail'] ?? '') !== '' && ! in_array($statusDetail, $builtInStatusDetails, true)) {
            DB::table('application_status_options')->insertOrIgnore([
                'user_id' => auth()->id(),
                'category' => $validated['category'],
                'status_group' => $validated['status_group'],
                'label' => $statusDetail,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return [
            'category' => $validated['category'],
            'company' => $validated['company'],
            'program' => $validated['program'] ?? null,
            'status' => $validated['status_group'].($statusDetail !== '' ? '（'.$statusDetail.'）' : ''),
            'detail' => $validated['detail'] ?? null,
            'result_date' => $validated['status_group'] === '結果待ち' ? ($validated['result_date'] ?? null) : null,
        ];
    }

    /** ローカルまたは機能有効化済み環境でのみ応募管理を表示可能にする。 */
    private function ensureLocalPreview(): void
    {
        abort_unless(app()->environment('local') || config('services.career_ai.web_enabled'), 404);
    }

    /** 応募先名に対応する利用者所有の企業プロフィールを作り、応募先へ結び付ける。 */
    private function syncCompanyProfile(CareerApplication $application): void
    {
        $profile = auth()->user()->companyProfiles()->firstOrCreate([
            'company_name' => trim($application->company),
        ]);

        $application->companyProfile()->associate($profile);
        $application->save();
    }

    /**
     * 予定を一緒に作る設定が有効なら、予定種別・状態・日時を検証して返す。
     *
     * @return array{event_type: string, confirmation_status: string, starts_at: string, ends_at: string|null}|null
     */
    private function validatedSchedule(Request $request): ?array
    {
        if (! $request->boolean('add_to_schedule')) {
            return null;
        }

        $validated = $request->validate([
            'schedule_event_type' => ['required', Rule::in(['briefing', 'interview_1', 'interview_2', 'interview_3', 'interview_final', 'ob_visit', 'internship', 'group_discussion', 'es_deadline', 'aptitude_deadline', 'other'])],
            'schedule_confirmation_status' => ['required', Rule::in(['planned', 'confirmed'])],
            'schedule_starts_at' => ['required', 'date_format:Y-m-d\\TH:i'],
            'schedule_ends_at' => ['nullable', 'date_format:Y-m-d\\TH:i', 'after_or_equal:schedule_starts_at'],
        ]);

        return [
            'event_type' => $validated['schedule_event_type'],
            'confirmation_status' => $validated['schedule_confirmation_status'],
            'starts_at' => $validated['schedule_starts_at'],
            'ends_at' => $validated['schedule_ends_at'] ?? null,
        ];
    }

    /**
     * 検証済みの予定情報を応募先に関連付けて登録する。締切には終了日時を設定しない。
     *
     * @param  array{event_type: string, confirmation_status: string, starts_at: string, ends_at: string|null}|null  $scheduleData
     */
    private function createLinkedSchedule(CareerApplication $application, ?array $scheduleData): void
    {
        if ($scheduleData === null) {
            return;
        }

        $typeNames = ScheduleController::eventTypeNames();
        $eventType = $scheduleData['event_type'];
        $startsAt = $scheduleData['starts_at'];
        $endsAt = $scheduleData['ends_at'];
        $isDeadline = in_array($eventType, ['es_deadline', 'aptitude_deadline'], true);

        ScheduleEvent::query()->create([
            'career_application_id' => $application->id,
            'company_name' => $application->company,
            'selection_type' => $application->category === 'main' ? 'main' : 'internship',
            'confirmation_status' => $scheduleData['confirmation_status'],
            'event_type' => $eventType,
            'title' => $typeNames[$eventType] ?? '予定',
            'starts_at' => Carbon::createFromFormat('Y-m-d\\TH:i', $startsAt, 'Asia/Tokyo'),
            'ends_at' => ! $isDeadline && filled($endsAt) ? Carbon::createFromFormat('Y-m-d\\TH:i', $endsAt, 'Asia/Tokyo') : null,
        ]);
    }

    /**
     * 一覧表示に使う選考状況・詳細・絞り込み値を各応募先から組み立てる。
     *
     * @param  Collection<int, CareerApplication>  $applications
     * @return array<int, array{id: int, company: string, program: string|null, status: string, statusGroup: string, statusDetail: string|null, filter: string, detail: string|null, resultDate: string|null, lastUpdatedAt: string|null, lastUpdatedAtIso: string|null}>
     */
    private function viewRows(Collection $applications): array
    {
        return $applications->map(function (CareerApplication $application): array {
            [$statusGroup, $statusDetail] = $this->statusParts($application);
            $status = $statusGroup.($statusDetail !== null ? '（'.$statusDetail.'）' : '');
            $lastUpdatedAt = ($application->updated_at ?? $application->created_at)?->copy()->timezone('Asia/Tokyo');

            return [
                'id' => $application->id,
                'company' => $application->company,
                'program' => $application->program,
                'status' => $status,
                'statusGroup' => $statusGroup,
                'statusDetail' => $statusDetail,
                'filter' => $this->statusFilter($statusGroup, $application->status),
                'detail' => $application->detail,
                'resultDate' => $application->result_date?->format('Y-m-d'),
                'lastUpdatedAt' => $lastUpdatedAt?->format('Y/m/d H:i'),
                'lastUpdatedAtIso' => $lastUpdatedAt?->toIso8601String(),
            ];
        })->all();
    }

    /**
     * 保存形式が異なる過去の選考状況も、現在の大区分と詳細へ読み替える。
     *
     * @return array{string, string|null}
     */
    private function statusParts(CareerApplication $application): array
    {
        $status = $application->status;
        $acceptedLabel = $application->category === 'main' ? '内々定' : '参加確定';
        $groups = ['応募予定', '選考中', '結果待ち', '不合格', $acceptedLabel, '辞退', 'その他'];

        if (preg_match('/^(.+?)（(.+)）$/u', $status, $matches) === 1 && in_array($matches[1], $groups, true)) {
            return [$matches[1], $matches[2]];
        }

        if (in_array($status, $groups, true)) {
            return [$status, null];
        }

        if ($status === '参加決定') {
            return [$acceptedLabel, null];
        }

        return match ($status) {
            'ES不合格' => ['不合格', 'ESで'],
            'ES結果待ち' => ['結果待ち', 'ES'],
            'GD結果待ち' => ['結果待ち', 'GD'],
            'ES・テスト確認' => ['選考中', 'ES・適性検査'],
            '説明会' => ['選考中', '説明会'],
            '早期選考枠' => ['応募予定', '早期選考'],
            '推薦応募枠' => ['応募予定', '推薦応募'],
            '選考優遇枠' => ['応募予定', '選考優遇'],
            '参加決定' => ['参加確定', null],
            '結果待ち' => ['結果待ち', null],
            '選考中' => ['選考中', null],
            '参加済み' => ['その他', '参加済み'],
            '応募済み・状況未更新' => ['その他', '応募状況未更新'],
            '受検できず終了' => ['不合格', '適性検査で'],
            '参加見送り' => ['辞退', '参加見送り'],
            'キャンセル' => ['辞退', 'キャンセル'],
            '選考終了' => ['その他', '選考終了'],
            default => str_contains($status, '不合格') || str_contains($status, '落ち')
                ? ['不合格', null]
                : ['その他', $status],
        };
    }

    /** 選考状況を一覧の絞り込みで使う内部カテゴリへ変換する。 */
    private function statusFilter(string $group, string $originalStatus): string
    {
        return match ($group) {
            '応募予定' => 'route',
            '選考中' => 'in-progress',
            '結果待ち' => 'waiting',
            '不合格' => 'rejected',
            '内々定', '参加確定' => 'accepted',
            '辞退' => 'withdrawn',
            'その他' => str_contains($originalStatus, '参加済み') ? 'completed' : 'other',
            default => 'other',
        };
    }
}
