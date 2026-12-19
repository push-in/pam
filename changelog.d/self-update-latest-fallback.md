- Fix: `pam self-update` and `pam self-update --check` without a version no longer fail when the
  anonymous GitHub API rate limit (60 requests an hour per IP) is used up, as on shared CI
  runners and office NAT. When the API fails or answers 403/429, the CLI reads the release tag
  from the redirect of `https://github.com/push-in/pam/releases/latest` (without following it);
  the release must still carry its signed update manifest. `GH_TOKEN` or `GITHUB_TOKEN`, when
  set, goes as a bearer token only to `https://api.github.com`; a mirror set in
  `PAM_RELEASE_API_URL` gets `PAM_RELEASE_API_TOKEN` instead. The token is passed to curl from a
  `0600` file, never in `argv` or the output. When neither lookup works, the error is the new
  `PAM-E009` (network), not `PAM-E005` (usage), and its fix says whether the rate limit was the
  cause and how to install a named release (`pam self-update vX.Y.Z`).
