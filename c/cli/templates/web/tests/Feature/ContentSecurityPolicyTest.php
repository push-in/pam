<?php

declare(strict_types=1);

namespace Tests\Feature;

use Nimbus\Middleware\SecurityHeadersMiddleware;
use Tests\TestCase;

final class ContentSecurityPolicyTest extends TestCase
{
    public function test_pages_send_the_strict_content_security_policy(): void
    {
        foreach (['/login', '/register', '/forgot-password', '/reset-password/a-token'] as $page) {
            $this->get($page)->assertOk()
                ->assertHeader('content-security-policy', SecurityHeadersMiddleware::DEFAULT_CSP)
                ->assertSee('<link rel="stylesheet" href="/app.css">', false);
        }
    }

    /** The policy blocks inline code: a <script>, <style> or style="" in a view would not run. */
    public function test_views_have_no_inline_scripts_or_styles(): void
    {
        $views = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/resources/views', \FilesystemIterator::SKIP_DOTS));
        foreach ($views as $view) {
            $source = (string) file_get_contents((string) $view);
            $this->assertDoesNotMatchRegularExpression('/<script|<style|\sstyle\s*=|\son[a-z]+\s*=/i', $source, (string) $view);
        }
    }

    public function test_the_stylesheet_is_served_from_the_app(): void
    {
        $css = $this->get('/app.css')->assertOk()
            ->assertHeader('content-type', 'text/css; charset=utf-8')
            ->assertHeader('cache-control', 'no-cache');
        $this->assertStringContainsString('--accent', $css->body());

        $etag = (string) $css->header('etag');
        $this->assertNotSame('', $etag);
        $this->client()->withHeader('if-none-match', $etag)->get('/app.css')->assertStatus(304);
    }
}
