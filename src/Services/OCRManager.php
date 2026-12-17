<?php

namespace LaravelSmartOCR\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Manager;
use LaravelSmartOCR\Contracts\OCRDriver;
use LaravelSmartOCR\Data\DocumentSource;
use LaravelSmartOCR\Drivers\AwsTextractDriver;
use LaravelSmartOCR\Drivers\AzureVisionDriver;
use LaravelSmartOCR\Drivers\ClaudeVisionDriver;
use LaravelSmartOCR\Drivers\GoogleVisionDriver;
use LaravelSmartOCR\Drivers\MistralOcrDriver;
use LaravelSmartOCR\Drivers\OpenAiCompatibleDriver;
use LaravelSmartOCR\Drivers\OpenAIVisionDriver;
use LaravelSmartOCR\Drivers\PdfTextDriver;
use LaravelSmartOCR\Drivers\TesseractDriver;
use LaravelSmartOCR\Agent\DocumentAgent;
use LaravelSmartOCR\Exceptions\DriverNotAvailableException;
use LaravelSmartOCR\Results\OcrResult;
use LaravelSmartOCR\Workflow\WorkflowBuilder;
use LaravelSmartOCR\Workflow\WorkflowRegistry;
use LaravelSmartOCR\Workflow\WorkflowResult;

class OCRManager extends Manager
{
    protected const BUILT_IN_DRIVERS = ['claude', 'openai', 'pdf', 'tesseract', 'google', 'aws', 'azure', 'mistral', 'openai_compatible'];

    public function getDefaultDriver(): string
    {
        return $this->config->get('smart-ocr.default', 'tesseract');
    }

    /**
     * Resolve an OCR driver by name and wrap it in OcrDriverBuilder.
     * Custom drivers: SmartOCR::extend('name', fn() => new MyDriver())
     * Built-in drivers: claude, openai, pdf, tesseract, google, aws, azure
     */
    public function driver($driver = null): OcrDriverBuilder
    {
        $driverName = $driver ?? $this->getDefaultDriver();

        if (isset($this->customCreators[$driverName])) {
            $resolved = parent::driver($driverName);

            if (! $resolved instanceof OCRDriver) {
                throw new DriverNotAvailableException(
                    "Custom driver factory for [{$driverName}] must return an instance of OCRDriver."
                );
            }

            return new OcrDriverBuilder($resolved, $driverName, $this);
        }

        $resolvedDriver = match ($driverName) {
            'claude'             => $this->createClaudeDriver(),
            'openai'             => $this->createOpenAIDriver(),
            'pdf'                => $this->createPdfDriver(),
            'tesseract'          => $this->createTesseractDriver(),
            'google'             => $this->createGoogleDriver(),
            'aws'                => $this->createAwsDriver(),
            'azure'              => $this->createAzureDriver(),
            'mistral'            => $this->createMistralDriver(),
            'openai_compatible'  => $this->createOpenAiCompatibleDriver(),
            default              => throw DriverNotAvailableException::unknown($driverName, self::BUILT_IN_DRIVERS),
        };

        return new OcrDriverBuilder($resolvedDriver, $driverName, $this);
    }

    // ── Driver factories ──────────────────────────────────────────────────

    protected function createClaudeDriver(): OCRDriver
    {
        return new ClaudeVisionDriver(
            $this->config->get('smart-ocr.drivers.claude', [])
        );
    }

    protected function createOpenAIDriver(): OCRDriver
    {
        return new OpenAIVisionDriver(
            $this->config->get('smart-ocr.drivers.openai', [])
        );
    }

    protected function createPdfDriver(): OCRDriver
    {
        return new PdfTextDriver(
            $this->config->get('smart-ocr.drivers.pdf', [])
        );
    }

    protected function createTesseractDriver(): OCRDriver
    {
        // TesseractDriver uses exec() directly — no PHP wrapper package needed.
        // Binary availability is checked lazily inside the driver on first use.
        return new TesseractDriver(
            $this->config->get('smart-ocr.drivers.tesseract', [])
        );
    }

    protected function createGoogleDriver(): OCRDriver
    {
        return new GoogleVisionDriver(
            $this->config->get('smart-ocr.drivers.google', [])
        );
    }

    protected function createAwsDriver(): OCRDriver
    {
        return new AwsTextractDriver(
            $this->config->get('smart-ocr.drivers.aws', [])
        );
    }

