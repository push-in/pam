<?php

function comments(\Nimbus\App $app, $arcano)
{
    // plain comment before docs()
    $app->docs('/reference', 'Shop API', '2.0.0');

    /** @var \Nimbus\App $app */
    $app->docs();

    # hash comment, then a trailing one
    $app->docs('/api/docs'); // after docs()

    /** @var \Nimbus\Database\ArcanoManager $arcano */
    $arcano->protectTenant('invoice', 'tenant_id');

    // before openApi()
    $contract = $app->openApi('Shop API', '1.0.0');
}
?>
-----
<?php

function comments(\Nimbus\App $app, $arcano)
{
    // plain comment before docs()
    \Nimbus\OpenApi\OpenApiDocs::register($app, '/reference', 'Shop API', '2.0.0');

    /** @var \Nimbus\App $app */
    \Nimbus\OpenApi\OpenApiDocs::register($app);

    # hash comment, then a trailing one
    \Nimbus\OpenApi\OpenApiDocs::register($app, '/api/docs'); // after docs()

    /** @var \Nimbus\Database\ArcanoManager $arcano */
    \Nimbus\Tenancy\ArcanoTenancy::protect($arcano, 'invoice', 'tenant_id');

    // before openApi()
    $contract = \Nimbus\OpenApi\OpenApiGenerator::forApp($app, 'Shop API', '1.0.0');
}
?>
