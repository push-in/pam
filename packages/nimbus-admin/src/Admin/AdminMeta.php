<?php

declare(strict_types=1);

namespace Nimbus\Admin;

use Nimbus\Auth\Principal;
use Nimbus\Container\Container;
use Nimbus\Session\Session;
use Pam\Http\Response;

/**
 * @internal `GET {prefix}/api/meta`: what the Vue app needs to draw the panel for the signed-in
 * user (texts, CSRF token, the resources it may list with their fields, and its tools).
 */
final readonly class AdminMeta
{
    public const string CSRF_HEADER = 'X-CSRF-TOKEN';

    public function __construct(
        private AdminPanel $panel,
        private Container $container,
        private ?AdminController $controller,
    ) {
    }

    public function handle(Response $response): Response
    {
        $resources = [];
        foreach ($this->panel->resources() as $slug => $resource) {
            $described = $this->controller?->describe($slug, $resource);
            if ($described !== null) {
                $resources[] = $described;
            }
        }
        $tools = [];
        foreach ($this->panel->tools() as $name => $tool) {
            if (AdminToolMiddleware::granted($this->container, $tool['ability'])) {
                $tools[] = ['name' => $name, 'label' => $tool['label'], 'endpoint' => $this->panel->url('api/tools/' . $name)];
            }
        }
        $session = $this->container->scopedValue(Session::class);
        $messages = $this->panel->allMessages();
        return $response->json([
            'title' => $this->panel->displayTitle(),
            'locale' => $messages['lang'] ?? 'en',
            'messages' => $messages,
            'csrf' => $session instanceof Session ? ['header' => self::CSRF_HEADER, 'token' => $session->token()] : null,
            'user' => $this->user(),
            'resources' => $resources,
            'tools' => $tools,
        ]);
    }

    /** @return array{name: string}|null */
    private function user(): ?array
    {
        $principal = $this->container->scopedValue(Principal::class);
        if (!$principal instanceof Principal) {
            return null;
        }
        foreach (['name', 'email'] as $property) {
            $value = isset($principal->{$property}) ? $principal->{$property} : null;
            if (is_string($value) && $value !== '') {
                return ['name' => $value];
            }
        }
        return ['name' => $principal->identifier()];
    }
}
