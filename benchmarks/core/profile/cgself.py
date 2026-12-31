"""Self Ir of a callgrind out file, grouped: pam core C, PHP (Zend), libc, other.
usage: python3 -I cgself.py <callgrind.out> ..."""
import re, sys, collections

PHP = re.compile(r'^(zend_|ZEND_|_zend|php_|_php|zif_|zim_|_emalloc|_efree|_erealloc|_estr|smart_str|execute_ex|ts_|sapi_|_safe_|zval_|lex_|compile_|object_|gc_|spl_|ps_|mb|onig|pcre|var_|rc_dtor|i_|is_|ini_|_call_user|call_user|get_|convert_|increment_|decrement_|concat_|zendi_|hash_|php|ZEND)')
CORE = re.compile(r'^(pam|pamc|edge_|http1|h2_|loop_|request_|server_|ingress|balance|prefork|cluster|jsondom|json_|shared_|tls_|ws_|log_line|traceparent|upload_|hooks_|data_hooks)')

def group(obj, fn):
    o = obj.rsplit('/', 1)[-1]
    if o.startswith('libc') or o.startswith('ld-linux'):
        return 'libc'
    if PHP.match(fn):
        return 'php'
    if CORE.match(fn):
        return 'core'
    return 'other:' + o

def profile(path):
    names = {'ob': {}, 'fn': {}}
    obj = fn = ''
    skip = False
    totals = collections.Counter()
    byfn = collections.Counter()
    summary = 0
    with open(path, errors='replace') as f:
        for line in f:
            line = line.rstrip('\n')
            m = re.match(r'^(c?)(ob|fn|fl|fi|fe)=(?:\((\d+)\))?\s*(.*)$', line)
            if m:
                called, kind, num, name = m.groups()
                key = 'ob' if kind == 'ob' else ('fn' if kind == 'fn' else None)
                if key:
                    if num and name:
                        names[key][num] = name
                    value = names[key].get(num, name) if num else name
                    if not called:
                        if key == 'ob':
                            obj = value
                        else:
                            fn = value
                continue
            if line.startswith('summary:'):
                summary = int(line.split()[1])
                continue
            if line.startswith('calls='):
                skip = True
                continue
            if line and (line[0].isdigit() or line[0] in '+-*'):
                parts = line.split()
                if len(parts) >= 2:
                    if skip:
                        skip = False
                        continue
                    cost = int(parts[1])
                    totals[group(obj, fn)] += cost
                    byfn[fn] += cost
    return totals, byfn

def main():
    # pick mode: cgself.py --pick <out>...: the file of the process that served the
    # requests, the one with the most self cost in HTTP parsing
    if sys.argv[1] == '--pick':
        serving = re.compile(r'(connection_try_parse|ngx_http_|httparse|may_minihttp|hyper|actix_http|h1)')
        best = max(sys.argv[2:], key=lambda f: sum(v for k, v in profile(f)[1].items() if serving.search(k)))
        print(best)
        sys.exit(0)

    # diff mode: cgself.py --per <requests> <short.out> <long.out>: marginal Ir per request
    if sys.argv[1] == '--per':
        n = int(sys.argv[2])
        if n <= 0:
            sys.exit(f'cgself.py: {n} more requests in the long run than in the short one: no marginal cost')
        (ga, fa), (gb, fb) = profile(sys.argv[3]), profile(sys.argv[4])
        groups = {k: (gb[k] - ga[k]) / n for k in set(ga) | set(gb)}
        fns = {k: (fb[k] - fa[k]) / n for k in set(fa) | set(fb)}
        total = sum(groups.values())
        print(f'Ir per request {total:.0f}')
        for k, v in sorted(groups.items(), key=lambda kv: -kv[1]):
            if abs(v) >= 1:
                print(f'  {k:28s} {v:10.0f} {100 * v / total:5.1f}%')
        for k, v in sorted(fns.items(), key=lambda kv: -kv[1])[:int(sys.argv[5]) if len(sys.argv) > 5 else 30]:
            print(f'    {v:9.0f} {k}')
        sys.exit(0)

    for path in sys.argv[1:]:
        totals, byfn = profile(path)
        total = sum(totals.values())
        print(f'{path}: self-sum {total}')
        for k, v in totals.most_common():
            print(f'  {k:28s} {v:15d} {100 * v / max(total, 1):5.1f}%')
        for k, v in byfn.most_common(25):
            print(f'    {v:13d} {k}')


if __name__ == '__main__':
    main()
