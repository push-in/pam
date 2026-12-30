# CodeIgniter 4

`codeigniter4/appstarter` (CodeIgniter 4.7.7) with its worker mode installed by `php spark worker:install` (`app/Config/WorkerMode.php` and `public/frankenphp-worker.php`, both unchanged), in production mode (`CI_ENVIRONMENT=production` from [`server.env`](server.env)). The routes are in [`app/Config/Routes.php`](app/Config/Routes.php) and [`app/Controllers/Bench.php`](app/Controllers/Bench.php); `/fortunes` renders a view with `esc()`, `/session` uses CodeIgniter's session (file handler in `writable/session`). The appstarter's tests, sample `env` file, welcome page and Apache files are left out.

| Server | Entry | How it runs |
|---|---|---|
| pam | [`pam.php`](pam.php) | [pam-codeigniter](https://github.com/push-in/pam-codeigniter): the worker script `vendor/bin/pam-codeigniter start` gives `pam start`, which boots with `Boot::bootWorker()` and runs the steps of CodeIgniter's worker template for every request |
| frankenphp | [`worker.php`](worker.php) | CodeIgniter's own FrankenPHP worker, `public/frankenphp-worker.php` |
| fpm | [`public/index.php`](public/index.php) | the appstarter's front controller |

CodeIgniter needs `intl`: with a PHP-FPM build that has it as a shared module, add it to `PHP_FPM_EXTENSIONS` (`pdo pdo_pgsql intl`).
