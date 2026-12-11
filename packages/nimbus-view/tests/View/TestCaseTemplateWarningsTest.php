<?php

declare(strict_types=1);

namespace Nimbus\Tests\View;

use Nimbus\App;
use Nimbus\Testing\TestCase;
use Nimbus\View\TemplateErrorHandler;
use Nimbus\View\View;
use Nimbus\View\ViewException;
use Nimbus\View\ViewFactory;
use Nimbus\View\ViewServiceProvider;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Application tests on Nimbus\Testing\TestCase boot the application, and so install the
 * template error handler, before every test. PHPUnit 11 restores the handler stack after each
 * test: every test still converts template warnings, and none is risky (#482).
 */
#[CoversClass(TemplateErrorHandler::class)]
#[CoversClass(ViewServiceProvider::class)]
final class TestCaseTemplateWarningsTest extends TestCase
{
    protected function createApplication(): App
    {
        $app = new App(discoverPackages: false);
        $app->provider(new ViewServiceProvider(dirname(__DIR__) . '/Fixtures/warnings'));
        $app->get('/broken', static fn (): View => view('broken'));
        return $app;
    }

    public function testTheFirstTestConvertsTheWarning(): void
    {
        $this->assertTheWarningIsConverted();
    }

    public function testTheSecondTestConvertsItToo(): void
    {
        $this->assertTheWarningIsConverted();
    }

    private function assertTheWarningIsConverted(): void
    {
        $this->client()->get('/broken')->assertStatus(500);
        try {
            $this->application()->container()->get(ViewFactory::class)->render('broken');
            self::fail('The undefined variable must fail the render.');
        } catch (ViewException $error) {
            self::assertSame(2, $error->templateLine);
            self::assertStringContainsString('Undefined variable $undefinedVar', $error->reason());
        }
    }
}
