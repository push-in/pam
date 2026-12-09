<?php

declare(strict_types=1);

namespace Nimbus\Tests\Fixtures\ApiCompat;

use Stringable;

/**
 * Every way a public signature can name its declaring class or its parent.
 * PHP 8.4 reflection reports self and parent as keywords and PHP 8.5 as class
 * names; the public API snapshot must spell both the same.
 */
class Widget extends Base implements Node, Stringable
{
    use Fluent;

    public ?self $next = null;

    public function copy(): self
    {
        return clone $this;
    }

    public function maybe(): ?self
    {
        return $this->next;
    }

    public function union(self|int $value): self|int|null
    {
        return $value;
    }

    public function inherited(parent $value): parent
    {
        return $value;
    }

    public function late(): static
    {
        return $this;
    }

    public function named(Widget $widget): Widget
    {
        return $widget;
    }

    public function intersection(): (Widget&Stringable)|null
    {
        return $this;
    }

    public function __toString(): string
    {
        return 'widget';
    }
}
