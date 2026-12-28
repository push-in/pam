### Added

- Ready tenant resolvers over an application's `TenantRepository`
  (`findByIdentifier(string): ?Tenant`): `SubdomainTenantResolver` takes the one label left
  of a configured base domain and never guesses from another host; `HeaderTenantResolver`
  reads a header such as `X-Tenant` and needs a membership check, without which the request
  has no tenant (404); `PrincipalTenantResolver` maps the authenticated principal;
  `ChainTenantResolver` returns the first tenant found; `MemberTenantResolver` applies a
  membership check to the tenant any other resolver found, for authenticated routes where a
  subdomain alone would let a member of one tenant pick another through the `Host`. The docs
  use them instead of the hand-written subdomain example (push-in/pam-team#1408).
