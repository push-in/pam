# pushinbr/nimbus-openapi

[Documentation](https://pamphp.com/basics/routing/)

OpenAPI 3.1 document, typed clients and compatibility checks generated from Nimbus routes.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the OpenAPI support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-openapi
```

```php
$document = OpenApiGenerator::forApp($app, 'Orders API', '1.0.0')->generate();
```

`OpenApiDocs::register($app)` serves the document at `/docs/openapi.json` and an API reference
page at `/docs`. The page loads one exact build of [Scalar](https://github.com/scalar/scalar)
(`OpenApiDocs::SCALAR_VERSION`) with its subresource integrity, under a Content-Security-Policy
that allows that script only; `assetUrl:` serves it from the application instead.

Documentation: [docs/nimbus/openapi.md](https://github.com/push-in/pam/blob/main/docs/nimbus/openapi.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-openapi`); `push-in/nimbus-openapi` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
cd packages/nimbus-openapi
composer config repositories.monorepo '{"type": "path", "url": "../*", "options": {"symlink": true}}'
composer update && composer test
```

### Updating Scalar

`OpenApiDocs::SCALAR_INTEGRITY` must hash the exact bytes the browser gets. Take it from the
jsDelivr file and from the npm tarball, and use it only when the two match:

```bash
v=1.87.1
curl -fsSLo cdn.js "https://cdn.jsdelivr.net/npm/@scalar/api-reference@$v/dist/browser/standalone.js"
curl -fsSLo scalar.tgz "https://registry.npmjs.org/@scalar/api-reference/-/api-reference-$v.tgz"
npm view "@scalar/api-reference@$v" dist.integrity   # the tarball's sha512-…
openssl dgst -sha512 -binary scalar.tgz | base64 -w0   # must be the same
tar -xzf scalar.tgz package/dist/browser/standalone.js && cmp cdn.js package/dist/browser/standalone.js
echo "sha384-$(openssl dgst -sha384 -binary cdn.js | base64 -w0)"
```

Then load `/docs` in a browser with the developer tools open: the page renders and reports no
Content-Security-Policy violation.

## Evaluated packages

| Package | Used for | Evaluation (2026-12-09) |
| --- | --- | --- |
| `@scalar/api-reference` 1.87.1 (npm; the browser loads it, it is not a Composer dependency) | the `/docs` page | MIT. Maintained by Scalar ([scalar/scalar](https://github.com/scalar/scalar), 7 npm maintainers); 739 releases since 2023-08, latest 1.87.1 on 2026-12-08; about 2.8 million npm downloads a week. No advisory for the package in OSV. The jsDelivr file is byte-identical to `package/dist/browser/standalone.js` of the npm tarball, whose sha512 matches the registry's `dist.integrity`. |

## License

Apache-2.0. See [LICENSE](LICENSE).
