<?php declare(strict_types=1);

namespace LaravelSmartOCR\Training\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClassificationWeight extends Model
{
    protected $table = 'classification_weights';

    protected $fillable = [
        'trained_agent_id', 'agent_version', 'term', 'weight',
        'document_type', 'occurrence_count',
    ];

    protected $casts = [
        'weight' => 'float',
    ];

    public function trainedAgent(): BelongsTo
    {
        return $this->belongsTo(TrainedAgent::class, 'trained_agent_id');
    }
}
