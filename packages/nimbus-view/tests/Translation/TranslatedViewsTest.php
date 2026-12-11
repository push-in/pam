<?php

declare(strict_types=1);

namespace Nimbus\Tests\Translation;

use Nimbus\App;
use Nimbus\Session\MemorySessionStore;
use Nimbus\Session\Session;
use Nimbus\Session\SessionServiceProvider;
use Nimbus\Testing\TestClient;
use Nimbus\Tests\View\RestoresErrorHandlers;
use Nimbus\Translation\TranslationServiceProvider;
use Nimbus\View\ViewFactory;
use Nimbus\View\ViewServiceProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ViewServiceProvider::class)]
final class TranslatedViewsTest extends TestCase
{
    use RestoresErrorHandlers;

    public function testLangDirectiveAndHelpersInViews(): void
    {
        $app = new App(discoverPackages: false);
        $app->provider(new SessionServiceProvider(new MemorySessionStore(), middleware: true));
        $app->provider(new TranslationServiceProvider(self::path(), 'en'));
        $app->provider(new ViewServiceProvider(dirname(__DIR__) . '/Fixtures/views'));
        $app->get('/hello', static fn (): string => __('messages.welcome', ['name' => 'Ana']));
        $app->get('/apples', static fn (): string => trans_choice('messages.apples', 2));
        $app->get('/save', static fn (): string => trans('Save changes'));
        $app->get('/locale', static function (Session $session): string {
            $session->put('locale', 'pt_BR');
            return 'ok';
        });
        $app->get('/view', static fn (ViewFactory $views): string => $views->renderString("@lang('messages.welcome', ['name' => 'Bia']) {{ __('Save changes') }}"));
        $client = new TestClient($app);

        $client->get('/hello')->assertSee('Welcome, Ana!')->assertHeader('content-language', 'en');
        $client->get('/hello', ['accept-language' => 'pt-BR,pt;q=0.9'])->assertSee('Bem-vindo, Ana!')->assertHeader('content-language', 'pt-BR');
        $client->get('/hello?lang=pt_BR')->assertSee('Bem-vindo, Ana!');
        $client->get('/hello?lang=xx')->assertSee('Welcome, Ana!');
        $client->get('/apples', ['accept-language' => 'pt'])->assertSee('2 maçãs');
        $client->get('/save', ['accept-language' => 'pt'])->assertSee('Salvar alterações');
        $client->get('/view', ['accept-language' => 'pt-BR'])->assertSee('Bem-vindo, Bia! Salvar alterações');

        $session = $client->get('/locale');
        $client->withCookiesFrom($session)->get('/hello', ['accept-language' => 'en'])->assertSee('Bem-vindo, Ana!');
    }

    private static function path(): string
    {
        return dirname(__DIR__, 3) . '/nimbus/tests/Fixtures/lang';
    }
}
