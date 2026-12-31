<?php

// Signatures of the shared-table and task-worker functions PAM registers
// natively (native/pam_shared_php.inc), for static analysis only.

/** @param list<array{0: string, 1: int, 2: int}> $columns */
function pam_native_table_open(string $name, int $rows, array $columns, int $key_size = 64): int {}

function pam_native_table_close(int $table): bool {}

/** @param array<string, mixed> $values */
function pam_native_table_set(int $table, string $key, array $values): bool {}

/** @return array<string, int|float|string>|int|float|string|false */
function pam_native_table_get(int $table, string $key, ?string $field = null): array|int|float|string|false {}

function pam_native_table_exists(int $table, string $key): bool {}

function pam_native_table_del(int $table, string $key): bool {}

function pam_native_table_incr(int $table, string $key, string $column, int|float $by): int|float|false {}

/** @return int<0, max> */
function pam_native_table_count(int $table): int {}

/** @return array{0: int, 1: list<array{0: string, 1: array<string, int|float|string>}>} */
function pam_native_table_scan(int $table, int $cursor, int $limit = 128): array {}

/** @return array{size: int, memory_size: int, key_size: int, recoveries: int} */
function pam_native_table_info(int $table): array {}

function pam_native_task_available(): bool {}

/**
 * @param list<string> $payloads
 * @return list<string|null>
 */
function pam_native_task_resolve(array $payloads, int $wait_ms): array {}

/** @param list<string> $payloads */
function pam_native_task_dispatch(array $payloads): bool {}

function pam_native_task_flush(int $timeout_ms = 5000): int {}

function pam_native_reset_response(int $status_code = 200): void {}

/** Marks the response headers as sent, as sapi_send_headers() does (headers_sent() is true). */
function pam_native_mark_headers_sent(): void {}

/** Replaces the value of ext/session's SID constant, if it is defined, and returns the previous one ('' if undefined). */
function pam_native_set_sid(string $value): string {}

/** Returns what reached the SAPI writer since the last call; $capture sends the next writes to a buffer instead of stdout. */
function pam_native_sapi_capture(bool $capture): string {}

/** Drops a runtime module the runtime's autoloader required from get_included_files(). */
function pam_native_forget_included_file(string $path): void {}

/** fastcgi_finish_request() of a native handler: sends the encoded response of the request running now; false when nothing was sent. */
function pam_native_response_end(string $requestId, string $encoded): bool {}

/** While the SAPI output is captured, flush() calls $handler with it and the capture buffer at $capture_level; null clears it. */
function pam_native_flush_handler(?\Closure $handler, int $capture_level, int $threshold = 0): void {}

/** Takes the output handlers above $level off the stack and keeps them under $key; returns how many, or -1. */
function pam_native_output_park(string $key, int $level): int {}

/** Pushes the handlers parked under $key back on top of the output stack; returns how many, or -1. */
function pam_native_output_unpark(string $key): int {}

/** Frees the handlers parked under $key without flushing them. */
function pam_native_output_drop(string $key): void {}

/** Retires this worker after an unhandled exception: it finishes the requests it holds, starts no new one and drains. */
function pam_native_retire_worker(): void {}

/** Runs the header_register_callback() callback once, as the SAPI does before the headers leave; false when there is none. */
function pam_native_send_header_callback(): bool {}

/** Takes the header callback out of the SAPI and keeps it under $key; false when there is none. */
function pam_native_header_callback_park(string $key): bool {}

/** Makes the callback parked under $key the SAPI's again (none when nothing is parked there). */
function pam_native_header_callback_unpark(string $key): void {}

/**
 * parse_str() without interning the variable names.
 * @return array<array-key, mixed>
 */
function pam_native_parse_str(string $input): array {}

/** @param array<string, list<string>> $headers
 * @param list<string> $chunks */
function pam_native_encode_http_response(int $status, array $headers, string $body, array $chunks): ?string {}

/** A UTC database timestamp ("YYYY-MM-DD HH:MM:SS") as a clone of $prototype, or null. */
function pam_native_utc_datetime(string $value, DateTimeImmutable $prototype): ?DateTimeImmutable {}

/** Hands the server a JSON array of WebSocket commands, applied once the current PHP call returns. */
function pam_native_ws_outbound(string $commands): void {}
