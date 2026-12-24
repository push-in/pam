# lexbor with Unicode encodings only (mobile runtimes)

php-src bundles [lexbor](https://github.com/lexbor/lexbor) in `ext/lexbor`
(PHP 8.5 and later) for `ext/uri` and `ext/dom`. Its encoding table,
`lxb_encoding_res_map`, points at every WHATWG encoding, so a static link keeps
the 36 legacy ones (Big5, GB18030, EUC-JP, Shift_JIS, windows-125x, ...) and
their tables alive: ~985 KB in the Android `libphp`, ~993 KB in the iOS one.
`--gc-sections` and `-dead_strip` cannot drop them, because the table
references them all.

The iOS, tvOS and Android runtimes have no `ext/dom`, and `ext/uri` only asks
lexbor for UTF-8 (`lxb_url_parse` passes `LXB_ENCODING_AUTO`, which
`lxb_url_output_encoding` turns into UTF-8). So their builders apply
`encoding-utf8-only.patch` and compile with `-DLXB_ENCODING_UTF8_ONLY`:

- the legacy entries of `lxb_encoding_res_map` have no functions;
- `lxb_encoding_data()` and `lxb_encoding_data_by_name()` answer `NULL` for
  them, as for an unknown encoding (`url.c` already handles `NULL`).

Without the flag, the patch changes nothing: the macOS SDK builds `ext/dom`
from the same patched tree and keeps every encoding. Desktop and server
runtimes do not use the flag.

`utf8_only.py` is what the builders run:

| Command | When | Fails when |
| --- | --- | --- |
| `apply SOURCE` | after unpacking PHP | the patch does not apply (a PHP bump changed lexbor). A PHP without `ext/lexbor` (8.4, where lexbor is part of `ext/dom`) is skipped. |
| `guard main/php_config.h` | after `configure` | `ext/dom` is enabled: `Dom\HTMLDocument` reads pages in legacy encodings. |
| `verify --nm NM libphp.a` | after `make install` | a member other than `encode.o`, `decode.o`, `multi.o` and `single.o` references a legacy encoding (the linker would keep it). On a linked binary, any legacy symbol at all. |

The same checks run in `tests/test_php_runtime_releases.py`
(`LexborUtf8OnlyTest`). To check a published runtime from Linux:
`python3 runtime-builder/lexbor/utf8_only.py verify --nm llvm-nm libphp.a`.

## When PHP updates lexbor

`apply` fails the build when the patch stops applying. Regenerate it against
the new `ext/lexbor/lexbor/encoding/{res.c,encoding.c}` (the `res.c` entries are
generated; wrap each legacy function in `LXB_ENCODING_LEGACY(...)`), check that
`ext/uri` still only uses UTF-8, and run `ext/uri/tests` with and without the
flag. The flag belongs upstream in lexbor, whose `res.c` generator would emit
the `LXB_ENCODING_LEGACY(...)` wrapper; once a php-src release bundles a lexbor
that has it, drop the patch and keep only the define.
