@extends('documents.layout')
@section('title', 'スケジュール')
@section('header-title', 'スケジュール')
@section('content')
@php($typeNames = ['briefing' => '説明会', 'interview_1' => '一次面接', 'interview_2' => '二次面接', 'interview_3' => '三次面接', 'interview_final' => '最終面接', 'ob_visit' => 'OB・OG訪問', 'internship' => 'インターン', 'group_discussion' => 'GD', 'es_deadline' => 'ES締切', 'aptitude_deadline' => '適性検査締切', 'other' => 'その他'])
@php($isDeadline = fn ($event) => in_array($event->event_type, ['es_deadline', 'aptitude_deadline'], true))
@php($statusColors = ['planned' => 'border-[#616161] bg-[#616161] text-white', 'confirmed' => 'border-[#d50000] bg-[#d50000] text-white'])
@php($deadlineColor = 'border-[#00796b] bg-[#00796b] text-white')
<div class="mb-7 flex flex-wrap items-end justify-between gap-4"><div><a href="{{ route('home.preview') }}" class="text-xs font-medium text-[#a66c48] hover:underline">← ホームへ戻る</a><p class="mt-5 text-[11px] font-semibold tracking-[0.16em] text-[#a66c48]">SCHEDULE</p><h1 class="mt-1 text-2xl font-semibold sm:text-3xl">スケジュール</h1><p class="mt-2 text-sm text-[#80684f]">予定はグレー、確定した予定は赤、締切はユーカリ色で表示します。</p></div><div class="flex flex-wrap gap-2">@if (config('services.career_ai.google_calendar_enabled') && auth()->user()->email !== 'demo@career-ai.local' && filled(config('services.google_calendar.client_id')) && filled(config('services.google_calendar.client_secret')))@if (auth()->user()->google_calendar_refresh_token)<form method="POST" action="{{ route('google-calendar.disconnect') }}">@csrf<button type="submit" class="rounded-xl border border-[#e8ddce] px-4 py-3 text-sm font-semibold text-[#685442] hover:bg-[#f7efe3]">Googleカレンダー連携済み・解除</button></form>@else<a href="{{ route('google-calendar.connect') }}" class="rounded-xl border border-[#e8ddce] px-4 py-3 text-sm font-semibold text-[#685442] hover:bg-[#f7efe3]">Googleカレンダーを連携</a>@endif @endif<a href="{{ route('schedule.create') }}" class="inline-flex items-center gap-2 rounded-xl bg-[#31574a] px-4 py-3 text-sm font-semibold text-white hover:bg-[#25483d]"><span class="text-lg leading-none">＋</span>予定を追加</a></div>
<section class="col-span-full mb-6 block w-full min-w-0 overflow-hidden rounded-[1.75rem] border border-[#eadfce] bg-[#fffaf3]">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-[#eee3d4] px-5 py-4 sm:px-6"><a href="{{ route('schedule.index', ['month' => $previousMonth]) }}" aria-label="前の月" class="grid size-10 place-items-center rounded-xl border border-[#e8ddce] text-lg hover:bg-[#f7efe3]">←</a><h2 class="text-xl font-semibold">{{ $month->format('Y年n月') }}</h2><a href="{{ route('schedule.index', ['month' => $nextMonth]) }}" aria-label="次の月" class="grid size-10 place-items-center rounded-xl border border-[#e8ddce] text-lg hover:bg-[#f7efe3]">→</a></div>
    <div class="hidden sm:block">
        <div class="grid grid-cols-7 border-b border-[#eee3d4] bg-[#f8f1e7] text-center text-[10px] font-semibold text-[#80684f] sm:text-xs">@foreach (['月', '火', '水', '木', '金', '土', '日'] as $weekday)<div class="py-3">{{ $weekday }}</div>@endforeach</div>
        <div class="grid grid-cols-7">@foreach ($days as $day)@php($dayEvents = $eventsByDay->get($day->format('Y-m-d'), collect()))<div class="min-h-24 border-b border-r border-[#eee3d4] p-1.5 sm:min-h-32 sm:p-2.5 {{ $day->month === $month->month ? 'bg-[#fffaf3]' : 'bg-[#faf6ef] text-[#b5a58e]' }}"><a href="{{ route('schedule.create', ['date' => $day->format('Y-m-d')]) }}" class="inline-grid size-7 place-items-center rounded-full text-xs font-semibold hover:bg-[#f3e5cf] {{ $day->isToday() ? 'bg-[#31574a] text-white hover:bg-[#25483d]' : '' }}">{{ $day->day }}</a><div class="mt-1 space-y-1">@foreach ($dayEvents->take(2) as $event)<a href="{{ route('schedule.edit', $event) }}" class="block overflow-hidden rounded-md border px-1.5 py-1 text-[9px] font-semibold leading-tight {{ $isDeadline($event) ? $deadlineColor : ($statusColors[$event->confirmation_status] ?? $statusColors['planned']) }} sm:text-[10px]"><span class="block whitespace-nowrap">{{ $isDeadline($event) ? '~'.$event->starts_at->timezone('Asia/Tokyo')->format('H:i') : $event->starts_at->timezone('Asia/Tokyo')->format('H:i').($event->ends_at ? '-'.$event->ends_at->timezone('Asia/Tokyo')->format('H:i') : '') }}</span><span class="block truncate">{{ $typeNames[$event->event_type] ?? '' }}@if ($event->title && $event->title !== ($typeNames[$event->event_type] ?? '')) ({{ $event->title }})@endif {{ $event->company_name ?: '' }}</span></a>@endforeach @if ($dayEvents->count() > 2)<details class="rounded-md bg-[#f8f1e7] px-1.5 py-1 text-[9px] text-[#685442]"><summary class="cursor-pointer font-semibold hover:text-[#a66c48]">ほか{{ $dayEvents->count() - 2 }}件</summary><div class="mt-1 space-y-1">@foreach ($dayEvents->skip(2) as $hiddenEvent)<a href="{{ route('schedule.edit', $hiddenEvent) }}" class="block overflow-hidden rounded-md border px-1.5 py-1 text-[9px] font-semibold leading-tight {{ $isDeadline($hiddenEvent) ? $deadlineColor : ($statusColors[$hiddenEvent->confirmation_status] ?? $statusColors['planned']) }} sm:text-[10px]"><span class="block whitespace-nowrap">{{ $isDeadline($hiddenEvent) ? '~'.$hiddenEvent->starts_at->timezone('Asia/Tokyo')->format('H:i') : $hiddenEvent->starts_at->timezone('Asia/Tokyo')->format('H:i').($hiddenEvent->ends_at ? '-'.$hiddenEvent->ends_at->timezone('Asia/Tokyo')->format('H:i') : '') }}</span><span class="block truncate">{{ $typeNames[$hiddenEvent->event_type] ?? '' }}@if ($hiddenEvent->title && $hiddenEvent->title !== ($typeNames[$hiddenEvent->event_type] ?? '')) ({{ $hiddenEvent->title }})@endif {{ $hiddenEvent->company_name ?: '' }}</span></a>@endforeach</div></details>@endif</div></div>@endforeach</div>
    </div>
    <div class="sm:hidden" role="group" aria-label="月間カレンダー">
        <div class="grid grid-cols-7 border-b border-[#eee3d4] bg-[#f8f1e7] text-center text-[11px] font-semibold text-[#80684f]">
            @foreach (['月', '火', '水', '木', '金', '土', '日'] as $weekday)
                <div class="py-2.5">{{ $weekday }}</div>
            @endforeach
        </div>
        <div class="grid grid-cols-7">
            @foreach ($days as $day)
                @php($dayEvents = $eventsByDay->get($day->format('Y-m-d'), collect()))
                <div class="min-w-0 border-b border-r border-[#eee3d4] p-0.5 {{ $day->month === $month->month ? 'bg-[#fffaf3]' : 'bg-[#faf6ef] text-[#b5a58e]' }}">
                    <a href="{{ route('schedule.create', ['date' => $day->format('Y-m-d')]) }}" @if ($day->isToday()) aria-current="date" @endif aria-label="{{ $day->locale('ja')->isoFormat('M月D日（ddd）') }}{{ $dayEvents->isNotEmpty() ? '、予定'.$dayEvents->count().'件' : '' }}。タップして予定を追加" class="flex min-h-12 w-full flex-col items-center gap-0.5 rounded-md py-1 text-xs hover:bg-[#f3e5cf] focus:bg-[#f3e5cf] focus:outline-none focus:ring-2 focus:ring-inset focus:ring-[#c88b64]">
                        <span class="grid size-7 place-items-center rounded-full font-semibold {{ $day->isToday() ? 'bg-[#31574a] text-white' : '' }}">{{ $day->day }}</span>
                        @if ($dayEvents->isNotEmpty())
                            <span class="flex h-2 items-center gap-0.5" aria-hidden="true">
                                @foreach ($dayEvents->take(3) as $event)
                                    <span class="size-1.5 rounded-full {{ $isDeadline($event) ? 'bg-[#00796b]' : ($event->confirmation_status === 'confirmed' ? 'bg-[#d50000]' : 'bg-[#616161]') }}"></span>
                                @endforeach
                            </span>
                            @if ($dayEvents->count() > 3)
                                <span class="text-[8px] font-semibold leading-none">+{{ $dayEvents->count() - 3 }}</span>
                            @endif
                        @else
                            <span class="h-2" aria-hidden="true"></span>
                        @endif
                    </a>
                </div>
            @endforeach
        </div>
        <div class="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 border-t border-[#eee3d4] px-3 py-2 text-[10px] text-[#80684f]" aria-label="予定の色">
            <span class="inline-flex items-center gap-1"><span class="size-1.5 rounded-full bg-[#616161]" aria-hidden="true"></span>予定</span>
            <span class="inline-flex items-center gap-1"><span class="size-1.5 rounded-full bg-[#d50000]" aria-hidden="true"></span>確定</span>
            <span class="inline-flex items-center gap-1"><span class="size-1.5 rounded-full bg-[#00796b]" aria-hidden="true"></span>締切</span>
        </div>
        <p class="px-3 pb-2 text-center text-[11px] text-[#80684f]">日付をタップすると、その日を指定して予定を追加できます。</p>
    </div>
</section>
<section class="overflow-hidden rounded-[1.75rem] border border-[#eadfce] bg-[#fffaf3]"><div class="border-b border-[#eee3d4] px-5 py-4 sm:px-6"><h2 class="text-lg font-semibold">{{ $month->format('n月') }}の予定 <span class="ml-1 text-sm font-medium text-[#9b876f]">{{ $events->count() }}件</span></h2><div class="mt-2 flex flex-wrap gap-2 text-xs"><span class="rounded-full border px-2.5 py-1 {{ $statusColors['planned'] }}">予定・グレー</span><span class="rounded-full border px-2.5 py-1 {{ $statusColors['confirmed'] }}">確定・赤</span><span class="rounded-full border px-2.5 py-1 {{ $deadlineColor }}">締切・ユーカリ</span></div></div><div class="divide-y divide-[#eee3d4]">
    @forelse ($events as $event)
        @php($deadline = $isDeadline($event))
        <article data-schedule-event class="flex flex-wrap items-start justify-between gap-4 border-l-4 px-5 py-4 sm:px-6 {{ $deadline ? 'border-l-[#00796b]' : ($event->confirmation_status === 'confirmed' ? 'border-l-[#d50000]' : 'border-l-[#777]') }} {{ $event->is_completed ? 'opacity-60' : '' }}"><div class="flex min-w-0 gap-4"><div class="w-16 shrink-0 text-center"><p class="text-[10px] text-[#a28c73]">{{ $event->starts_at->timezone('Asia/Tokyo')->translatedFormat('D') }}</p><p class="text-xl font-semibold">{{ $event->starts_at->timezone('Asia/Tokyo')->format('m/d') }}</p><p class="text-xs text-[#80684f]">{{ $deadline ? '~'.$event->starts_at->timezone('Asia/Tokyo')->format('H:i') : $event->starts_at->timezone('Asia/Tokyo')->format('H:i').($event->ends_at ? '〜'.$event->ends_at->timezone('Asia/Tokyo')->format('H:i') : '') }}</p></div><div class="min-w-0"><div class="flex flex-wrap items-center gap-2"><span class="rounded-full border px-2.5 py-1 text-[10px] font-semibold {{ $statusColors[$event->confirmation_status] ?? $statusColors['planned'] }}">{{ $event->confirmation_status === 'confirmed' ? '確定' : '予定' }}</span><span class="rounded-full bg-[#f3eadb] px-2.5 py-1 text-[10px] font-semibold text-[#685442]">{{ $event->selection_type === 'main' ? '本選考' : 'インターン' }}</span><span class="rounded-full px-2.5 py-1 text-[10px] font-semibold {{ $deadline ? 'bg-[#e0f2ef] text-[#00695c]' : 'text-[#80684f]' }}">{{ $typeNames[$event->event_type] ?? 'その他' }}</span></div><h3 data-schedule-title class="mt-1 font-semibold {{ $event->is_completed ? 'line-through' : '' }}">{{ $event->company_name ?: '会社未入力' }}@if ($event->title && $event->title !== ($typeNames[$event->event_type] ?? '予定'))<span class="font-normal text-[#80684f]">　{{ $event->title }}</span>@endif</h3>@if ($event->location)<p class="mt-1 text-xs text-[#80684f]">{{ $event->location }}</p>@endif</div></div><div class="flex flex-wrap items-center gap-2">@if (config('services.career_ai.google_calendar_enabled') && auth()->user()->email !== 'demo@career-ai.local' && filled(config('services.google_calendar.client_id')) && filled(config('services.google_calendar.client_secret')))@if (session('calendar_failed_event_id') == $event->getKey())<div role="alert" class="flex flex-wrap items-center gap-2 text-xs text-[#a33]"><span>保存に失敗しました。Googleカレンダーへ移動しますか？</span><a href="{{ route('schedule.google-calendar.fallback', $event) }}" class="rounded-lg border border-[#e8ddce] px-3 py-2 font-semibold text-[#685442] hover:bg-[#f7efe3]">はい</a><button type="button" onclick="this.parentElement.remove()" class="rounded-lg border border-[#e8ddce] px-3 py-2 font-semibold text-[#685442] hover:bg-[#f7efe3]">いいえ</button></div>@elseif ($event->google_calendar_event_id)<form method="POST" action="{{ route('schedule.google-calendar.store', $event) }}">@csrf<button type="submit" class="rounded-lg border border-[#cbd9c4] bg-[#edf3e9] px-3 py-2 text-xs font-semibold text-[#4e704f]">カレンダーに追加済み・更新</button></form>@else<form method="POST" action="{{ route('schedule.google-calendar.store', $event) }}">@csrf<button type="submit" class="rounded-lg border border-[#e8ddce] px-3 py-2 text-xs font-semibold text-[#685442] hover:bg-[#f7efe3]">Googleカレンダーに保存</button></form>@endif @endif<form method="POST" action="{{ route('schedule.completion', $event) }}" data-completion-form>@csrf @method('PATCH')<button type="submit" data-completion-button aria-pressed="{{ $event->is_completed ? 'true' : 'false' }}" class="rounded-lg border border-[#e8ddce] px-3 py-2 text-xs font-semibold text-[#685442] hover:bg-[#f7efe3] disabled:cursor-wait disabled:opacity-60">{{ $event->is_completed ? '未完了に戻す' : '完了' }}</button></form><a href="{{ route('schedule.edit', $event) }}" class="rounded-lg bg-[#31574a] px-3 py-2 text-xs font-semibold text-white hover:bg-[#25483d]">編集</a></div><p data-completion-feedback role="status" aria-live="polite" hidden class="basis-full text-xs font-medium text-[#4e704f]"></p></article>
    @empty
        <div class="px-6 py-12 text-center"><p class="font-semibold">この月の予定はありません</p><a href="{{ route('schedule.create') }}" class="mt-4 inline-flex rounded-xl border border-[#eadfce] px-4 py-2.5 text-sm font-semibold hover:bg-[#f7efe3]">予定を追加する</a></div>
    @endforelse
</div></section>
@endsection
@push('scripts')
    <script>
        document.addEventListener('submit', async (event) => {
            const form = event.target.closest('[data-completion-form]');
            if (!form) return;

            event.preventDefault();

            const button = form.querySelector('[data-completion-button]');
            const row = form.closest('[data-schedule-event]');
            const feedback = row?.querySelector('[data-completion-feedback]');

            if (!button || !row || !feedback || button.disabled) return;

            const originalLabel = button.textContent.trim();
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            button.textContent = '保存中…';
            feedback.hidden = true;
            feedback.textContent = '';

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: { Accept: 'application/json' },
                    body: new FormData(form),
                    credentials: 'same-origin',
                });
                const result = await response.json();

                if (!response.ok || typeof result.is_completed !== 'boolean') {
                    throw new Error('Completion update failed');
                }

                button.textContent = result.is_completed ? '未完了に戻す' : '完了';
                button.setAttribute('aria-pressed', result.is_completed ? 'true' : 'false');
                row.classList.toggle('opacity-60', result.is_completed);
                row.querySelector('[data-schedule-title]')?.classList.toggle('line-through', result.is_completed);
                feedback.textContent = result.message;
                feedback.classList.replace('text-[#a33]', 'text-[#4e704f]');
                feedback.hidden = false;
            } catch {
                button.textContent = originalLabel;
                feedback.textContent = '保存できませんでした。通信状態を確認して、もう一度お試しください。';
                feedback.classList.replace('text-[#4e704f]', 'text-[#a33]');
                feedback.hidden = false;
            } finally {
                button.disabled = false;
                button.setAttribute('aria-busy', 'false');
            }
        });
    </script>
@endpush
{{-- 予定をカレンダーで表示する画面 --}}