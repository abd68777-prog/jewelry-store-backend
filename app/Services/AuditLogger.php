<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Records sensitive dashboard actions (FR-USR-04 add-on).
 */
class AuditLogger
{
    /**
     * @param  array<string, mixed>|null  $changes  typically ['old' => [...], 'new' => [...]]
     */
    public function record(?User $actor, string $action, ?Model $subject = null, ?array $changes = null): AuditLog
    {
        return AuditLog::create([
            'user_id' => $actor?->id,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'changes' => $changes,
            'ip_address' => request()?->ip(),
        ]);
    }

    /**
     * Record the dirty attributes of a model that is about to be saved, as old/new pairs.
     */
    public function recordChanges(?User $actor, string $action, Model $subject): ?AuditLog
    {
        $new = $subject->getDirty();

        if ($new === []) {
            return null;
        }

        $old = array_intersect_key($subject->getOriginal(), $new);

        return $this->record($actor, $action, $subject, ['old' => $old, 'new' => $new]);
    }
}
