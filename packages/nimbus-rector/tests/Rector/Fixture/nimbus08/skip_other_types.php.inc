<?php

final class Documentation
{
    public function docs(): void
    {
    }
}

function render(Documentation $app)
{
    $app->docs();
}
