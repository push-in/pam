<?php
// PCRE2 10.50's JIT regression (testdata/testinput17, GHSA-46fg-xrp3-pq67): a
// {0} group must not be absorbed into the following groups when the JIT
// stack is sized. With PCRE2 10.49 and pcre.jit=1 the x86_64 engine of PAM
// 2.2.38 dies with SIGSEGV on the first pattern; the interpreter
// (pcre.jit=0, the macOS and mobile builds) always matched.
$out = [];
foreach ([119, 1000] as $groups) {
    $pattern = '/^(?>(?:)){0}(?>(?:)){' . $groups . '}/';
    $out[] = [$groups, preg_match($pattern, 'a', $match), $match, preg_last_error()];
}
echo json_encode($out), "\n";
