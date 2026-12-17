<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Reports;

final class ReportStep
{
    public function __construct(
        public readonly string  $name,
        public readonly string  $status,     // completed|skipped|failed
        public readonly float   $durationMs = 0.0,
        public readonly ?string $note = null,
    ) {}

    public function toArray(): array
    {
        $arr = [
            'step'        => $this->name,
            'status'      => $this->status,
            'duration_ms' => round($this->durationMs, 2),
        ];
        if ($this->note !== null) {
            $arr['note'] = $this->note;
        }
        return $arr;
    }
}
