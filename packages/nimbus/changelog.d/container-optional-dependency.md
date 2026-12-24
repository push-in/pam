### Fixed

- The container gives an optional class or interface parameter its default when it has nothing
  to resolve it with: `?Tenant $tenant = null` in a handler on a route with
  `ResolveTenantMiddleware(required: false)` answered 500 (`Container entry Nimbus\Tenancy\Tenant
  is not bound and is not a class.`) on every request without a tenant, and a service with
  `?LoggerInterface $logger = null` could not be built without a logger bound
  (push-in/pam-team#1110). The default applies only when the type is not bound, not in the
  request scope and not a class the container can build; a nullable parameter without a default
  gets `null`. A concrete class with a `null` default is still built, and an error while building
  it still propagates.
