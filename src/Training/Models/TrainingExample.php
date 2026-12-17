<?php declare(strict_types=1);

namespace LaravelSmartOCR\Training\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrainingExample extends Model
{
    protected $table = 'training_examples';

    protected $fillable = [
        'trained_agent_id', 'name', 'document_path', 'document_hash',
        'ocr_text', 'ground_truth', 'agent_output', 'field_scores',
        'overall_score', 'source', 'review_id',
    ];

    protected $casts = [
        'ground_truth' => 'array',
        'agent_output' => 'array',
        'field_scores' => 'array',
    ];

    public function trainedAgent(): BelongsTo
    {
        return $this->belongsTo(TrainedAgent::class, 'trained_agent_id');
    }

    public function fieldAccuracy(): float
    {
        $scores = $this->field_scores ?? [];
        if (empty($scores)) return 0.0;
        return array_sum($scores) / count($scores);
    }
}
