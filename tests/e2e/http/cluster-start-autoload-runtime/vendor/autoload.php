<?php

// What matters of Composer's vendor/autoload.php here: a second require_once
// returns true, which symfony/runtime reads as "already included by another
// front controller".
namespace Fixture;

final class Loaded
{
}

return 'autoloader';
