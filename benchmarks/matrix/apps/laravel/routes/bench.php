<?php

// The routes of the matrix that need no session, outside the web middleware
// group (no cookies, no CSRF check on /upload), as an API route would be.

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PamBench\Bench;

Route::get('/plaintext', fn () => response(Bench::PLAINTEXT)->header('Content-Type', 'text/plain'));
Route::get('/json', fn () => response()->json(['message' => Bench::PLAINTEXT]));
Route::get('/db', fn () => response()->json(Bench::randomWorld()));
Route::get('/queries', fn (Request $request) => response()->json(Bench::worlds($request->query('n'))));
Route::get('/fortunes', fn () => response()->view('fortunes', ['rows' => Bench::fortunes()])->header('Content-Type', 'text/html; charset=utf-8'));
Route::post('/upload', fn (Request $request) => response()->json(['sha256' => hash('sha256', $request->getContent())]));
// not timed: the settings the gate compares, read in this worker
Route::get('/_runtime', fn () => response()->json(Bench::runtime() + ['octane' => isset($_SERVER['LARAVEL_OCTANE']), 'octane_env' => getenv('LARAVEL_OCTANE') !== false, 'max_requests' => $_SERVER['MAX_REQUESTS'] ?? getenv('MAX_REQUESTS') ?: null]));
