<?php

declare(strict_types=1);

use App\Screens\Home\HomeScreen;
use App\Services\ProductServer;
use Pam\Desktop\App;

use function Pam\Desktop\Testing\mount;

require dirname(__DIR__).'/vendor/autoload.php';

App::components(dirname(__DIR__).'/src', dirname(__DIR__).'/.pam-desktop/components');

function check(bool $passed, string $what): void
{
    if (!$passed) {
        fwrite(STDERR, "failed: {$what}\n");
        exit(1);
    }
}

check(ProductServer::endpoint(false) === ProductServer::DEFAULT_ENDPOINT, 'the Server defaults to loopback');
try {
    ProductServer::endpoint('http://example.com/api/status');
    check(false, 'cleartext remote origins are rejected');
} catch (RuntimeException) {
}

putenv('PAM_PRODUCT_SERVER_URL=http://127.0.0.1:9/api/status');
$home = mount(HomeScreen::class);
check(str_contains($home->text(), 'Offline'), 'an unreachable Server is shown as offline');
check($home->instance instanceof HomeScreen && $home->instance->serverTone === 'danger', 'an offline Server takes the danger tone');
$home->unmount();

echo "ok\n";
