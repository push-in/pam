<?php

declare(strict_types=1);

namespace Nimbus\Tests\View;

use Nimbus\App;
use Nimbus\Testing\TestClient;
use Nimbus\View\Renderer;
use Nimbus\View\TemplateErrorHandler;
use Nimbus\View\View;
use Nimbus\View\ViewException;
use Nimbus\View\ViewFactory;
use Nimbus\View\ViewServiceProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A warning raised while a template renders (an undefined variable, a property read on null)
 * fails the render with the template's file and line, as an exception does, instead of printing
 * a blank (#482).
 */
#[CoversClass(TemplateErrorHandler::class)]
#[CoversClass(Renderer::class)]
final class TemplateWarningsTest extends TestCase
{
    private string $directory;

    private \Closure $handler;

    /** The error handler on top of the stack before the test. */
    private mixed $before = null;

    /** @var list<array{int, string}> what the handler installed by the test received */
    private array $received = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/nimbus-view-warnings-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/products', 0o777, true);
        $this->template('products/broken', "<p>line1</p>\n<p>{{ \$undefinedVar->name }}</p>\n");
        $this->template('products/missing-key', "<ul>\n@foreach (\$rows as \$row)\n<li>{{ \$row['title'] }}</li>\n@endforeach\n</ul>\n");
        $this->template('products/page', "<main>\n@include('products.broken')\n</main>\n");
        $this->template('products/fine', "<p>{{ \$name }}</p>\n");
        $this->template('products/silenced', "<p>{{ @\$undefinedVar }}</p>\n");
        $this->template('products/deprecated', "<p>{{ \$deprecate() }}</p>\n");
        $this->template('products/suspends', "<p>{{ \$suspend() }}</p>\n<p>{{ \$after->name }}</p>\n");
        $this->handler = function (int $severity, string $message): bool {
            $this->received[] = [$severity, $message];
            return true;
        };
        $this->before = $this->topHandler();
        set_error_handler($this->handler);
    }

    protected function tearDown(): void
    {
        // The test's handler and what install() put on top of it.
        while (($top = $this->topHandler()) !== null && $top !== $this->before) {
            restore_error_handler();
        }
        foreach (glob($this->directory . '/products/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory . '/products');
        rmdir($this->directory);
    }

    public function testAnUndefinedVariableFailsWithTheTemplateFileAndLine(): void
    {
        $error = $this->renderError('products.broken');

        self::assertSame($this->directory . '/products/broken.nim.php', $error->template);
        self::assertSame(2, $error->templateLine);
        self::assertStringContainsString('Undefined variable $undefinedVar', $error->reason());
        self::assertInstanceOf(\ErrorException::class, $error->getPrevious());
        self::assertSame([], $this->received, 'The warning is not also passed on.');
    }

    public function testAMissingArrayKeyInsideALoopPointsAtItsLine(): void
    {
        $error = $this->renderError('products.missing-key', ['rows' => [['title' => 'a'], ['name' => 'b']]]);

        self::assertSame(3, $error->templateLine);
        self::assertStringContainsString('Undefined array key "title"', $error->reason());
    }

    public function testAWarningInAnIncludedTemplatePointsAtThatTemplate(): void
    {
        $error = $this->renderError('products.page');

        self::assertSame($this->directory . '/products/broken.nim.php', $error->template);
        self::assertSame(2, $error->templateLine);
    }

    public function testWithoutTheProviderARenderLeavesTheHandlerStackAsItWas(): void
    {
        $views = new ViewFactory($this->directory);
        self::assertSame("<p>Ana</p>\n", $views->render('products.fine', ['name' => 'Ana']));
        $this->renderError('products.broken');

        trigger_error('after the renders', E_USER_WARNING);
        self::assertSame([[E_USER_WARNING, 'after the renders']], $this->received, 'The test handler is active again.');
        $this->assertTopHandlerIs($this->handler);
    }

    public function testSilencedAndDeprecatedErrorsAreNotConverted(): void
    {
        $views = new ViewFactory($this->directory);

        self::assertSame("<p></p>\n", $views->render('products.silenced'), 'An @-silenced warning still renders.');
        self::assertSame("<p>ok</p>\n", $views->render('products.deprecated', ['deprecate' => static function (): string {
            trigger_error('old API', E_USER_DEPRECATED);
            return 'ok';
        }]));
        self::assertSame(
            [[E_WARNING, 'Undefined variable $undefinedVar'], [E_USER_DEPRECATED, 'old API']],
            $this->received,
            'Both go to the previous handler, which PHP calls for @-silenced errors too.',
        );
    }

    public function testInstallPutsOneHandlerOnTopAndPassesOtherErrorsOn(): void
    {
        TemplateErrorHandler::install();
        $installed = $this->topHandler();
        self::assertNotSame($this->handler, $installed);
        TemplateErrorHandler::install();
        self::assertSame($installed, $this->topHandler(), 'A second boot does not stack another handler.');

        self::assertSame("<p>Ana</p>\n", (new ViewFactory($this->directory))->render('products.fine', ['name' => 'Ana']));
        $this->renderError('products.broken');
        self::assertSame($installed, $this->topHandler(), 'A render neither pushes nor pops.');

        trigger_error('outside any render', E_USER_WARNING);
        @trigger_error('silenced', E_USER_WARNING);
        trigger_error('old API', E_USER_DEPRECATED);
        self::assertSame(
            [[E_USER_WARNING, 'outside any render'], [E_USER_WARNING, 'silenced'], [E_USER_DEPRECATED, 'old API']],
            $this->received,
            'Errors outside a render, @-silenced ones and deprecations reach the previous handler unchanged.',
        );
    }

    /** PHPUnit 11 restores the handler stack it saw before each test: the next boot reinstalls. */
    public function testInstallPutsTheHandlerBackOnceSomethingRemovedIt(): void
    {
        TemplateErrorHandler::install();
        restore_error_handler();
        $this->assertTopHandlerIs($this->handler);

        TemplateErrorHandler::install();
        self::assertNotSame($this->handler, $this->topHandler());
        $error = $this->renderErrorIn(new \Fiber(fn (): ViewException => $this->renderError('products.broken')));
        self::assertSame(2, $error->templateLine);
    }

    /**
     * A handler installed after boot (an error tracker) sees the errors first. When it calls the
     * previous handler, as Monolog and Sentry do by default, the warning is still converted; when
     * it reports the error as handled by itself, it is not.
     */
    public function testAHandlerInstalledAfterBootDecidesWhetherWarningsAreConverted(): void
    {
        TemplateErrorHandler::install();
        $seen = [];
        $previous = set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0) use (&$seen, &$previous): bool {
            $seen[] = $message;
            return is_callable($previous) ? (bool) $previous($severity, $message, $file, $line) : false;
        });
        // Requests render in Fibers under PAM.
        self::assertSame(2, $this->renderErrorIn(new \Fiber(fn (): ViewException => $this->renderError('products.broken')))->templateLine);
        self::assertSame(['Undefined variable $undefinedVar'], $seen);
        restore_error_handler();

        set_error_handler(static fn (): bool => true);
        $views = new ViewFactory($this->directory);
        $request = new \Fiber(static fn (): string => $views->render('products.broken'));
        $request->start();
        self::assertSame("<p>line1</p>\n<p></p>\n", $request->getReturn());
        restore_error_handler();
    }

    /**
     * Under PAM a template that suspends its Fiber (a database call) lets other requests run
     * while it renders: their warnings are theirs, not the template's.
     */
    public function testAnotherFiberIsNotAffectedWhileATemplateIsSuspended(): void
    {
        TemplateErrorHandler::install();
        $views = new ViewFactory($this->directory);
        $request = new \Fiber(static fn (): string => $views->render('products.suspends', [
            'suspend' => static function (): string {
                \Fiber::suspend();
                return 'resumed';
            },
            'after' => (object) ['name' => 'Ana'],
        ]));
        $request->start();
        self::assertTrue($request->isSuspended());

        $other = new \Fiber(static function (): string {
            trigger_error('from another request', E_USER_WARNING);
            return 'other request done';
        });
        $other->start();
        self::assertSame('other request done', $other->getReturn());
        trigger_error('from the main context', E_USER_WARNING);
        self::assertSame(
            [[E_USER_WARNING, 'from another request'], [E_USER_WARNING, 'from the main context']],
            $this->received,
            'Errors outside the rendering Fiber reach the previous handler.',
        );

        $request->resume();
        self::assertSame("<p>resumed</p>\n<p>Ana</p>\n", $request->getReturn());
        trigger_error('after the render', E_USER_WARNING);
        self::assertCount(3, $this->received);
    }

    /** Two requests that render and suspend in turn: each keeps its own warnings converted. */
    public function testInterleavedRendersEachConvertTheirOwnWarnings(): void
    {
        TemplateErrorHandler::install();
        $installed = $this->topHandler();
        $views = new ViewFactory($this->directory);
        $render = static fn (mixed $after): \Fiber => new \Fiber(static fn (): string => $views->render('products.suspends', [
            'suspend' => static function (): string {
                \Fiber::suspend();
                return 'resumed';
            },
            'after' => $after,
        ]));
        $first = $render(null);
        $second = $render((object) ['name' => 'Bia']);
        $first->start();
        $second->start();

        // The first one finishes while the second is suspended, then the second one fails.
        try {
            $first->resume();
            self::fail('Reading a property of null must fail the first render.');
        } catch (ViewException $error) {
            self::assertSame(2, $error->templateLine);
        }
        $second->resume();
        self::assertSame("<p>resumed</p>\n<p>Bia</p>\n", $second->getReturn());

        trigger_error('after both renders', E_USER_WARNING);
        self::assertSame([[E_USER_WARNING, 'after both renders']], $this->received);
        self::assertSame($installed, $this->topHandler());
    }

    /**
     * Order 1 (SEG): a render suspends, another request pushes its own handler around an I/O call
     * and suspends, the render ends, then the other request warns. Its handler gets its warning,
     * and the stack is untouched by the render.
     */
    public function testARenderThatEndsUnderAnotherRequestsHandlerLeavesItInPlace(): void
    {
        TemplateErrorHandler::install();
        $installed = $this->topHandler();
        $views = new ViewFactory($this->directory);
        $request = new \Fiber(static fn (): string => $views->render('products.suspends', [
            'suspend' => static function (): string {
                \Fiber::suspend();
                return 'resumed';
            },
            'after' => (object) ['name' => 'Ana'],
        ]));
        $other = [];
        $library = new \Fiber(static function () use (&$other): void {
            set_error_handler(static function (int $severity, string $message) use (&$other): bool {
                $other[] = $message;
                return true;
            });
            \Fiber::suspend();
            trigger_error('warning of the other request', E_USER_WARNING);
            restore_error_handler();
        });

        $request->start();
        $library->start();
        $request->resume();
        self::assertSame("<p>resumed</p>\n<p>Ana</p>\n", $request->getReturn());
        $library->resume();

        self::assertSame(['warning of the other request'], $other, 'The other request kept its handler.');
        self::assertSame([], $this->received);
        self::assertSame($installed, $this->topHandler());
        trigger_error('after everything', E_USER_WARNING);
        self::assertSame([[E_USER_WARNING, 'after everything']], $this->received);
        self::assertSame(2, $this->renderErrorIn(new \Fiber(fn (): ViewException => $this->renderError('products.broken')))->templateLine);
    }

    /**
     * Order 2 (QA): another request pushes its handler and suspends, a render starts and
     * suspends, the other request restores its handler, then the render warns. The other
     * request's restore_error_handler() pops its own handler, the render's warning is converted,
     * and nothing of that request stays installed for the next ones.
     */
    public function testAnotherRequestRestoringItsHandlerDuringARenderPopsItsOwn(): void
    {
        TemplateErrorHandler::install();
        $installed = $this->topHandler();
        $other = [];
        $library = new \Fiber(static function () use (&$other): void {
            set_error_handler(static function (int $severity, string $message) use (&$other): bool {
                $other[] = $message;
                return true;
            });
            \Fiber::suspend();
            restore_error_handler();
        });
        $views = new ViewFactory($this->directory);
        $request = new \Fiber(static fn (): string => $views->render('products.suspends', [
            'suspend' => static function (): string {
                \Fiber::suspend();
                return 'resumed';
            },
            'after' => null,
        ]));

        $library->start();
        $request->start();
        $library->resume();
        self::assertSame($installed, $this->topHandler(), 'The other request popped its own handler.');
        try {
            $request->resume();
            self::fail('Reading a property of null must fail the render.');
        } catch (ViewException $error) {
            self::assertSame(2, $error->templateLine);
        }

        trigger_error('later warning, outside any render', E_USER_WARNING);
        $next = new \Fiber(static function (): void {
            trigger_error('warning of another request', E_USER_WARNING);
        });
        $next->start();
        self::assertSame([], $other, 'The other request\'s handler is gone for good.');
        self::assertSame(
            [[E_USER_WARNING, 'later warning, outside any render'], [E_USER_WARNING, 'warning of another request']],
            $this->received,
        );
        self::assertSame($installed, $this->topHandler());
    }

    /** Without the provider nothing is installed for renders in Fibers, which then convert nothing. */
    public function testWithoutTheProviderARenderInAFiberConvertsNothing(): void
    {
        $views = new ViewFactory($this->directory);
        $request = new \Fiber(static fn (): string => $views->render('products.broken'));
        $request->start();

        self::assertSame("<p>line1</p>\n<p></p>\n", $request->getReturn());
        self::assertCount(2, $this->received);
        $this->assertTopHandlerIs($this->handler);
    }

    private function topHandler(): mixed
    {
        $top = set_error_handler(null);
        restore_error_handler();
        return $top;
    }

    private function assertTopHandlerIs(mixed $handler): void
    {
        self::assertSame($handler, $this->topHandler(), 'No handler of nimbus-view is left on top.');
    }

    /** @param \Fiber<mixed, mixed, ViewException, mixed> $fiber */
    private function renderErrorIn(\Fiber $fiber): ViewException
    {
        $fiber->start();
        return $fiber->getReturn();
    }

    public function testTheCardReproAnswers500InsteadOfABlank200(): void
    {
        $app = new App(discoverPackages: false);
        $app->provider(new ViewServiceProvider($this->directory, reload: true));
        $app->get('/views/broken', static fn (): View => view('products.broken'));

        $response = (new TestClient($app))->get('/views/broken');

        $response->assertStatus(500);
        self::assertStringNotContainsString('<p>line1</p>', $response->body());
    }

    /** @param array<string, mixed> $data */
    private function renderError(string $view, array $data = []): ViewException
    {
        try {
            (new ViewFactory($this->directory))->render($view, $data);
        } catch (ViewException $error) {
            return $error;
        }
        self::fail("Rendering {$view} must fail.");
    }

    private function template(string $name, string $source): void
    {
        file_put_contents($this->directory . '/' . $name . '.nim.php', $source);
    }
}
