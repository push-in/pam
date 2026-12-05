<?php
$code = (int) (getenv("LINT_EXIT") ?: 0);
echo "lint gate", $code ? " failing with $code" : "", "\n";
exit($code);
