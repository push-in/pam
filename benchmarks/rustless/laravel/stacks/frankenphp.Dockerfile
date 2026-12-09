# Octane/FrankenPHP stack of run.sh's `stacks` phase: the official FrankenPHP image
# plus pcntl, which laravel/octane requires.
#   docker build -t pam-bench-frankenphp:1.14.0-php8.5.13 -f frankenphp.Dockerfile .
FROM dunglas/frankenphp:1.14.0-php8.5.13
RUN install-php-extensions pcntl
