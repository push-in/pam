<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mcp\Fixtures\Async;

use Mcp\Schema\Elicitation\BooleanSchemaDefinition;
use Mcp\Schema\Elicitation\ElicitationSchema;
use Mcp\Schema\Enum\ElicitAction;
use Mcp\Server\Capability\Attribute\McpTool;
use Mcp\Server\RequestContext;
use Nimbus\Auth\Principal;
use Nimbus\Container\Container;
use Pam\Async\FiberContext;

use function Pam\Async\delay;

/** Tools that wait on PAM's asynchronous runtime, as a Redis or socket call does. */
final class Waiting
{
    public function __construct(private readonly Container $container)
    {
    }

    /** Waits $ms milliseconds with Pam\Async\delay(), then names the authenticated user. */
    #[McpTool(name: 'wait_then_whoami')]
    public function waitThenWhoami(int $ms): string
    {
        delay($ms / 1000);
        $user = $this->container->get(Principal::class);

        return $user instanceof Principal ? $user->identifier() : 'guest';
    }

    /** Waits, asks the client to confirm (the handler fiber parks for the server), waits again. */
    #[McpTool(name: 'confirm_between_waits')]
    public function confirmBetweenWaits(RequestContext $context): string
    {
        delay(0.005);
        $answer = $context->getClientGateway()->elicit('Go on?', new ElicitationSchema(['ok' => new BooleanSchemaDefinition()], ['ok']));
        delay(0.005);
        $confirmed = $answer->action === ElicitAction::Accept && ($answer->content['ok'] ?? false) === true;
        $user = $this->container->get(Principal::class);

        return ($user instanceof Principal ? $user->identifier() : 'guest') . ($confirmed ? ' confirmed' : ' declined');
    }

    /** The PAM request id of the request fiber, as Pam\Async futures see it in the handler. */
    #[McpTool(name: 'request_id')]
    public function requestId(): string
    {
        $id = FiberContext::get('pam.request_id');

        return \is_string($id) ? $id : 'none';
    }
}
