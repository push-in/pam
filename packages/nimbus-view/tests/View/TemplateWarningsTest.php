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
        set_error_handler($this->handler);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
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

    public function testThePreviousHandlerIsRestoredAfterEachRender(): void
    {
        $views = new ViewFactory($this->directory);
        self::assertSame("<p>Ana</p>\n", $views->render('products.fine', ['name' => 'Ana']));
        $this->renderError('products.broken');

        trigger_error('after the renders', E_USER_WARNING);
        self::assertSame([[E_USER_WARNING, 'after the renders']], $this->received, 'The test handler is active again.');
        $this->assertTopHandlerIsTheTestHandler();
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

    /**
     * Under PAM a template that suspends its Fiber (a database call) lets other requests run
     * while its handler is installed: their warnings are theirs, not the template's.
     */
    public function testAnotherFiberIsNotAffectedWhileATemplateIsSuspended(): void
    {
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
        self::assertCount(3, $this->received, 'The previous handler is active again.');
    }

    /** Two requests that render and suspend in turn: each keeps its own warnings converted. */
    public function testInterleavedRendersEachConvertTheirOwnWarnings(): void
    {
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
        self::assertSame([[E_USER_WARNING, 'after both renders']], $this->received, 'The handler stack is back to the test handler.');
        $this->assertTopHandlerIsTheTestHandler();
    }

    /**
     * Another request pushes its own handler while a template is suspended (a library that wraps
     * an I/O call in set_error_handler()). The render that ends meanwhile must not pop that
     * handler; its own is popped once it is on top again.
     */
    public function testARenderThatEndsUnderAnotherRequestsHandlerLeavesItInPlace(): void
    {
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
        // The handler of the ended render surfaced after the other one was restored; the next
        // render pops it, and the stack is back to the test's handler.
        self::assertSame("<p>Bia</p>\n", $views->render('products.fine', ['name' => 'Bia']));
        trigger_error('after everything', E_USER_WARNING);
        self::assertSame([[E_USER_WARNING, 'after everything']], $this->received);
        $this->assertTopHandlerIsTheTestHandler();
    }

    private function assertTopHandlerIsTheTestHandler(): void
    {
        $top = set_error_handler(null);
        restore_error_handler();
        self::assertSame($this->handler, $top, 'No handler of nimbus-view is left on top of the test handler.');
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
