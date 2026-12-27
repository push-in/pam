<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/orbit-dark.svg">
  <img src=".github/assets/orbit-light.svg" width="460" alt="PAM Runtime at the core, powering PAM Desktop and PAM Native, Laravel, and Windows, macOS, Linux, Android and iOS">
</picture>

<p><picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/pam-wordmark-dark.svg">
  <img src=".github/assets/pam-wordmark-light.svg" height="64" alt="pam">
</picture></p>

# The native runtime for PHP.

**Servers, desktop and mobile from one PHP codebase.**<br>
No Electron. No Node. No browser in the middle.<br>
Pure C and PHP: no Rust anywhere in the runtime or its build.

[![Latest release](https://img.shields.io/github/v/release/push-in/pam?label=runtime&color=f53003)](https://github.com/push-in/pam/releases/latest)
[![PAM Desktop on Packagist](https://img.shields.io/packagist/v/pushinbr/pam-desktop?label=pushinbr%2Fpam-desktop&color=e3a008)](https://packagist.org/packages/pushinbr/pam-desktop)
![PHP 8.5](https://img.shields.io/badge/php-8.5-777bb4)
[![CI](https://img.shields.io/github/actions/workflow/status/push-in/pam/ci.yml?branch=main&label=ci)](https://github.com/push-in/pam/actions/workflows/ci.yml)
[![License](https://img.shields.io/github/license/push-in/pam?color=1f6feb)](LICENSE)

[Quick start](#quick-start) · [Docs](https://pamphp.com/introduction/) · [Benchmarks](#why-pam) · [Ecosystem](#ecosystem) · [Community](#community)

</div>

PAM is a C runtime that embeds PHP 8.5. It serves Laravel and plain PHP over HTTP and WebSockets, and renders native desktop (Linux, macOS, Windows) and mobile (Android, iOS) apps written in PHP.

```sh
curl -fsSL https://pamphp.com/install | sh
pam init my-app --template desktop
cd my-app && pam desktop dev
```

<sub>Other templates (`laravel`, `http`, `web`, `native-ui`) are in the [quick start](#quick-start).</sub>

<a id="see-it-launch"></a>
## <picture><img src=".github/assets/icons/play.svg" width="22" height="22" alt=""></picture> See it launch

<p align="center">
<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/launch-dark.svg">
  <img src=".github/assets/launch-light.svg" width="880" alt="The same app launching side by side: PAM Desktop is ready in 138 ms, Electron in 1,563 ms">
</picture>
<br><sub>Cold start of the same app on the same machine, in real time.</sub>
</p>

<a id="why-pam"></a>
## <picture><img src=".github/assets/icons/bolt.svg" width="22" height="22" alt=""></picture> Why PAM

<div align="center">

| Same POS app, same machine | PAM Desktop | Electron | |
| --- | --- | --- | --- |
| App launch | **138 ms** | 1,563 ms | **11× faster** |
| Screen change | **41 ms** | 322 ms | **8× faster** |
| Idle memory | **75 MB** | 322 MB | **4× less** |
| Idle CPU | **0.2%** | 1.9% | **10× less** |
| Package | **120 MB** | 468 MB | **4× smaller** |

</div>

<a id="pixel-identical-to-chromium"></a>
## <picture><img src=".github/assets/icons/eye.svg" width="22" height="22" alt=""></picture> Pixel-identical to Chromium

We rewrote a 37-screen Electron point-of-sale app in PAM Desktop and diffed every screen against the original. Mean difference: **below 0.5 out of 255** per pixel, on Linux and macOS.

<a id="server"></a>
## <picture><img src=".github/assets/icons/server.svg" width="22" height="22" alt=""></picture> Server

PAM Runtime serves Laravel and plain PHP from preforked workers with a shared OPcache. On one Laravel app with one worker, PHP 8.5.14 and the same OPcache and JIT settings in every runtime, PAM served **1.03× to 1.16×** the requests per second of FrankenPHP 1.14 with every request sent to its worker (`match *`), except on Blade views, where FrankenPHP was 3.6% ahead; 1.05× to 1.20× those of FrankenPHP as `php artisan octane:frankenphp` runs it; and 1.28× to 1.44× those of OpenSwoole 26.11 ([rounds](benchmarks/octane/results/published/20261226T212346Z.csv) and [setup](benchmarks/octane/results/published/20261226T212346Z.env) of the run, a 4-vCPU GitHub runner with an Intel Xeon 6975P-C; another CPU gives other ratios). With one worker, FrankenPHP also used a second core for HTTP (about 1.1 cores, against 1.0 for PAM, which serves HTTP and PHP on one thread); in a [follow-up run](https://github.com/push-in/pam/actions/runs/52026839974) on the same CPU, with Blade and ping routes, PAM was 1.20× to 1.26× ahead with one CPU for each server and used 17% to 26% less CPU per request.

The runtime is plain C and PHP, with no Rust: a 1 MB C launcher (`bin/pam`) answers the tooling commands itself and hands everything else to a C engine that embeds PHP 8.5 (`libexec/pam-engine` on Linux x86_64, `lib/libphp` on Linux arm64 and macOS). Building it takes a C compiler and the PHP Embed SDK; there is no Cargo or Rust toolchain. The engine serves HTTP/1.1, HTTP/2, HTTP/3, WebSocket and TLS from its own event loop. The [C vs Rust benchmarks](docs/benchmarks-rustless.md) compare it with the last Rust release.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/server-benchmark-dark.svg">
  <img src=".github/assets/server-benchmark-light.svg" width="880" alt="p99 latency: 14 ms on PAM, 26 to 37 ms before prefork. Memory with 8 workers: 167 MB on PAM, 535 MB with a per-process OPcache.">
</picture>

<sub>Reproduce it with the [benchmark protocol](benchmarks/README.md).</sub>

<a id="how-it-works"></a>
## <picture><img src=".github/assets/icons/layers.svg" width="22" height="22" alt=""></picture> How it works

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/architecture-dark.svg">
  <img src=".github/assets/architecture-light.svg" width="860" alt="Architecture: your PHP app runs on PAM Runtime, which powers the HTTP server, PAM Desktop and PAM Native, which render on Linux, macOS, Windows, Android and iOS">
</picture>

<sub>Internals: [Architecture](docs/architecture.md) · [Async runtime](docs/async-runtime.md) · [Native API](docs/native-api.md) · [Runtime overview](docs/overview.md)</sub>

<a id="quick-start"></a>
## <picture><img src=".github/assets/icons/terminal.svg" width="22" height="22" alt=""></picture> Quick start

```sh
# 1. install PAM (one time)
curl -fsSL https://pamphp.com/install | sh
```

<sub>`pam` lands in `~/.local/bin` (add it to `PATH` if needed). There is no `php` on `PATH`: use `pam script.php` and `pam composer ...`. Desktop apps on Debian/Ubuntu need GTK 4: `sudo apt install libgtk-4-1 gstreamer1.0-plugins-good`.</sub>

<details open>
<summary><b>Desktop app</b> · Linux, macOS, Windows</summary>

```sh
pam init my-app --template desktop
cd my-app && pam desktop dev
```

</details>

<details>
<summary><b>Mobile app</b> · Android, iOS</summary>

```sh
pam init my-app --template native-ui --platform all
cd my-app && pam mobile dev
```

</details>

<details>
<summary><b>Laravel</b></summary>

```sh
pam init my-app --template laravel
cd my-app && pam dev
```

</details>

<details>
<summary><b>HTTP API</b></summary>

```sh
pam init my-api --template http
cd my-api && pam dev
```

</details>

<details>
<summary><b>Web app with login</b></summary>

```sh
pam init my-app --template web
cd my-app && pam dev
```

</details>

A desktop screen is one `.pam.php` file: public properties are the state, public methods are the actions.

```php
<?php

namespace App\Screens\Home;

use Pam\Desktop\Component;

final class HomeScreen extends Component
{
    public int $count = 0;

    public function increment(): void
    {
        $this->count++;
    }
}
?>

<template>
    <Column class="home">
        <Text>Pressed {{ $count }} times</Text>
        <Button label="Add one" on:press="increment" />
    </Column>
</template>
```

<sub>Next: [Getting started](docs/getting-started.md) · [CLI reference](docs/cli-reference.md) · [Production](docs/production.md)</sub>

<a id="how-it-compares"></a>
## <picture><img src=".github/assets/icons/grid.svg" width="22" height="22" alt=""></picture> How it compares

<div align="center">

| | PAM | Electron | Tauri | NativePHP | FrankenPHP |
| --- | :---: | :---: | :---: | :---: | :---: |
| Write it in PHP | ✓ | — | — | ✓ | ✓ |
| No embedded browser | ✓ | — | — | — | — |
| Desktop | ✓ | ✓ | ✓ | ✓ | — |
| Mobile | ✓ | — | ✓ | ✓ | — |
| HTTP server | ✓ | — | — | — | ✓ |

<sub>Based on each project's public docs, November 2026.</sub>

</div>

<a id="ecosystem"></a>
## <picture><img src=".github/assets/icons/plug.svg" width="22" height="22" alt=""></picture> Ecosystem

**50 public PAM Native plugins**, listed in the [ecosystem catalog](config/ecosystem-packages.json):

| Area | Plugins (`pushinbr/pam-native-*`) |
| --- | --- |
| UI and graphics | [ui](https://github.com/push-in/pam-native-ui) · [drawer](https://github.com/push-in/pam-native-drawer) · [toast](https://github.com/push-in/pam-native-toast) · [webview](https://github.com/push-in/pam-native-webview) · [canvas](https://github.com/push-in/pam-native-canvas) · [charts](https://github.com/push-in/pam-native-charts) · [svg](https://github.com/push-in/pam-native-svg) · [3d](https://github.com/push-in/pam-native-3d) · [gpu](https://github.com/push-in/pam-native-gpu) · [lottie](https://github.com/push-in/pam-native-lottie) · [image](https://github.com/push-in/pam-native-image) · [maps](https://github.com/push-in/pam-native-maps) · [i18n](https://github.com/push-in/pam-native-i18n) |
| Camera and media | [camera](https://github.com/push-in/pam-native-camera) · [scanner](https://github.com/push-in/pam-native-scanner) · [media](https://github.com/push-in/pam-native-media) · [video](https://github.com/push-in/pam-native-video) · [audio](https://github.com/push-in/pam-native-audio) · [background-transfer](https://github.com/push-in/pam-native-background-transfer) · [share-extension](https://github.com/push-in/pam-native-share-extension) |
| Device and OS | [bluetooth](https://github.com/push-in/pam-native-bluetooth) · [nfc](https://github.com/push-in/pam-native-nfc) · [location](https://github.com/push-in/pam-native-location) · [sensors](https://github.com/push-in/pam-native-sensors) · [contacts](https://github.com/push-in/pam-native-contacts) · [notifications](https://github.com/push-in/pam-native-notifications) · [health](https://github.com/push-in/pam-native-health) · [intents](https://github.com/push-in/pam-native-intents) · [widgets](https://github.com/push-in/pam-native-widgets) · [live-activities](https://github.com/push-in/pam-native-live-activities) · [calls](https://github.com/push-in/pam-native-calls) |
| Data and realtime | [php](https://github.com/push-in/pam-native-php) · [nitro](https://github.com/push-in/pam-native-nitro) · [sync](https://github.com/push-in/pam-native-sync) · [sync-laravel](https://github.com/push-in/pam-native-sync-laravel) · [realtime](https://github.com/push-in/pam-native-realtime) · [webrtc](https://github.com/push-in/pam-native-webrtc) |
| Identity and commerce | [auth](https://github.com/push-in/pam-native-auth) · [auth-session](https://github.com/push-in/pam-native-auth-session) · [credentials](https://github.com/push-in/pam-native-credentials) · [age-range](https://github.com/push-in/pam-native-age-range) · [payments](https://github.com/push-in/pam-native-payments) · [subscriptions](https://github.com/push-in/pam-native-subscriptions) |
| Operations and quality | [observability](https://github.com/push-in/pam-native-observability) · [analytics](https://github.com/push-in/pam-native-analytics) · [firebase](https://github.com/push-in/pam-native-firebase) · [feature-flags](https://github.com/push-in/pam-native-feature-flags) · [devtools](https://github.com/push-in/pam-native-devtools) · [testing](https://github.com/push-in/pam-native-testing) · [plugin-kit](https://github.com/push-in/pam-native-plugin-kit) · [web (Samsung/LG TVs)](https://github.com/push-in/pam-native-web) |

<sub>Hosts and frameworks: [pam-desktop](https://github.com/push-in/pam-desktop) · [pam-native](https://github.com/push-in/pam-native) · [pam-laravel](https://github.com/push-in/pam-laravel) · [nimbus](packages/nimbus) · [pam-socket](packages/socket) · [pam-octane](https://github.com/push-in/pam-octane). Full contract in [docs/ecosystem.md](docs/ecosystem.md).</sub>

<a id="community"></a>
## <picture><img src=".github/assets/icons/heart.svg" width="22" height="22" alt=""></picture> Community

| [**Docs**](https://pamphp.com/introduction/) | [**Discussions**](https://github.com/push-in/pam/discussions) | [**Contributing**](CONTRIBUTING.md) |
| --- | --- | --- |
| Guides, API and recipes | Ask, share, show what you built | How to set up, test and send a change |

<sub>First contribution? See the [good first issues](https://github.com/push-in/pam/issues?q=is%3Aopen+label%3A%22good+first+issue%22).</sub>

<sub>Also: [Issues](https://github.com/push-in/pam/issues) · [Support](SUPPORT.md) · [Security](SECURITY.md) · [Governance](GOVERNANCE.md) · [Roadmap](ROADMAP.md) · [Changelog](CHANGELOG.md)</sub>

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://api.star-history.com/svg?repos=push-in/pam&type=Date&theme=dark">
    <img src="https://api.star-history.com/svg?repos=push-in/pam&type=Date" width="640" alt="Star history of push-in/pam">
  </picture>
</p>

<p align="center">If PAM saves you time, <b>leave a star</b>. It helps more people find it.</p>

<p align="center"><sub><a href="LICENSE">Apache License 2.0</a> · <a href="LICENSING.md">licensing guide</a> · Made in Brazil by Pushin</sub></p>
