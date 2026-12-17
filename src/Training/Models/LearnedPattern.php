<?php declare(strict_types=1);

namespace LaravelSmartOCR\Training\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LearnedPattern extends Model
{
    protected $table = 'learned_patterns';

    protected $fillable = [
        'trained_agent_id', 'agent_version', 'field_name', 'pattern_type',
        'pattern', 'trigger_terms', 'priority', 'precision_score',
        'recall_score', 'sample_count', 'hit_count', 'is_active',
    ];

    protected $casts = [
        'trigger_terms'   => 'array',
        'is_active'       => 'boolean',
        'precision_score' => 'float',
        'recall_score'    => 'float',
    ];

    public function trainedAgent(): BelongsTo
    {
        return $this->belongsTo(TrainedAgent::class, 'trained_agent_id');
    }

    public function f1Score(): float
    {
        $p = $this->precision_score;
        $r = $this->recall_score;
        return ($p + $r) > 0 ? 2 * $p * $r / ($p + $r) : 0.0;
    }
}
