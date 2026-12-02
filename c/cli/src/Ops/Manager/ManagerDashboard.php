<?php

declare(strict_types=1);

namespace Pam\Cli\Ops\Manager;

/**
 * src/manager_dashboard.rs: the private HTML snapshot of managed
 * applications (`pam dashboard`, and the live view of `dashboard:start`).
 */
final class ManagerDashboard
{
    private const DOCUMENT_START = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="dark light"><title>PAM manager snapshot</title><style>
:root{--ink:#eaf2ef;--muted:#9aa9a4;--surface:#111815;--panel:#17211d;--line:#304039;--signal:#72f2b0;--warn:#ffd166;--stop:#ff8f8f;--paper:#08100d}*{box-sizing:border-box}html{background:var(--paper);color:var(--ink);font:16px/1.5 ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif}body{margin:0}.skip{position:absolute;left:1rem;top:-5rem;background:var(--signal);color:#062016;padding:.75rem 1rem;z-index:2}.skip:focus{top:1rem}header,main,footer{width:min(1180px,calc(100% - 2rem));margin-inline:auto}header{padding:clamp(2.5rem,8vw,6rem) 0 2rem;border-bottom:1px solid var(--line)}.eyebrow,.app-kind{color:var(--muted);font:700 .72rem/1.2 ui-monospace,SFMono-Regular,Consolas,monospace;letter-spacing:.12em;text-transform:uppercase}h1{max-width:850px;margin:.5rem 0 1rem;font-size:clamp(2.3rem,7vw,5.7rem);line-height:.9;letter-spacing:-.065em}.lede{max-width:65ch;color:var(--muted);font-size:1.05rem}.rail{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:1px;margin:2rem 0;background:var(--line);border:1px solid var(--line)}.metric{min-height:8rem;padding:1.25rem;background:var(--panel)}.metric strong{display:block;margin-top:.45rem;font:700 clamp(1.55rem,4vw,2.5rem)/1 ui-monospace,SFMono-Regular,Consolas,monospace;font-variant-numeric:tabular-nums}.metric span{color:var(--muted);font-size:.8rem}section{margin:2rem 0 4rem}h2{font-size:1rem;letter-spacing:.08em;text-transform:uppercase}.table-wrap{overflow-x:auto;border:1px solid var(--line);background:var(--surface)}table{width:100%;border-collapse:collapse;min-width:1100px}caption{padding:1rem;text-align:left;color:var(--muted)}th,td{padding:1rem;border-top:1px solid var(--line);text-align:left}thead th{border-top:0;color:var(--muted);font-size:.75rem;text-transform:uppercase;letter-spacing:.08em}.app-name{display:block;font-weight:750}.app-kind{display:block;margin-top:.2rem}.number{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-variant-numeric:tabular-nums}.state,.alert{display:inline-flex;align-items:center;gap:.45rem;font-weight:700}.state::before,.alert::before{content:"";width:.62rem;height:.62rem;border:2px solid currentColor;border-radius:50%}.online,.healthy{color:var(--signal)}.stopped{color:var(--stop)}.warning{color:var(--warn)}.unavailable{color:var(--muted)}.empty{padding:3rem;text-align:center;color:var(--muted)}code{color:var(--signal);font-family:ui-monospace,SFMono-Regular,Consolas,monospace}footer{padding:1.25rem 0 3rem;border-top:1px solid var(--line);color:var(--muted);font-size:.85rem}@media(max-width:720px){.rail{grid-template-columns:1fr 1fr}h1{letter-spacing:-.045em}}@media(prefers-color-scheme:light){:root{--ink:#15211c;--muted:#53635c;--surface:#fff;--panel:#eef5f1;--line:#bccbc4;--signal:#087443;--warn:#8a5700;--stop:#a52c32;--paper:#f7faf8}}@media(prefers-contrast:more){:root{--line:currentColor}}@media(prefers-reduced-motion:reduce){*{scroll-behavior:auto!important}}</style></head><body><a class="skip" href="#applications">Skip to applications</a><header><p class="eyebrow">PAM / manager flight recorder</p><h1>';
    private const SUMMARY_MIDDLE = '</h1><p class="lede">A private, read-only snapshot of process health and capacity. It contains process metadata, but excludes commands, paths, environment values, network data and log contents.</p></header><main><section class="rail" aria-label="Manager summary"><div class="metric"><span>Managed</span><strong>';
    private const SUMMARY_ONLINE = '</strong></div><div class="metric"><span>Online</span><strong>';
    private const SUMMARY_MEMORY = '</strong></div><div class="metric"><span>Resident memory</span><strong>';
    private const SUMMARY_TASKS = '</strong></div><div class="metric"><span>Tasks</span><strong>';
    private const TABLE_START = '</strong></div></section><section id="applications" aria-labelledby="applications-title"><h2 id="applications-title">Applications</h2><div class="table-wrap" tabindex="0" role="region" aria-label="Managed applications, horizontally scrollable"><table><caption>Current process state with bounded one-minute history. Status and trends are written as text and never communicated by color alone.</caption><thead><tr><th scope="col">Application</th><th scope="col">State</th><th scope="col">Workers</th><th scope="col">RSS</th><th scope="col">Tasks</th><th scope="col">Resource signal</th><th scope="col">Samples</th><th scope="col">Peak RSS</th><th scope="col">RSS trend</th></tr></thead><tbody>';
    private const DOCUMENT_END = '</tbody></table></div></section></main><footer>Generated locally by <code>pam dashboard</code>. Refresh by creating a new snapshot; existing files are never overwritten.</footer></body></html>
';
    private const LIVE_STYLE = '.livebar{display:flex;align-items:center;justify-content:space-between;gap:1rem;min-height:3.5rem;padding:.5rem max(1rem,calc((100% - 1180px)/2));border-bottom:1px solid var(--line);background:var(--panel);color:var(--muted);font-size:.82rem}.livebar strong{color:var(--ink)}.refresh{display:inline-flex;align-items:center;min-height:44px;padding:0 1rem;border:2px solid var(--signal);color:var(--signal);font-weight:750;text-decoration:none}.refresh:hover,.refresh:focus-visible{background:var(--signal);color:var(--paper);outline:3px solid var(--ink);outline-offset:2px}@media(max-width:560px){.livebar{align-items:flex-start;flex-direction:column;padding-block:1rem}}</style>';
    private const LIVE_BODY = '<body><aside class="livebar" aria-label="Live dashboard controls"><p><strong>Live local view</strong><br>Snapshot generated at Unix millisecond %GENERATED%. Automatic refresh is off to preserve reading and keyboard context.</p><a class="refresh" href="/">Refresh now</a></aside>';

    /**
     * dashboard_applications(): one DashboardApplication per record.
     *
     * @return list<array{name: string, kindLabel: string, online: bool, workers: int, rssBytes: int, tasks: int, alertLabel: string, alertClass: string, warning: bool, historySamples: int, peakRssBytes: int, rssDeltaBytes: ?int}>
     * @throws \RuntimeException
     */
    public static function applications(Paths $paths): array
    {
        $applications = [];
        foreach (Records::all($paths) as $record) {
            $state = Records::runningState($record);
            $online = $state !== null && MasterState::isRunning($state);
            $resources = $online ? ResourceMonitor::processTree($state['pid']) : ResourceMonitor::empty();
            $alert = Records::resourceAlertState($record, $resources);
            $entries = ResourceHistory::read($paths, $record['name'])['entries'];
            $rss = array_column($entries, 'rssBytes');
            [$alertLabel, $alertClass] = match ($alert) {
                1 => ['Healthy', 'healthy'],
                2 => ['Memory warning', 'warning'],
                3 => ['Task warning', 'warning'],
                4 => ['Memory + task warning', 'warning'],
                default => ['Metrics unavailable', 'unavailable'],
            };
            $applications[] = [
                'name' => $record['name'],
                'kindLabel' => $record['kindCode'] === 2 ? 'Laravel Octane' : 'PAM Runtime',
                'online' => $online,
                'workers' => $state['workers'] ?? 0,
                'rssBytes' => $resources['rssBytes'],
                'tasks' => $resources['tasks'],
                'alertLabel' => $alertLabel,
                'alertClass' => $alertClass,
                'warning' => in_array($alert, [2, 3, 4], true),
                'historySamples' => count($entries),
                'peakRssBytes' => $rss === [] ? 0 : max($rss),
                'rssDeltaBytes' => count($rss) >= 2 ? $rss[count($rss) - 1] - $rss[0] : null,
            ];
        }
        return $applications;
    }

    /** render(). */
    public static function render(array $applications): string
    {
        $online = count(array_filter($applications, static fn (array $app): bool => $app['online']));
        $warnings = count(array_filter($applications, static fn (array $app): bool => $app['warning']));
        $totalRss = array_sum(array_column($applications, 'rssBytes'));
        $totalTasks = array_sum(array_column($applications, 'tasks'));
        if ($warnings > 0) {
            $summary = "{$warnings} resource warning" . ($warnings === 1 ? '' : 's');
        } elseif ($online === 0) {
            $summary = 'No applications online';
        } else {
            $summary = 'All observed applications healthy';
        }
        $rows = '';
        foreach ($applications as $app) {
            [$stateLabel, $stateClass] = $app['online'] ? ['Online', 'online'] : ['Stopped', 'stopped'];
            $rows .= '<tr><th scope="row"><span class="app-name">' . self::escape($app['name']) . '</span><span class="app-kind">' . $app['kindLabel']
                . "</span></th><td><span class=\"state {$stateClass}\">{$stateLabel}</span></td><td class=\"number\">{$app['workers']}</td><td class=\"number\">"
                . self::formatBytes($app['rssBytes']) . "</td><td class=\"number\">{$app['tasks']}</td><td><span class=\"alert {$app['alertClass']}\">{$app['alertLabel']}</span></td><td class=\"number\">{$app['historySamples']}</td><td class=\"number\">"
                . self::formatBytes($app['peakRssBytes']) . '</td><td>' . self::formatDelta($app['rssDeltaBytes']) . '</td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="9" class="empty">No managed applications yet. Start one with <code>pam up … --name api</code>.</td></tr>';
        }
        return self::DOCUMENT_START . self::escape($summary) . self::SUMMARY_MIDDLE . count($applications)
            . self::SUMMARY_ONLINE . $online . self::SUMMARY_MEMORY . self::formatBytes($totalRss)
            . self::SUMMARY_TASKS . $totalTasks . self::TABLE_START . $rows . self::DOCUMENT_END;
    }

    /** render_live(): render() plus the live bar (generated time, manual refresh link). */
    public static function renderLive(array $applications): string
    {
        $html = self::render($applications);
        $generated = (string) (int) floor(microtime(true) * 1000);
        $html = self::replaceFirst($html, '</style>', self::LIVE_STYLE);
        return self::replaceFirst($html, '<body>', str_replace('%GENERATED%', $generated, self::LIVE_BODY));
    }

    private static function replaceFirst(string $haystack, string $needle, string $replacement): string
    {
        $position = strpos($haystack, $needle);
        return $position === false ? $haystack : substr_replace($haystack, $replacement, $position, strlen($needle));
    }

    public static function escape(string $value): string
    {
        return str_replace(['&', '<', '>', '"', "'"], ['&amp;', '&lt;', '&gt;', '&quot;', '&#39;'], $value);
    }

    /** format_bytes(): B, then one decimal (ties to even, as Rust formats) in KiB..TiB. */
    public static function formatBytes(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024.0 && $unit + 1 < count($units)) {
            $value /= 1024.0;
            $unit++;
        }
        if ($unit === 0) {
            return "{$bytes} B";
        }
        $scaled = $value * 10;
        if ($scaled - floor($scaled) === 0.5) {
            $rounded = floor($scaled);
            if (fmod($rounded, 2.0) !== 0.0) {
                $rounded++;
            }
            return sprintf('%.1f %s', $rounded / 10, $units[$unit]);
        }
        return sprintf('%.1f %s', $value, $units[$unit]);
    }

    private static function formatDelta(?int $delta): string
    {
        return match (true) {
            $delta === null => 'Collecting',
            $delta > 0 => 'Up ' . self::formatBytes($delta),
            $delta < 0 => 'Down ' . self::formatBytes(-$delta),
            default => 'Stable',
        };
    }
}
