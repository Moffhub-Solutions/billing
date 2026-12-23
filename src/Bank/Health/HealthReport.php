<?php

declare(strict_types=1);

namespace Moffhub\Billing\Bank\Health;

/** The outcome of one link's connection health check. Pass only when no check failed and the proof checks ran. */
final readonly class HealthReport
{
    /**
     * @param  list<HealthCheckResult>  $checks
     * @param  array<string, mixed>  $link  non secret description of the link
     */
    public function __construct(
        public string $linkId,
        public string $label,
        public array $link,
        public array $checks,
        public string $ranAt,
    ) {}

    public function passed(): bool
    {
        foreach ($checks = $this->checks as $check) {
            if ($check->status === HealthCheckResult::FAIL) {
                return false;
            }
        }

        return $checks !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'link_id' => $this->linkId,
            'label' => $this->label,
            'result' => $this->passed() ? 'PASS' : 'FAIL',
            'ran_at' => $this->ranAt,
            'link' => $this->link,
            'checks' => array_map(static fn (HealthCheckResult $c): array => $c->toArray(), $this->checks),
        ];
    }

    public function toText(): string
    {
        $lines = [
            'BANK CONNECTION HEALTH CHECK',
            'Result: '.($this->passed() ? 'PASS' : 'FAIL'),
            'Link: '.$this->linkId.' ('.$this->label.')',
            'Run at: '.$this->ranAt.' UTC',
        ];

        foreach (['bank_name', 'environment', 'transport', 'account_number'] as $key) {
            if (isset($this->link[$key]) && is_scalar($this->link[$key])) {
                $lines[] = ucfirst(str_replace('_', ' ', $key)).': '.(string) $this->link[$key];
            }
        }

        $lines[] = '';

        foreach ($this->checks as $check) {
            $lines[] = sprintf('[%s] %s (%.0f ms): %s', strtoupper($check->status), $check->name, $check->milliseconds, $check->detail);
        }

        return implode("\n", $lines)."\n";
    }

    public function toHtml(): string
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $rows = '';

        foreach ($this->checks as $check) {
            $rows .= '<tr class="'.$e($check->status).'"><td>'.$e($check->name).'</td><td>'.$e(strtoupper($check->status)).'</td><td>'
                .$e(sprintf('%.0f ms', $check->milliseconds)).'</td><td>'.$e($check->detail).'</td></tr>';
        }

        $meta = '';

        foreach (['bank_name', 'environment', 'transport', 'account_number'] as $key) {
            if (isset($this->link[$key]) && is_scalar($this->link[$key])) {
                $meta .= '<dt>'.$e(ucfirst(str_replace('_', ' ', $key))).'</dt><dd>'.$e((string) $this->link[$key]).'</dd>';
            }
        }

        $verdict = $this->passed() ? 'PASS' : 'FAIL';

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Bank connection health check</title>'
            .'<style>body{font-family:sans-serif;margin:2rem}h1{font-size:1.4rem}.v{font-size:2rem;font-weight:bold}'
            .'.PASS{color:#166534}.FAIL{color:#991b1b}table{border-collapse:collapse;width:100%}td,th{border:1px solid #999;padding:.4rem;text-align:left}'
            .'tr.fail{background:#fee2e2}tr.skip{color:#666}dl{display:grid;grid-template-columns:10rem 1fr}@media print{body{margin:0}}</style></head><body>'
            .'<h1>Bank connection health check</h1><p class="v '.$verdict.'">'.$verdict.'</p>'
            .'<dl><dt>Link</dt><dd>'.$e($this->linkId.' ('.$this->label.')').'</dd><dt>Run at</dt><dd>'.$e($this->ranAt).' UTC</dd>'.$meta.'</dl>'
            .'<table><thead><tr><th>Check</th><th>Result</th><th>Time</th><th>Detail</th></tr></thead><tbody>'.$rows.'</tbody></table></body></html>';
    }
}
