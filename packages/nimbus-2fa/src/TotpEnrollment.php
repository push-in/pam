<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * A pending TOTP enrollment: show the `otpauth://` URI as a QR code (or the secret for
 * manual entry) and confirm with a first code (`TwoFactor::confirm()`).
 */
final readonly class TotpEnrollment
{
    public function __construct(#[\SensitiveParameter] public string $secret, #[\SensitiveParameter] public string $uri)
    {
    }

    /** The URI as an SVG QR code; requires bacon/bacon-qr-code. */
    public function qrSvg(int $size = 240): string
    {
        if (!class_exists(Writer::class)) {
            throw new \LogicException('QR codes require bacon/bacon-qr-code: composer require bacon/bacon-qr-code.');
        }
        $writer = new Writer(new ImageRenderer(new RendererStyle(max(64, min($size, 1_024)), 1), new SvgImageBackEnd()));
        return $writer->writeString($this->uri);
    }

    /** @return array{secret: string, otpauth_uri: string} */
    public function toArray(): array
    {
        return ['secret' => $this->secret, 'otpauth_uri' => $this->uri];
    }
}
