- **Security:** a project from `pam init --template web` sends a strict
  `Content-Security-Policy` (`SecurityHeadersMiddleware::DEFAULT_CSP`: scripts,
  styles and form targets from its own origin, no framing, no plugins) on its
  login, registration and password reset pages. It sent none, so the first
  unescaped value written in a view could run a script. The layout's styles
  moved from an inline `<style>` to `resources/css/app.css`, served at
  `/app.css` with an `ETag`, so the policy needs no `'unsafe-inline'`. A test
  in the new project (`tests/Feature/ContentSecurityPolicyTest.php`) fails if
  the header goes away or a view gains inline code.
