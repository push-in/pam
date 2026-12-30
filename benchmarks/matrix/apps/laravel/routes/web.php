<?php

use Illuminate\Support\Facades\Route;

// the web group: encrypted cookies and the session
Route::get('/session', function () {
    $visits = (int) session('visits', 0) + 1;
    session(['visits' => $visits]);

    return response()->json(['visits' => $visits]);
});
