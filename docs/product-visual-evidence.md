# Product visual evidence

PAM Product uses semantic screenshot evidence instead of requiring identical
pixels from different native renderers, densities, font engines, and window
sizes. The verifier proves that real Native and Desktop captures visibly apply
the same versioned theme anchors. It does not claim identical layout or complete
WCAG conformance from color presence alone.

Both applications of a Product workspace take their colors from
`packages/contracts/design-tokens.json`: Native through `apps/native/src/theme.css`
and Desktop through `apps/desktop/src/theme.css` (imported by `src/app.css`).
After editing the tokens, run `pam composer theme` in both applications;
`packages/contracts/tests/contract.php` fails while either file is out of date.

Capture a deterministic Product state in the same light or dark mode on both
surfaces. Native exposes scoped Android and iOS screenshot commands. PAM Desktop
has no screenshot command: capture its window with a platform tool. On Linux,
under Xvfb, with the host that `pam desktop run` downloads for the installed
`pushinbr/pam-desktop`:

```bash
pam mobile screenshot apps/native \
  --output artifacts/screenshots/product-native-dark.png

Xvfb :99 -screen 0 1440x900x24 -nolisten tcp &
# Dark mode without a desktop portal: the GTK setting the host follows.
mkdir -p /tmp/gtk-dark/gtk-4.0
printf '[Settings]\ngtk-application-prefer-dark-theme=1\n' > /tmp/gtk-dark/gtk-4.0/settings.ini
(cd apps/desktop && DISPLAY=:99 GTK_USE_PORTAL=0 XDG_CONFIG_HOME=/tmp/gtk-dark pam desktop run --yes) &
window=$(DISPLAY=:99 xdotool search --sync --onlyvisible --name 'PAM Desktop' | head -n 1)
sleep 3 # the first frame
import -display :99 -window "$window" apps/desktop/artifacts/screenshots/product-desktop-dark.png

python3 scripts/product-visual-evidence.py \
  --tokens packages/contracts/design-tokens.json \
  --native apps/native/artifacts/screenshots/product-native-dark.png \
  --desktop apps/desktop/artifacts/screenshots/product-desktop-dark.png \
  --mode-code 2 \
  --output artifacts/product-visual-dark.json
```

Mode codes are sequential integers: `1` light and `2` dark. Surface codes in
the report are `2` Native and `3` Desktop.

The verifier is dependency-free and fail-closed. It:

- accepts only regular, non-symlink PNG files up to 16 MiB;
- validates PNG chunk CRCs, 8-bit RGB/RGBA encoding, filters, decompression and
  a four-million-pixel ceiling;
- records dimensions, byte size and SHA-256 for both captures plus the exact
  token-contract SHA-256;
- measures background, surface, foreground, primary, focus, and danger anchors
  with a declared per-channel tolerance of 12;
- requires minimum pixel coverage per role and refuses to overwrite evidence.

Run both integer modes before making a cross-theme release claim. A passing
report proves semantic anchor presence in the supplied captures only. It must
travel with those exact PNGs and does not replace keyboard, screen-reader,
Dynamic Type, reduced-motion, forced-color, or manual platform review.

The Product semantic verifier is what compares the two surfaces: their
renderers differ, so it checks token anchors rather than pixels. For Desktop it
also is the decoder: it refuses a capture that is not a valid PNG.

When the workspace contains the exact light and dark filenames shown by this
guide, `pam package` indexes both reports, all four captures, and the shared
design-token digest under `visualEvidence` in `dist/product-release.json`.
`pam release:verify` rehashes every referenced file, checks ordered integer mode
and surface codes, and proves that each report binds the same capture bytes.
Omit all visual files for an ordinary integrity release; providing only one mode
or an incomplete capture set fails packaging rather than producing a partial
certification.

The verifier and adversarial fixtures run in the main CI job. Clean-host visual
certification additionally requires running both capture commands on the target
platforms and retaining the exact PNG files beside the generated report.

The reusable `Android Product visual evidence` workflow builds only the
required x86_64 PHP 8.5 runtime and native engine, generates a clean Product
workspace, performs a Composer dry-run before installation, audits release
authority, and captures the real API 36 app in forced light and dark modes. Its
emulator action and PAM Native checkout are pinned to immutable commits. A
workflow definition is not execution evidence: Android certification begins
only after a clean hosted run publishes both PNGs, their checksum file, audit,
and bounded log artifact.

The reusable `Desktop Product visual evidence` workflow builds PAM from the
commit, generates a clean Product workspace and installs `pushinbr/pam-desktop`
from Packagist, as a user does (a Composer dry-run first). `pam desktop run --yes`
then downloads that release's host, checks its published SHA-256 and runs the
application with the PAM just built, on an isolated Xvfb display, once in light
mode and once with the GTK dark setting. The window is captured by its title
with ImageMagick; both PNGs are hashed and uploaded with bounded host and
display logs. It certifies the released Desktop host and package, not a commit
of push-in/pam-desktop.

The `Product cross-surface visual certification` workflow runs every week, by
hand, and on pull requests that change the Product template or the
certification itself. It calls both reusable capture workflows and refuses to
certify unless both succeed. It compares their token documents byte-for-byte,
runs the semantic verifier for integer modes `1` and `2`, records the PAM
revision and the PAM Native, PAM Native UI and PAM Desktop releases the
captures ran on (version and source reference, as Composer resolved them),
and publishes one 30-day evidence bundle with a sorted, self-verified
`SHA256SUMS`. The workflow definition is reproducible machinery; only its
successful hosted artifact is certification evidence.
