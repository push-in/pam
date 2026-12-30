<?php

// The benchmark routes as a Leaf application writes them: app() routes,
// response() helpers, leafs/session and a Bare UI view. Every entry
// (public/index.php, worker.php, pam.php through pam-leaf) runs this file,
// which ends with app()->run(): Leaf's own worker mode under FrankenPHP and
// PAM, a plain request under PHP-FPM.

use Leaf\BareUI;
use PamBench\Bench;

require __DIR__.'/vendor/autoload.php';

app()->config('debug', false);
BareUI::config('path', __DIR__.'/views');
// the same session directory on every server, whatever its php.ini says
ini_set('session.save_path', __DIR__.'/sessions');

app()->get('/plaintext', function () {
    response()->plain(Bench::PLAINTEXT);
});

app()->get('/json', function () {
    response()->json(['message' => Bench::PLAINTEXT]);
});

app()->get('/db', function () {
    response()->json(Bench::randomWorld());
});

app()->get('/queries', function () {
    response()->json(Bench::worlds(request()->get('n')));
});

app()->get('/fortunes', function () {
    response()->withHeader('Content-Type', 'text/html; charset=utf-8')
        ->markup(BareUI::render('fortunes', ['rows' => Bench::fortunes()]));
});

app()->get('/session', function () {
    $visits = (int) session()->get('visits', 0) + 1;
    session()->set('visits', $visits);
    response()->json(['visits' => $visits]);
});

// the raw body: Leaf's request()->input() decodes JSON, and the route hashes the bytes
app()->post('/upload', function () {
    response()->json(['sha256' => hash('sha256', (string) file_get_contents('php://input'))]);
});

// not timed: the settings the gate compares, read in this worker
app()->get('/_runtime', function () {
    response()->json(Bench::runtime() + ['leaf_worker' => LEAF_WORKER]);
});

app()->run();
