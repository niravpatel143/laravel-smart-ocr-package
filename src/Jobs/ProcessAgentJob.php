<?php declare(strict_types=1);

namespace LaravelSmartOCR\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use LaravelSmartOCR\Agent\DocumentAgent;
use LaravelSmartOCR\Events\DocumentAgentCompleted;
use LaravelSmartOCR\Events\DocumentAgentFailed;
use LaravelSmartOCR\Services\OCRManager;

final class ProcessAgentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $timeout = 300;

    public function __construct(
        public readonly string  $filePath,
        public readonly string  $expectedType     = 'unknown',
        public readonly bool    $doExtract        = false,
        public readonly bool    $doValidate       = false,
        public readonly bool    $checkDuplicates  = false,
        public readonly ?string $forcedDriver     = null,
        public readonly array   $preferredDrivers = [],
        public readonly ?string $schema           = null,
        public readonly array   $validationRules  = [],
    ) {}

    public function handle(OCRManager $manager): void
    {
        try {
            $agent = (new DocumentAgent($manager, $this->filePath, config('smart-ocr', [])))
                ->expect($this->expectedType);

            if ($this->doExtract)       $agent = $agent->extract();
            if ($this->doValidate)      $agent = $agent->validate($this->validationRules);
            if ($this->checkDuplicates) $agent = $agent->checkDuplicates();
            if ($this->forcedDriver)    $agent = $agent->using($this->forcedDriver);
            if ($this->preferredDrivers) $agent = $agent->prefer($this->preferredDrivers);
            if ($this->schema)          $agent = $agent->schema($this->schema);

            $result = $agent->run();

            event(new DocumentAgentCompleted($result));
        } catch (\Throwable $e) {
            event(new DocumentAgentFailed($this->filePath, $e));
            throw $e;
        }
    }

    public function failed(\Throwable $e): void
    {
        event(new DocumentAgentFailed($this->filePath, $e));
    }

    public function backoff(): array
    {
        return [30, 60, 120];
    }
}
