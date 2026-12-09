<?php

function bootstrap(\Nimbus\App $app, $arcano, $orm, $other)
{
    $app->docs();
    $app->docs('/api/docs', 'Shop API', '2.1.0');
    $contract = $app->openApi('Shop API', '1.0.0');
    $arcano->protectTenant('order');
    $orm->protectTenant('invoice', 'company_id');
    $other->protectTenant('order');
    $other->docs();
}

function untyped($app)
{
    return $app->openApi()->generate();
}
?>
-----
<?php

function bootstrap(\Nimbus\App $app, $arcano, $orm, $other)
{
    \Nimbus\OpenApi\OpenApiDocs::register($app);
    \Nimbus\OpenApi\OpenApiDocs::register($app, '/api/docs', 'Shop API', '2.1.0');
    $contract = \Nimbus\OpenApi\OpenApiGenerator::forApp($app, 'Shop API', '1.0.0');
    \Nimbus\Tenancy\ArcanoTenancy::protect($arcano, 'order');
    \Nimbus\Tenancy\ArcanoTenancy::protect($orm, 'invoice', 'company_id');
    $other->protectTenant('order');
    $other->docs();
}

function untyped($app)
{
    return \Nimbus\OpenApi\OpenApiGenerator::forApp($app)->generate();
}
?>
