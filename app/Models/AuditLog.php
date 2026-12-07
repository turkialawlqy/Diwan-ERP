<?php

namespace App\Models;

use App\Services\ActiveBranch;
use App\Services\TenantManager;
use App\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use LogicException;

class AuditLog extends Model
{
    use BelongsToCompany;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
        'created_at' => 'datetime',
    ];

    /** The trail is append-only: a written row is never changed or removed through the model. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit log entries cannot be modified.'));
        static::deleting(fn () => throw new LogicException('Audit log entries cannot be deleted.'));
    }

    /** One id for everything logged during the same request or job, so the rows of one operation can be read together. */
    public static function operationId(): string
    {
        if (! app()->bound('audit.operation_id')) {
            app()->scoped('audit.operation_id', fn () => (string) Str::uuid());
        }

        return app('audit.operation_id');
    }

    /** Secrets never reach the log, whoever builds the payload: their values are replaced, the key stays visible. */
    public static function mask(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = static::mask($value);
            } elseif (is_string($key) && $value !== null && preg_match('/pass(word|code)|secret|token|api_?key|private_?key|(^|_)pin($|_)/i', $key)) {
                $values[$key] = '***';
            }
        }

        return $values;
    }

    protected static function branchOf(?Model $subject): ?int
    {
        if ($subject && array_key_exists('branch_id', $subject->getAttributes())) {
            return $subject->getAttribute('branch_id');
        }

        // Work done on behalf of another company (TenantManager::runAs inside a user's request) has no branch of
        // the signed-in user: asking for it would read the user's rights in a company that is not theirs.
        $user = auth()->user();
        $tenantId = app(TenantManager::class)->getTenantId();
        if ($user && $user->company_id && $tenantId && (int) $user->company_id !== (int) $tenantId) {
            return null;
        }

        return app(ActiveBranch::class)->id();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }

    /**
     * Write an audit entry without going through Eloquent events (so auditing
     * can never recurse) and without failing the business operation.
     */
    public static function record(string $event, ?Model $subject = null, array $old = [], array $new = [], ?int $companyId = null, ?int $userId = null, ?string $reason = null): void
    {
        try {
            $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

            [$old, $new] = [static::mask($old), static::mask($new)];

            static::query()->getQuery()->insert([
                'company_id' => $companyId ?? $subject?->getAttribute('company_id') ?? app(TenantManager::class)->getTenantId(),
                'branch_id' => rescue(fn () => static::branchOf($subject), null, false),
                'user_id' => $userId ?? auth()->id(),
                'event' => $event,
                'auditable_type' => $subject ? $subject->getMorphClass() : null,
                'auditable_id' => $subject?->getKey(),
                'old_values' => $old ? json_encode($old, JSON_UNESCAPED_UNICODE) : null,
                'new_values' => $new ? json_encode($new, JSON_UNESCAPED_UNICODE) : null,
                'reason' => $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 500) : null,
                'operation_id' => static::operationId(),
                'ip_address' => $request?->ip(),
                'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
                'url' => $request ? mb_substr($request->fullUrl(), 0, 500) : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
