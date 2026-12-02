<?php

declare(strict_types=1);

namespace Nimbus\Audit;

use Arcano\Database\DatabaseInterface;
use Arcano\ORM\SchemaInterface;
use Nimbus\Auth\AuthContext;
use Nimbus\Auth\Principal;
use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\ArcanoManager;
use Nimbus\Database\EntityChange;
use Nimbus\Http\ClientIpResolver;
use Pam\Http\Request;

/**
 * The activity log in the `activity_log` table: manual entries (`activity()->log()`), the
 * entity changes `AuditObserver` records, queries by subject, causer or log, and pruning.
 *
 * The causer, IP address and user agent come from the current request scope of the
 * container (the authenticated principal and the request), read on every write: nothing of
 * a request stays in the instance, so one instance serves every request of a worker. The IP
 * address and user agent are recorded only when enabled.
 *
 * Each write runs in its own transaction, which is a savepoint when the caller has one open:
 * a failed write never leaves the caller's transaction unusable, and rolls back with it.
 */
final class AuditLog
{
    /** Fields never recorded from entities, whatever the entity says. */
    public const array ALWAYS_EXCLUDED = [
        'password',
        'password_hash',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'api_token',
        'token_hash',
        'secret',
    ];

    public const string MASK = '***';

    private const string TABLE = 'activity_log';

