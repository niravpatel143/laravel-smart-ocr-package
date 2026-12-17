<?php declare(strict_types=1);

namespace LaravelSmartOCR\Console\Commands;

use Illuminate\Console\Command;
use LaravelSmartOCR\Training\AgentTrainer;
use LaravelSmartOCR\Training\Models\TrainedAgent;

/**
 * Artisan command: smart-ocr:train {agent?}
 *
 * Runs the learning algorithms for a named trained agent and prints an
 * evaluation report showing field-level accuracy improvements.
 *
 * Usage:
 *   php artisan smart-ocr:train my-invoice-agent
 *   php artisan smart-ocr:train --all
 */
class TrainAgentCommand extends Command
{
    protected $signature = 'smart-ocr:train
        {agent? : Name or slug of the agent to train}
        {--all  : Train all active agents}
        {--evaluate : Run evaluation after training and print report}';

    protected $description = 'Train a local document agent using stored examples and learned patterns';

    public function handle(): int
    {
        if ($this->option('all')) {
            return $this->trainAll();
        }

        $name = $this->argument('agent');
        if ($name === null) {
            $this->error('Provide an agent name or use --all.');
            return self::FAILURE;
        }

        return $this->trainOne($name);
    }

    private function trainOne(string $name): int
    {
        $this->info("Training agent: {$name}");

        try {
            $trainer = AgentTrainer::load($name);
            $trainer->train();

            $this->info("  Agent trained successfully (version {$trainer->getModel()->version}).");

            $count = $trainer->getModel()->learnedPatterns()->where('is_active', true)->count();
            $this->line("  Learned patterns: {$count}");

            if ($this->option('evaluate')) {
                $this->runEvaluation($trainer);
            }

            return self::SUCCESS;
        } catch (\RuntimeException $e) {
            $this->error("  {$e->getMessage()}");
            return self::FAILURE;
        }
    }

    private function trainAll(): int
    {
        $agents = TrainedAgent::whereIn('status', ['draft', 'active'])->get();

        if ($agents->isEmpty()) {
            $this->warn('No agents found to train.');
            return self::SUCCESS;
        }

        $ok = 0;
        foreach ($agents as $agent) {
            $result = $this->trainOne($agent->name);
            if ($result === self::SUCCESS) $ok++;
        }

        $this->info("{$ok}/{$agents->count()} agents trained.");
        return $ok === $agents->count() ? self::SUCCESS : self::FAILURE;
    }

    private function runEvaluation(AgentTrainer $trainer): void
    {
        $this->line('  Running evaluation...');
        $report = $trainer->evaluate();

        $rows = [];
        foreach ($report->fieldReports as $field => $stats) {
            $rows[] = [
                $field,
                number_format($report->baselineAccuracy($field) * 100, 1) . '%',
                number_format($stats['accuracy'] * 100, 1) . '%',
                sprintf('%+.1f%%', $report->improvement($field) * 100),
                "{$stats['correct']}/{$stats['total']}",
            ];
        }

        $this->table(
            ['Field', 'Baseline', 'Trained', 'Improvement', 'Correct/Total'],
            $rows,
        );

        $this->line(sprintf(
            '  Overall: baseline=%.1f%% → trained=%.1f%% (Δ%+.1f%%)',
            $report->baselineOverallAccuracy() * 100,
            $report->overallAccuracy * 100,
            $report->overallImprovement() * 100,
        ));
    }
}
