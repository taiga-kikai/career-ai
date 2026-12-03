<?php

use App\Http\Controllers\ApplicationDocumentController;
use App\Http\Controllers\ApplicationManagementPreviewController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CompanyDirectoryController;
use App\Http\Controllers\GoogleCalendarController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InterviewPreparationController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\ScheduleController;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

// ログイン前に使う画面、認証、招待登録のルートです。
Route::get('/', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'authenticate'])->middleware('throttle:6,1')->name('login.authenticate');
Route::post('/demo-login', [AuthController::class, 'demo'])->name('demo.login');
Route::get('/invite/{token}', [InvitationController::class, 'accept'])->name('invitation.accept');
Route::post('/invite/{token}', [InvitationController::class, 'store'])->middleware('throttle:6,1')->name('invitation.store');

// ここから下はログイン済みユーザーだけが使える機能です。
Route::middleware('auth')->group(function (): void {
    // Geminiの地域エラー調査用。所有者だけがRenderの送信元IPを一時確認できます。
    Route::get('/diagnostics/egress-ip', function (Request $request) {
        $ownerEmail = mb_strtolower(trim((string) config('services.neon.owner_email')));
        $userEmail = mb_strtolower(trim((string) $request->user()->email));

        if ($ownerEmail === '' || ! hash_equals($ownerEmail, $userEmail)) {
            abort(404);
        }

        try {
            $response = Http::accept('text/plain')
                ->connectTimeout(5)
                ->timeout(10)
                ->get('https://checkip.amazonaws.com');
        } catch (ConnectionException) {
            return response()->json(['message' => '送信元IPの確認サービスへ接続できませんでした。'], 502);
        }

        if (! $response->successful()) {
            return response()->json(['message' => '送信元IPの確認サービスがエラーを返しました。'], 502);
        }

        $ipAddress = trim($response->body());

        if (filter_var($ipAddress, FILTER_VALIDATE_IP) === false) {
            return response()->json(['message' => '確認サービスから有効なIPアドレスを取得できませんでした。'], 502);
        }

        return response()->json([
            'observed_egress_ip' => $ipAddress,
            'checked_via' => 'checkip.amazonaws.com',
            'note' => 'これは確認リクエストで観測したIPです。Google向け通信ではRenderの公開範囲内の別IPが使われる場合があります。',
        ]);
    })->name('diagnostics.egress-ip');

    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/google-calendar/connect', [GoogleCalendarController::class, 'connect'])->name('google-calendar.connect');
    Route::get('/google-calendar/callback', [GoogleCalendarController::class, 'callback'])->name('google-calendar.callback');
    Route::post('/google-calendar/disconnect', [GoogleCalendarController::class, 'disconnect'])->name('google-calendar.disconnect');
    Route::post('/invitations', [InvitationController::class, 'create'])->name('invitations.create');

    // URL、HTTPメソッド、処理先コントローラーの対応を定義します。
    Route::get('/home', HomeController::class)->name('home.preview');

    Route::get('/applications', ApplicationManagementPreviewController::class)->name('applications.preview');
    Route::post('/applications', [ApplicationManagementPreviewController::class, 'store'])->name('applications.store');
    Route::patch('/applications/{application}', [ApplicationManagementPreviewController::class, 'update'])->name('applications.update');
    Route::delete('/applications/{application}', [ApplicationManagementPreviewController::class, 'destroy'])->name('applications.destroy');
    Route::delete('/applications/status-options/{statusOption}', [ApplicationManagementPreviewController::class, 'destroyStatusOption'])->name('applications.status-options.destroy');

    Route::get('/documents', [ApplicationDocumentController::class, 'index'])->name('documents.index');
    Route::get('/documents/create', [ApplicationDocumentController::class, 'create'])->name('documents.create');
    Route::post('/documents/parse', [ApplicationDocumentController::class, 'parse'])->name('documents.parse');
    Route::post('/documents', [ApplicationDocumentController::class, 'store'])->name('documents.store');
    Route::get('/documents/company/{application}', [ApplicationDocumentController::class, 'showApplication'])->name('documents.application');
    Route::get('/documents/{document}/edit', [ApplicationDocumentController::class, 'edit'])->name('documents.edit');
    Route::put('/documents/{document}', [ApplicationDocumentController::class, 'update'])->name('documents.update');
    Route::delete('/documents/{document}', [ApplicationDocumentController::class, 'destroy'])->name('documents.destroy');

    Route::get('/interviews', [InterviewPreparationController::class, 'index'])->name('interviews.index');
    Route::get('/interviews/company/{application}', [InterviewPreparationController::class, 'show'])->name('interviews.show');
    Route::post('/interviews/company/{application}', [InterviewPreparationController::class, 'save'])->name('interviews.save');
    Route::delete('/interviews/company/{application}', [InterviewPreparationController::class, 'destroy'])->name('interviews.destroy');

    Route::get('/research', [CompanyDirectoryController::class, 'index'])->name('research.index');
    Route::get('/research/company/{application}/edit', [CompanyDirectoryController::class, 'edit'])->name('research.edit');
    Route::put('/research/profile/{profile}', [CompanyDirectoryController::class, 'update'])->name('research.profile.update');

    Route::get('/schedule', [ScheduleController::class, 'index'])->name('schedule.index');
    Route::get('/schedule/create', [ScheduleController::class, 'create'])->name('schedule.create');
    Route::post('/schedule', [ScheduleController::class, 'store'])->name('schedule.store');
    Route::get('/schedule/{event}/edit', [ScheduleController::class, 'edit'])->name('schedule.edit');
    Route::put('/schedule/{event}', [ScheduleController::class, 'update'])->name('schedule.update');
    Route::delete('/schedule/{event}', [ScheduleController::class, 'destroy'])->name('schedule.destroy');
    Route::patch('/schedule/{event}/completion', [ScheduleController::class, 'toggleCompleted'])->name('schedule.completion');
    Route::post('/schedule/{event}/google-calendar', [GoogleCalendarController::class, 'storeEvent'])->name('schedule.google-calendar.store');
    Route::get('/schedule/{event}/google-calendar/fallback', [ScheduleController::class, 'googleCalendarFallback'])->name('schedule.google-calendar.fallback');
});
