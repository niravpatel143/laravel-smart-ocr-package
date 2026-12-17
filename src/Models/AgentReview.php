<?php declare(strict_types=1);

namespace LaravelSmartOCR\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use LaravelSmartOCR\Agent\AgentResult;
use LaravelSmartOCR\Events\AgentReviewFlagged;
use LaravelSmartOCR\Events\AgentReviewResolved;

class AgentReview extends Model
{
    protected $table = 'agent_reviews';

    protected $fillable = [
        'document_path',
        'document_hash',
        'document_type',
        'agent_status',
        'extracted_data',
        'issues',
        'suggested_actions',
        'execution_report',
        'ocr_text',
        'reason',
        'flagged_by',
        'status',
        'reviewer_id',
        'reviewer_notes',
        'reviewed_at',
    ];

    protected $casts = [
        'extracted_data'   => 'array',
        'issues'           => 'array',
        'suggested_actions'=> 'array',
        'execution_report' => 'array',
        'reviewed_at'      => 'datetime',
    ];

    // ── Factory ───────────────────────────────────────────────────────────

    /**
     * Create an AgentReview record from an AgentResult.
     * Dispatches AgentReviewFlagged event.
     */
    public static function createFromResult(
        AgentResult $result,
        string      $filePath  = '',
        string      $reason    = '',
        string      $flaggedBy = 'agent',
        ?string     $ocrText   = null,
    ): self {
        $hash = $filePath && file_exists($filePath)
            ? hash_file('sha256', $filePath)
            : null;

        $review = self::create([
            'document_path'    => $filePath ?: null,
            'document_hash'    => $hash,
            'document_type'    => $result->documentType,
            'agent_status'     => $result->status,
            'extracted_data'   => $result->data ?: null,
            'issues'           => array_map(fn($i) => $i->toArray(), $result->issues),
            'suggested_actions'=> $result->suggestedActions ?: null,
            'execution_report' => $result->executionReport->toArray(),
            'ocr_text'         => $ocrText,
            'reason'           => $reason ?: self::reasonFromResult($result),
            'flagged_by'       => $flaggedBy,
            'status'           => 'pending',
        ]);

        event(new AgentReviewFlagged($review, $result));

        return $review;
    }

    // ── Status transitions ────────────────────────────────────────────────

    public function approve(?string $reviewerId = null, ?string $notes = null): self
    {
        $this->update([
            'status'         => 'approved',
            'reviewer_id'    => $reviewerId,
            'reviewer_notes' => $notes,
            'reviewed_at'    => now(),
        ]);

        event(new AgentReviewResolved($this));

        return $this;
    }

    public function reject(?string $reviewerId = null, ?string $notes = null): self
    {
        $this->update([
            'status'         => 'rejected',
            'reviewer_id'    => $reviewerId,
            'reviewer_notes' => $notes,
            'reviewed_at'    => now(),
        ]);

        event(new AgentReviewResolved($this));

        return $this;
    }

    // ── State helpers ─────────────────────────────────────────────────────

    public function isPending(): bool  { return $this->status === 'pending'; }
    public function isApproved(): bool { return $this->status === 'approved'; }
    public function isRejected(): bool { return $this->status === 'rejected'; }
    public function isResolved(): bool { return ! $this->isPending(); }

    // ── Scopes ────────────────────────────────────────────────────────────

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    public function scopeForType(Builder $query, string $type): Builder
    {
        return $query->where('document_type', $type);
    }

    public function scopeOldest(Builder $query): Builder
    {
        return $query->orderBy('created_at');
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private static function reasonFromResult(AgentResult $result): string
    {
        if (! empty($result->issues)) {
            $messages = array_map(fn($i) => $i->message, $result->issues);
            return implode('; ', array_slice($messages, 0, 3));
        }

        if ($result->documentType === 'unknown') {
            return 'Document type could not be classified with sufficient confidence';
        }

        return "Agent status: {$result->status}";
    }

    /**
     * Safely attempt record creation — returns null if table does not exist yet.
     */
    public static function tryCreate(
        AgentResult $result,
        string      $filePath  = '',
        string      $reason    = '',
        string      $flaggedBy = 'agent',
        ?string     $ocrText   = null,
    ): ?self {
        try {
            return self::createFromResult($result, $filePath, $reason, $flaggedBy, $ocrText);
        } catch (\Throwable) {
            return null;
        }
    }
}
