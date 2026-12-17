<?php declare(strict_types=1);

namespace LaravelSmartOCR\Training\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class TrainedAgent extends Model
{
    protected $table = 'trained_agents';

    protected $fillable = [
        'name', 'slug', 'document_type', 'version', 'status',
        'instructions', 'field_definitions', 'validation_config',
        'classification_config', 'training_config', 'trained_at', 'example_count',
    ];

    protected $casts = [
        'field_definitions'     => 'array',
        'validation_config'     => 'array',
        'classification_config' => 'array',
        'training_config'       => 'array',
        'trained_at'            => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (empty($model->slug)) {
                $model->slug = Str::slug($model->name);
            }
        });
    }

    public function trainingExamples(): HasMany
    {
        return $this->hasMany(TrainingExample::class, 'trained_agent_id');
    }

    public function learnedPatterns(): HasMany
    {
        return $this->hasMany(LearnedPattern::class, 'trained_agent_id');
    }

    public function classificationWeights(): HasMany
    {
        return $this->hasMany(ClassificationWeight::class, 'trained_agent_id');
    }

    public function activePatternsForField(string $field): \Illuminate\Database\Eloquent\Collection
    {
        return $this->learnedPatterns()
            ->where('field_name', $field)
            ->where('is_active', true)
            ->orderByDesc('precision_score')
            ->get();
    }

    public function isTrained(): bool
    {
        return $this->trained_at !== null;
    }

    public function incrementVersion(): void
    {
        $this->increment('version');
        // Deactivate patterns from old versions
        $this->learnedPatterns()
            ->where('agent_version', '<', $this->version)
            ->update(['is_active' => false]);
    }

    public function fieldDefinitionFor(string $name): ?array
    {
        foreach ($this->field_definitions ?? [] as $def) {
            if ($def['name'] === $name) return $def;
        }
        return null;
    }

    public static function findByName(string $name): ?static
    {
        return static::where('name', $name)->orWhere('slug', Str::slug($name))->first();
    }
}
