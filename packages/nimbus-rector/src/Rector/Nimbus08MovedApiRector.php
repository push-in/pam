<?php

declare(strict_types=1);

namespace Nimbus\Rector\Rector;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Expression;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectType;
use Rector\Rector\AbstractRector;
use Symplify\RuleDocGenerator\ValueObject\CodeSample\CodeSample;
use Symplify\RuleDocGenerator\ValueObject\RuleDefinition;

/**
 * Nimbus 0.8 moved four methods of the core into packages:
 *
 * - `$app->openApi(...)` → `\Nimbus\OpenApi\OpenApiGenerator::forApp($app, ...)`;
 * - `$app->docs(...);` (statement) → `\Nimbus\OpenApi\OpenApiDocs::register($app, ...);`;
 * - `$arcano->protectTenant(...)` → `\Nimbus\Tenancy\ArcanoTenancy::protect($arcano, ...)`;
 * - `$this->fakeBroadcasts()` in a test case → `\Nimbus\Testing\Broadcast::fake()`.
 *
 * The receiver must be a `Nimbus\App` / `Nimbus\Database\ArcanoManager`; when its type is
 * unknown, the variable name decides (`$app`; `$arcano` or `$orm`).
 */
final class Nimbus08MovedApiRector extends AbstractRector
{
    private const APP = 'Nimbus\App';

    private const ARCANO = 'Nimbus\Database\ArcanoManager';

    public function getRuleDefinition(): RuleDefinition
    {
        return new RuleDefinition('Rewrite the Nimbus 0.7 methods that moved to packages in 0.8', [
            new CodeSample(
                <<<'CODE'
                    $app->docs();
                    $contract = $app->openApi('Orders', '1.0.0');
                    $arcano->protectTenant(Order::class);
                    CODE,
                <<<'CODE'
                    \Nimbus\OpenApi\OpenApiDocs::register($app);
                    $contract = \Nimbus\OpenApi\OpenApiGenerator::forApp($app, 'Orders', '1.0.0');
                    \Nimbus\Tenancy\ArcanoTenancy::protect($arcano, Order::class);
                    CODE,
            ),
        ]);
    }

    /** @return array<class-string<Node>> */
    public function getNodeTypes(): array
    {
        return [Class_::class, Expression::class, MethodCall::class];
    }

    /** @param Class_|Expression|MethodCall $node */
    public function refactor(Node $node): ?Node
    {
        if ($node instanceof Class_) {
            return $this->refactorTestCase($node);
        }
        if ($node instanceof Expression) {
            $call = $node->expr;
            if (!$call instanceof MethodCall || !$this->isName($call->name, 'docs') || $call->isFirstClassCallable()
                || !$this->receiverIs($call->var, self::APP, ['app'])) {
                return null;
            }
            // Replace the expression in place: the statement keeps its comments (`//`, `/** @var */`).
            $node->expr = $this->staticCall('Nimbus\OpenApi\OpenApiDocs', 'register', $call);
            return $node;
        }
        if ($node->isFirstClassCallable()) {
            return null;
        }
        if ($this->isName($node->name, 'openApi') && $this->receiverIs($node->var, self::APP, ['app'])) {
            return $this->staticCall('Nimbus\OpenApi\OpenApiGenerator', 'forApp', $node);
        }
        if ($this->isName($node->name, 'protectTenant') && $this->receiverIs($node->var, self::ARCANO, ['arcano', 'orm'])) {
            return $this->staticCall('Nimbus\Tenancy\ArcanoTenancy', 'protect', $node);
        }
        return null;
    }

    /** `$this->fakeBroadcasts()` in a class that neither defines it nor uses `FakesBroadcasts`. */
    private function refactorTestCase(Class_ $class): ?Class_
    {
        if ($class->getMethod('fakeBroadcasts') !== null) {
            return null;
        }
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                if ($this->isName($trait, 'Nimbus\Testing\FakesBroadcasts')) {
                    return null;
                }
            }
        }
        $changed = false;
        $this->traverseNodesWithCallable($class->stmts, function (Node $node) use (&$changed): ?Node {
            if (!$node instanceof MethodCall || !$this->isName($node->name, 'fakeBroadcasts')
                || !$node->var instanceof Variable || !$this->isName($node->var, 'this')
                || $node->isFirstClassCallable() || $node->getArgs() !== []) {
                return null;
            }
            $changed = true;
            return new StaticCall(new FullyQualified('Nimbus\Testing\Broadcast'), 'fake');
        });
        return $changed ? $class : null;
    }

    /** @param list<string> $names Variable names accepted when the type is unknown. */
    private function receiverIs(Expr $receiver, string $class, array $names): bool
    {
        $type = $this->getType($receiver);
        if (!$type instanceof MixedType) {
            return $this->isObjectType($receiver, new ObjectType($class));
        }
        return $receiver instanceof Variable && $this->isNames($receiver, $names);
    }

    private function staticCall(string $class, string $method, MethodCall $call): StaticCall
    {
        return new StaticCall(new FullyQualified($class), $method, [new Arg($call->var), ...$call->getArgs()]);
    }
}