    private static ?self $default = null;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param (\Closure(): int)|null $clock */
    public function __construct(
        private readonly ArcanoDatabaseProvider|DatabaseInterface $database,
        private readonly ?Container $container = null,
        private readonly ?ArcanoManager $arcano = null,
        private readonly bool $recordIpAddress = false,
        private readonly bool $recordUserAgent = false,
        private readonly ClientIpResolver $clientIp = new ClientIpResolver(),
        private readonly ?string $connection = null,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    /** The instance `activity()` uses; the service provider sets it at boot. */
    public static function setDefault(?self $log): void
    {
        self::$default = $log;
    }

    public static function default(): self
    {
        return self::$default ?? throw new \LogicException(
            'No default AuditLog: register AuditServiceProvider or call AuditLog::setDefault().',
        );
    }

    public function activity(string $logName = 'default'): PendingActivity
    {
        return new PendingActivity($this, $logName);
    }

    /**
     * Records an entity change of an `Auditable` entity (called by `AuditObserver`): the new
     * values on creation, the changed fields before and after on update, the old values on
     * deletion; `$exclude` fields are left out and `$mask` fields recorded as `***`.
     *
     * @param list<string> $exclude
     * @param list<string> $mask
     * @return int|null The entry id; null when every changed field is excluded.
     */
    public function recordChange(EntityChange $change, array $exclude = [], array $mask = [], string $logName = 'default'): ?int
    {
        $excluded = array_flip([...self::ALWAYS_EXCLUDED, ...$exclude]);
        $masked = array_flip($mask);
        $fields = match ($change->type->value) {
            'updated' => $change->changedFields(),
            'created' => array_map('strval', array_keys($change->after)),
            default => array_map('strval', array_keys($change->before)),
        };
        $fields = array_values(array_filter($fields, static fn (string $field): bool => !isset($excluded[$field])));
        if ($fields === [] && $change->type->value === 'updated') {
            return null;
        }
        $properties = [];
        if ($change->type->value !== 'created') {
            $properties['old'] = self::values($change->before, $fields, $masked);
        }
        if ($change->type->value !== 'deleted') {
            $properties['attributes'] = self::values($change->after, $fields, $masked);
        }
        return $this->write(
            $logName,
            $change->type->value,
            $change->role . ' ' . $change->type->value,
            $change->role,
            $this->primaryKey($change->role, $change->type->value === 'deleted' ? $change->before : $change->after),
            $properties,
            null,
        );
    }

    /**
     * Entries about a subject, newest first: an entity, or a subject type with its id.
     *
     * @return list<Activity>
     */
    public function forSubject(object|string $subject, int|string|null $id = null, int $limit = 50): array
    {
        [$type, $key] = $this->subjectKey($subject, $id);
        $query = $this->db()->select()->from(self::TABLE)->where('subject_type', $type);
        if ($key !== null) {
            $query->where('subject_id', $key);
        }
        return self::activities($query->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->limit(self::limit($limit))->fetchAll());
    }

    /** @return list<Activity> Entries caused by `$causer` (`user:42`), newest first. */
    public function causedBy(string $causer, int $limit = 50): array
    {
        return self::activities($this->db()->select()->from(self::TABLE)->where('causer', $causer)
            ->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->limit(self::limit($limit))->fetchAll());
    }

    /** @return list<Activity> Entries of a log, newest first. */
    public function inLog(string $logName, int $limit = 50): array
    {
        return self::activities($this->db()->select()->from(self::TABLE)->where('log_name', $logName)
            ->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->limit(self::limit($limit))->fetchAll());
    }

    /** Deletes the entries older than `$days` days (of one log, or all) and returns how many. */
    public function prune(int $days, ?string $logName = null): int
    {
        if ($days < 1) {
            throw new \InvalidArgumentException('The audit retention is at least one day.');
        }
        $query = $this->db()->delete(self::TABLE)->where('created_at', '<', ($this->clock)() - $days * 86_400);
        if ($logName !== null) {
            $query->where('log_name', $logName);
        }
        return $query->run();
    }

    /**
     * Writes one entry and returns its id.
     *
     * @internal Use activity()->log() or the AuditObserver.
     * @param array<string, mixed> $properties
     * @param array{0: ?string}|null $causer An explicit causer; null reads the request's principal.
     */
    public function write(
        string $logName,
        ?string $event,
        string $description,
        ?string $subjectType,
        ?string $subjectId,
        array $properties,
        ?array $causer,
    ): int {
        if ($logName === '' || strlen($logName) > 64 || ($event !== null && ($event === '' || strlen($event) > 64))) {
            throw new \InvalidArgumentException('Audit log names and events have 1 to 64 characters.');
        }
        $request = $this->container?->scopedValue(Request::class);
        $request = $request instanceof Request ? $request : null;
        $values = [
            'log_name' => $logName,
            'event' => $event,
            'description' => $description,
            'subject_type' => self::truncate($subjectType, 191),
            'subject_id' => self::truncate($subjectId, 64),
            'causer' => self::truncate($causer === null ? $this->currentCauser() : $causer[0], 191),
            'properties' => json_encode(
                $properties,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            ),
            'ip_address' => $this->recordIpAddress && $request !== null ? self::truncate($this->clientIp->resolve($request), 45) : null,
            'user_agent' => $this->recordUserAgent && $request !== null
                ? self::truncate($request->getHeader('user-agent'), 255)
                : null,
            'created_at' => ($this->clock)(),
        ];
        $db = $this->db();
        $id = $db->transaction(static fn (): mixed => $db->insert(self::TABLE)->values($values)->run());
        return is_numeric($id) ? (int) $id : 0;
    }

    /**
     * The subject type and id of an entity (its Arcano role and primary key) or of a type and id.
     *
     * @internal
     * @return array{?string, ?string}
     */
    public function subjectKey(object|string $subject, int|string|null $id = null): array
    {
        if (is_string($subject)) {
            return [$subject, $id === null ? null : (string) $id];
        }
        if ($this->arcano !== null) {
            $orm = $this->arcano->orm();
            $role = $orm->resolveRole($subject);
            $fields = self::keyed($orm->getMapper($subject)->fetchFields($subject));
            return [$role, $id === null ? $this->primaryKey($role, $fields) : (string) $id];
        }
        $vars = get_object_vars($subject);
        $key = $id ?? ($vars['id'] ?? null);
        return [$subject::class, is_int($key) || is_string($key) ? (string) $key : null];
    }

    /** @param array<string, mixed> $fields */
    private function primaryKey(string $role, array $fields): ?string
    {
        $keys = ['id'];
        if ($this->arcano !== null) {
            $schema = $this->arcano->orm()->getSchema();
            $defined = $schema->define($role, SchemaInterface::PRIMARY_KEY);
            $keys = is_array($defined) ? array_values(array_filter($defined, is_string(...))) : (is_string($defined) ? [$defined] : ['id']);
        }
        $parts = [];
        foreach ($keys as $key) {
            $value = $fields[$key] ?? null;
            if (!is_int($value) && !is_string($value)) {
                return null;
            }
            $parts[] = (string) $value;
        }
        return $parts === [] ? null : implode(':', $parts);
    }

    private function currentCauser(): ?string
    {
        if ($this->container === null) {
            return null;
        }
        $auth = $this->container->scopedValue(AuthContext::class);
        if ($auth instanceof AuthContext) {
            return $auth->principal->identifier();
        }
        $principal = $this->container->scopedValue(Principal::class);
        return $principal instanceof Principal ? $principal->identifier() : null;
    }

    private function db(): DatabaseInterface
    {
        return $this->database instanceof ArcanoDatabaseProvider
            ? $this->database->database($this->connection)
            : $this->database;
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $fields
     * @param array<string, int> $masked
     * @return array<string, mixed>
     */
    private static function values(array $values, array $fields, array $masked): array
    {
        $kept = [];
        foreach ($fields as $field) {
            $value = $values[$field] ?? null;
            $kept[$field] = match (true) {
                isset($masked[$field]) => self::MASK,
                $value === null, is_scalar($value) => $value,
                default => EntityChange::normalize($value),
            };
        }
        return $kept;
    }

    /**
     * @param array<mixed> $rows
     * @return list<Activity>
     */
    private static function activities(array $rows): array
    {
        $activities = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $properties = is_string($row['properties'] ?? null)
                ? json_decode($row['properties'], true, 64, JSON_INVALID_UTF8_SUBSTITUTE)
                : [];
            $activities[] = new Activity(
                self::int($row['id'] ?? null),
                self::string($row['log_name'] ?? null) ?? 'default',
                self::string($row['event'] ?? null),
                self::string($row['description'] ?? null) ?? '',
                self::string($row['subject_type'] ?? null),
                self::string($row['subject_id'] ?? null),
                self::string($row['causer'] ?? null),
                is_array($properties) ? self::keyed($properties) : [],
                self::string($row['ip_address'] ?? null),
                self::string($row['user_agent'] ?? null),
                self::int($row['created_at'] ?? null),
            );
        }
        return $activities;
    }

    /**
     * @param array<mixed> $values
     * @return array<string, mixed>
     */
    private static function keyed(array $values): array
    {
        $keyed = [];
        foreach ($values as $key => $value) {
            $keyed[(string) $key] = $value;
        }
        return $keyed;
    }

    private static function limit(int $limit): int
    {
        return max(1, min($limit, 1_000));
    }

    private static function truncate(?string $value, int $length): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $length);
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function string(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }
}
