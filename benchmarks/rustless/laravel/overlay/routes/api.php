<?php

declare(strict_types=1);

use App\Http\Controllers\BenchController;
use Illuminate\Support\Facades\Route;

Route::get('/text', [BenchController::class, 'text']);
Route::get('/json', [BenchController::class, 'json']);
Route::get('/db', [BenchController::class, 'db']);
