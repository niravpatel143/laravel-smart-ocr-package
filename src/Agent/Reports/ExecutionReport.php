<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent\Reports;

final class ExecutionReport
{
    /** @param ReportStep[] $steps */
    public function __construct(
        private readonly array  $steps,
        private readonly float  $durationMs,
        private readonly string $driver,
        private readonly string $classification,
        private readonly string $validationStatus,
        private readonly array  $warnings = [],
        private readonly array  $errors   = [],
    ) {}

    public function toArray(): array
    {
        return [
            'steps'             => array_map(fn(ReportStep $s) => $s->toArray(), $this->steps),
            'duration_ms'       => round($this->durationMs, 2),
            'driver'            => $this->driver,
            'classification'    => $this->classification,
            'validation_status' => $this->validationStatus,
            'warnings'          => $this->warnings,
            'errors'            => $this->errors,
        ];
    }

    public function getSteps(): array        { return $this->steps; }
    public function getDurationMs(): float   { return $this->durationMs; }
    public function getDriver(): string      { return $this->driver; }
    public function getValidationStatus(): string { return $this->validationStatus; }
    public function getWarnings(): array     { return $this->warnings; }
    public function getErrors(): array       { return $this->errors; }
}
