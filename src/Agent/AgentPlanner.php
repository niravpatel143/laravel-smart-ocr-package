<?php declare(strict_types=1);

namespace LaravelSmartOCR\Agent;

final class AgentPlanner
{
    /**
     * Build an ordered list of step names for the given configuration.
     *
     * @return string[]
     */
    public function plan(
        string  $expectedType,
        bool    $doExtract,
        bool    $doValidate,
        bool    $checkDuplicates,
        ?string $schema,
    ): array {
        $steps = ['inspect', 'classify', 'select_driver', 'extract_text'];

        if ($doExtract || $schema !== null) {
            $steps[] = 'extract_fields';
        }

        if ($doValidate) {
            $steps[] = 'validate_fields';
        }

        if ($checkDuplicates) {
            $steps[] = 'check_duplicates';
        }

        $steps[] = 'generate_report';

        return $steps;
    }

    /**
     * Select the best available local driver given a preference list.
     *
     * Preference logic:
     *  - Respect $forcedDriver if set.
     *  - Walk $preferredDrivers until one has a non-empty config.
     *  - Fall back to the package default.
     *  - Never auto-select a cloud driver unless it has credentials configured
     *    AND the developer has explicitly listed it.
     */
    public function selectDriver(
        string $filePath,
        ?string $forcedDriver,
        array $preferredDrivers,
        string $defaultDriver,
        array $driversConfig,
    ): string {
        if ($forcedDriver !== null) {
            return $forcedDriver;
        }

        $mimeType = $this->detectMime($filePath);
        $isPdf    = str_contains($mimeType, 'pdf');

        // Preferred driver walk
        foreach ($preferredDrivers as $driver) {
            if ($this->driverAvailable($driver, $isPdf, $driversConfig)) {
                return $driver;
            }
        }

        // Automatic selection: prefer local drivers
        if ($isPdf && $this->driverAvailable('pdf', true, $driversConfig)) {
            return 'pdf';
        }

        if ($this->driverAvailable('tesseract', false, $driversConfig)) {
            return 'tesseract';
        }

        return $defaultDriver;
    }

    private function driverAvailable(string $driver, bool $isPdf, array $config): bool
    {
        return match ($driver) {
            'pdf'       => $isPdf,
            'tesseract' => ! empty($config['tesseract']['binary'] ?? ''),
            // Cloud drivers are only available when explicitly listed
            default     => false,
        };
    }

    private function detectMime(string $filePath): string
    {
        if (! file_exists($filePath)) return 'application/octet-stream';
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        return $finfo->file($filePath) ?: 'application/octet-stream';
    }
}
