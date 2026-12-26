<?php
// A global helper with the name of the package function (Laravel's resolve()).
function resolve($name)
{
    return 'global resolve(' . get_debug_type($name) . ')';
}
