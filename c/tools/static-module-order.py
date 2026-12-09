#!/usr/bin/env python3
"""Reorder php_builtin_extensions[] in PHP's generated main/internal_functions.c.

A static libphp registers its modules in configure order. The shared PAM
bundle registers its built-ins first and then the conf.d extensions in file
order; PHP sorts both by dependencies afterwards. Using the bundle's order
here makes get_loaded_extensions() of the static build identical.

Usage: static-module-order.py main/internal_functions.c [order-file]
The optional order file holds one extension name per line (as printed by
get_loaded_extensions()); the default is the v2.2.27 bundle's order without
timezonedb, which the static build does not compile (PHP's own database is newer).
"""
import re
import sys

DEFAULT_ORDER = (
    "Core,date,lexbor,openssl,pcre,zlib,filter,hash,json,uri,Zend OPcache,pcntl,random,"
    "Reflection,SPL,session,standard,sodium,libxml,bcmath,calendar,ctype,curl,dom,"
    "mbstring,FFI,fileinfo,ftp,gd,gettext,iconv,intl,exif,mysqlnd,mysqli,PDO,pdo_mysql,"
    "pdo_pgsql,pdo_sqlite,pgsql,Phar,posix,shmop,SimpleXML,soap,sockets,sqlite3,sysvmsg,"
    "sysvsem,sysvshm,tokenizer,xml,xmlreader,xmlwriter,xsl,zip"
).split(",")

ALIASES = {"zend opcache": "opcache"}


def pointer_name(extension):
    key = extension.lower()
    return "phpext_%s_ptr" % ALIASES.get(key, key)


def main():
    path = sys.argv[1]
    order = DEFAULT_ORDER
    if len(sys.argv) > 2:
        with open(sys.argv[2], encoding="utf-8") as handle:
            order = [line.strip() for line in handle if line.strip()]
    with open(path, encoding="utf-8") as handle:
        source = handle.read()
    match = re.search(r"(php_builtin_extensions\[\]\s*=\s*\{)(.*?)(\n\};)", source, re.S)
    if match is None:
        sys.exit("php_builtin_extensions[] not found in %s" % path)
    entries = re.findall(r"phpext_\w+_ptr", match.group(2))
    wanted = [pointer_name(name) for name in order if name != "Core"]
    ordered = [entry for entry in wanted if entry in entries]
    missing = [entry for entry in wanted if entry not in entries]
    extra = [entry for entry in entries if entry not in wanted]
    if missing or extra:
        sys.exit("module set differs from the reference: missing %s, extra %s" % (missing, extra))
    body = "".join("\n\t%s," % entry for entry in ordered)
    source = source[: match.start(2)] + body + source[match.end(2) :]
    with open(path, "w", encoding="utf-8") as handle:
        handle.write(source)


if __name__ == "__main__":
    main()
