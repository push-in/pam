<?php

declare(strict_types=1);

namespace Pam\Cli\Init;

use Pam\Cli\Fail;
use Pam\Cli\Text;

/** Options of `pam init` (port of commands.rs InitOptions, InitTemplate, MobileStarter, MobilePlatform). */
final class Options
{
    public const RAW = 'raw';
    public const API = 'api';
    public const WEB = 'web';
    public const LARAVEL = 'laravel';
    public const DESKTOP = 'desktop';
    public const MOBILE = 'native';
    public const MOBILE_UI = 'native-ui';
    public const PRODUCT = 'product';

    /** starter code => template folder under templates/native/starters */
    public const STARTERS = [1 => 'blank', 2 => 'tabs', 3 => 'auth', 4 => 'ecommerce', 5 => 'chat', 6 => 'showcase'];

    public const ANDROID = 1;
    public const IOS = 2;
    public const ANDROID_TV = 3;

    public string $directory = '.';
    public ?string $template = null;
    public bool $socket = false;
    public bool $install = true;
    public bool $interaction = true;
    public ?string $applicationId = null;
    public ?string $applicationName = null;
    public ?int $starter = null;
    /** @var list<int> */
    public array $platforms = [];

    public static function parseTemplate(string $value): string
    {
        return match ($value) {
            'raw', 'pure' => self::RAW,
            'http', 'api' => self::API,
            'web' => self::WEB,
            'laravel' => self::LARAVEL,
            'desktop' => self::DESKTOP,
            'native', 'mobile', 'android', 'mobile-pure' => self::MOBILE,
            'native-ui', 'mobile-ui', 'android-ui', 'mobile+ui' => self::MOBILE_UI,
            'product', 'fullstack', 'flagship' => self::PRODUCT,
            default => throw new Fail(sprintf(
                'unknown init template %s; expected raw, api, web, laravel, desktop, native, native-ui, or product',
                Text::debug($value),
            )),
        };
    }

    /** Whether the template builds a starter screen: the official UI, also inside a product. */
    public static function usesStarter(?string $template): bool
    {
        return $template === self::MOBILE_UI || $template === self::PRODUCT;
    }

    public static function parseStarter(string $value): int
    {
        return match ($value) {
            'blank' => 1,
            'tabs' => 2,
            'auth', 'authentication' => 3,
            'ecommerce', 'commerce' => 4,
            'chat' => 5,
            'showcase' => 6,
            default => throw new Fail('starter requires blank, tabs, auth, ecommerce, chat, or showcase'),
        };
    }

    /** @return list<int> `android`, `ios`, `android-tv` (`tv`), `all` or a comma list */
    public static function parsePlatforms(string $value): array
    {
        $platforms = [];
        foreach (explode(',', $value) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $parsed = match ($part) {
                'android' => [self::ANDROID],
                'ios' => [self::IOS],
                'android-tv', 'tv' => [self::ANDROID_TV],
                'all', 'both' => [self::ANDROID, self::IOS],
                default => throw new Fail('platform requires android, ios, android-tv, all, or a comma list'),
            };
            foreach ($parsed as $platform) {
                if (!in_array($platform, $platforms, true)) {
                    $platforms[] = $platform;
                }
            }
        }
        if ($platforms === []) {
            throw new Fail('platform requires android, ios, android-tv, all, or a comma list');
        }
        return $platforms;
    }

    public static function platformTarget(int $platform): string
    {
        return match ($platform) {
            self::ANDROID => 'android',
            self::IOS => 'ios',
            default => 'android-tv',
        };
    }

    public static function validApplicationId(string $value): bool
    {
        $parts = explode('.', $value);
        if (count($parts) < 2) {
            return false;
        }
        foreach ($parts as $part) {
            if (preg_match('/^[a-z][a-z0-9_]*$/', $part) !== 1) {
                return false;
            }
        }
        return true;
    }

    /** Rust Path::file_name: the last normal component, or null for `.`, `..` and `/`. */
    public static function fileName(string $path): ?string
    {
        $path = rtrim($path, '/');
        while (str_ends_with($path, '/.')) {
            $path = rtrim(substr($path, 0, -2), '/');
        }
        if ($path === '' || $path === '.') {
            return null;
        }
        $slash = strrpos($path, '/');
        $name = $slash === false ? $path : substr($path, $slash + 1);
        return $name === '' || $name === '.' || $name === '..' ? null : $name;
    }
}
