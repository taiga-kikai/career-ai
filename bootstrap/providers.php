<?php
// 起動時に登録する共通設定の一覧

use App\Providers\AppServiceProvider;

// Laravelの起動時に登録するアプリ独自のService Provider一覧です。
return [
    AppServiceProvider::class,
];