    protected function createAzureDriver(): OCRDriver
    {
        return new AzureVisionDriver(
            $this->config->get('smart-ocr.drivers.azure', [])
        );
    }

    protected function createMistralDriver(): OCRDriver
    {
        return new MistralOcrDriver();
    }

    protected function createOpenAiCompatibleDriver(): OCRDriver
    {
        return new OpenAiCompatibleDriver();
    }

    // ── Fluent from() API ─────────────────────────────────────────────────

    public function from(mixed $source): OcrDriverBuilder
    {
        $docSource = DocumentSource::parse($source);
        return $this->driver($this->getDefaultDriver())->withSource($docSource);
    }

    // ── Convenience pass-throughs ──────────────────────────────────────────

    /**
     * Extract all text from an image or document. Returns just the text string.
     * Accepts a file path, an UploadedFile, or a temp path.
     * Uses the configured default driver (tesseract by default — 100% free).
     *
     * Usage:
     *   $text = SmartOCR::getText($request->file('image'));
     *   $text = SmartOCR::getText('/path/to/image.jpg');
     */
    public function getText($document, string $language = 'eng'): string
    {
        $path = $document instanceof UploadedFile
            ? $document->getPathname()
            : $document;

        $result = $this->driver()->extract($path, ['language' => $language]);

        return $result['text'] ?? '';
    }

    /**
     * Extract all text using Tesseract — always free, always offline, no API key needed.
     * Install Tesseract once: https://github.com/UB-Mannheim/tesseract/wiki (Windows)
     *                          apt install tesseract-ocr (Linux)
     *                          brew install tesseract (macOS)
     *
     * Usage:
     *   $text = SmartOCR::freeText($request->file('image'));
     *   $text = SmartOCR::freeText('/path/to/scan.png', 'fra'); // French
     */
    public function freeText($document, string $language = 'eng'): string
    {
        $path = $document instanceof UploadedFile
            ? $document->getPathname()
            : $document;

        $result = $this->driver('tesseract')->extract($path, ['language' => $language]);

        return $result['text'] ?? '';
    }

    public function extract($document, array $options = []): array
    {
        return $this->driver()->extract($document, $options);
    }

    public function extractText($document, array $options = []): array
    {
        return $this->driver()->extract($document, $options);
    }

    public function extractWithTemplate($document, $templateId, array $options = []): array
    {
        $rawText = $this->driver()->extract($document, $options);
        return app('smart-ocr.templates')->applyTemplate($rawText, $templateId);
    }

    public function extractTable($document, array $options = []): array
    {
        return $this->driver()->extractTable($document, $options);
    }

    public function extractBarcode($document, array $options = []): array
    {
        return $this->driver()->extractBarcode($document, $options);
    }

    public function extractQRCode($document, array $options = []): array
    {
        return $this->driver()->extractQRCode($document, $options);
    }

    public function read($document, array $options = []): OcrResult
    {
        return $this->driver()->read($document, $options);
    }

    /**
     * Create an Auto Document Agent for the given file.
     *
     * Usage:
     *   $result = SmartOCR::agent($file)->expect('invoice')->extract()->validate()->run();
     */
    public function agent(mixed $file): DocumentAgent
    {
        return new DocumentAgent($this, $file, $this->config->get('smart-ocr', []));
    }

    /**
     * Create a new WorkflowBuilder for the given workflow name.
     *
     * Usage:
     *   SmartOCR::workflow('invoice-pipeline')
     *       ->input()
     *       ->ocr()
     *       ->classify()
     *       ->output()
     *       ->build();
     */
    public function workflow(string $name): WorkflowBuilder
    {
        return new WorkflowBuilder($name);
    }

    /**
     * Run a named workflow from the registry.
     *
     * Usage:
     *   SmartOCR::runWorkflow('invoice-pipeline', $filePath);
     */
    public function runWorkflow(string $name, mixed $file, array $inputs = []): WorkflowResult
    {
        return app(WorkflowRegistry::class)->run($name, $file, $inputs);
    }

    public function queue($document, ?string $driver = null, array $options = []): \Illuminate\Foundation\Bus\PendingDispatch
    {
        $driverName = $driver ?? $this->getDefaultDriver();
        $path       = is_string($document) ? $document : ($document instanceof \SplFileInfo ? $document->getPathname() : null);
        return \LaravelSmartOCR\Jobs\ProcessOcrJob::dispatch($path, $driverName, $options);
    }
}
