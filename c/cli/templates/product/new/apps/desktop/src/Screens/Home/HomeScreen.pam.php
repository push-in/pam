<?php

declare(strict_types=1);

namespace App\Screens\Home;

use App\Services\ProductServer;
use Pam\Desktop\Component;
use Product\Contracts\ProductSurface;
use Product\Contracts\ReadinessState;

final class HomeScreen extends Component
{
    public string $headline = 'Checking the Server…';

    public string $serverState = 'Checking';

    /** Class of the Server state, as on Native: success, warning or danger (none while checking). */
    public string $serverTone = '';

    public string $desktopState = 'Ready';

    public int $stateCode = 0;

    public function mount(): void
    {
        $this->refresh();
    }

    public function refresh(): void
    {
        try {
            $snapshot = (new ProductServer())->status();
            $this->stateCode = $snapshot->state->value;
            $this->headline = $snapshot->headline;
            [$this->serverState, $this->serverTone] = match ($snapshot->state) {
                ReadinessState::Operational => ['Operational', 'success'],
                ReadinessState::Degraded => ['Degraded', 'warning'],
                ReadinessState::Offline => ['Offline', 'danger'],
            };
        } catch (\Throwable $error) {
            $this->stateCode = ReadinessState::Offline->value;
            $this->headline = $error->getMessage();
            [$this->serverState, $this->serverTone] = ['Offline', 'danger'];
        }
    }

    public function surfaceCode(): int
    {
        return ProductSurface::Desktop->value;
    }
}
?>

<template>
    <Column class="home">
        <Column class="content">
            <Text class="eyebrow">PRODUCT CONTROL CENTER</Text>
            <Text class="title">One domain, three surfaces</Text>
            <Text class="lead" testId="product-headline">{{ $headline }}</Text>
            <Row class="contract"><Text class="badge">Contract v1 · Desktop surface 3</Text></Row>
            <Column class="surfaces">
                <Row class="surface"><Text class="surface-name">Server</Text><Text class="surface-state {{ $serverTone }}" testId="product-server-state">{{ $serverState }}</Text></Row>
                <Row class="surface"><Text class="surface-name">Desktop</Text><Text class="surface-state">{{ $desktopState }}</Text></Row>
                <Row class="surface"><Text class="surface-name">Native</Text><Text class="surface-state">Not monitored from Desktop</Text></Row>
            </Column>
            <Row class="actions">
                <Button label="Refresh" on:press="refresh" class="primary" testId="product-refresh" />
            </Row>
        </Column>
    </Column>
</template>

<style scoped>
    .home { flex: 1; justify-content: center; align-items: center; padding: 40px; background-color: var(--background); }
    .content { width: 640px; max-width: 100%; gap: 14px; }
    .eyebrow { color: var(--accent); font-size: 12px; font-weight: 700; letter-spacing: 1px; }
    .title { color: var(--text); font-size: 34px; font-weight: 700; line-height: 42px; }
    .lead { color: var(--muted); font-size: 16px; line-height: 25px; }
    .surfaces { margin-top: 12px; padding: 20px; gap: 12px; border-radius: 10px; border-width: 1px; border-color: var(--border); background-color: var(--surface); }
    .surface { gap: 12px; align-items: center; }
    .surface-name { width: 110px; color: var(--text); font-size: 14px; font-weight: 700; }
    .surface-state { flex: 1; color: var(--muted); font-size: 14px; }
    .actions { gap: 18px; align-items: center; margin-top: 10px; }
    .contract { align-items: flex-start; }
    .badge { color: var(--focus); border-width: 1px; border-color: var(--focus); border-radius: 999px; padding-top: 4px; padding-bottom: 4px; padding-left: 10px; padding-right: 10px; font-size: 12px; font-weight: 600; }
    .success { color: var(--success); font-weight: 700; }
    .warning { color: var(--warning); font-weight: 700; }
    .danger { color: var(--danger); font-weight: 700; }
    .primary { background-color: var(--accent); color: var(--on-accent); border-radius: 8px; height: 40px; padding-left: 18px; padding-right: 18px; font-size: 14px; font-weight: 600; }
    .primary:hover { background-color: var(--accent-strong); }
</style>
