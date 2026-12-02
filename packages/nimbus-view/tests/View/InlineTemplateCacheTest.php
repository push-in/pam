<?php

declare(strict_types=1);

namespace Nimbus\Tests\View;

use Nimbus\View\ViewFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ViewFactory::class)]
final class InlineTemplateCacheTest extends TestCase
{
    public function testInlineTemplatesAreCachedInABoundedLru(): void
    {
        $views = new ViewFactory(sys_get_temp_dir());
        $first = $views->renderString('first {{ $n }}', ['n' => 1]);
        self::assertSame('first 1', $first);
        for ($i = 0; $i < ViewFactory::INLINE_CACHE_LIMIT + 50; ++$i) {
            if ($i % 10 === 0) {
                // Recently used sources stay cached.
                $views->renderString('first {{ $n }}', ['n' => 1]);
            }
            self::assertSame("v{$i}", $views->renderString("v{$i}"));
        }
        self::assertSame(ViewFactory::INLINE_CACHE_LIMIT, $views->inlineCacheSize());
        self::assertTrue($views->exists('string:' . hash('xxh128', 'first {{ $n }}')));
        self::assertFalse($views->exists('string:' . hash('xxh128', 'v0')));
    }
}
