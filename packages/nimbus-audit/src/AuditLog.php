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
use Nimbus\Database\EntityFields;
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
    /**
     * Fields never recorded from entities, whatever the entity says: the credential names of
     * `Nimbus\Database\EntityFields::SECRETS`. A field matches by its property name or its column
     * name (`passwordHash` and `password_hash` alike), and also by the normalized name
     * (lowercase, without `_` or `-`), so no spelling of these secrets is recorded.
     */
    public const array ALWAYS_EXCLUDED = EntityFields::SECRETS;

    /**
     * Recorded in place of a masked value: the fields an entity masks (`auditMask()`) and any
     * other field whose property or column name contains one of SECRET_NAME_PARTS
     * (`accessToken`, `client_secret`, `smtpPassword`) and whose value is text or a list. The
     * entry still says the field changed; a number, boolean, date or enum (`tokenExpiresAt`,
     * `passwordVersion`) is recorded as it is. Inside a value recorded as JSON (an array, a
     * `JsonSerializable`, JSON text), keys named the same way are masked too
     * (`settings.smtp.password`). A field or key named as a code (`otpCode`, `pin`,
     * `verification_code`; `EntityFields::isSecretCodeName()`) masks a number as well.
     */
    public const string MASK = '***';

    /**
     * Parts of a field or key name that mark it as holding a credential: the rule shared with
     * nimbus-admin, `EntityFields::SECRET_NAME_PARTS` (see `EntityFields::isSecretName()`). A
     * name matches when it contains one, so `tokenizer` and `secretary` match too: a text value
     * there is masked, which hides that value but loses no entry, while a missed secret would
     * stay readable in the log for good.
     */
    public const array SECRET_NAME_PARTS = EntityFields::SECRET_NAME_PARTS;

    /** How deep masking follows the arrays of a JSON value; anything deeper is masked whole. */
    private const int MAX_NESTED_DEPTH = 32;

    private const string TABLE = 'activity_log';

    private const int SCRUB_BATCH = 500;

    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    private static ?self $default = null;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @var array<string, array<string, string>> Column name by entity field, by role. */
    private array $columns = [];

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
     * The entries are keyed by the entity's field (property) names. A name in `$exclude`,
     * `$mask` or ALWAYS_EXCLUDED matches a field by its property name or by its column name
     * (`#[Column(name: 'customer_email')] $customerEmail` matches `customer_email` and
     * `customerEmail`); without the Arcano schema, the column name is the snake_case of the
     * property name.
     *
     * @param list<string> $exclude
     * @param list<string> $mask
     * @return int|null The entry id; null when every changed field is excluded.
     */
    public function recordChange(EntityChange $change, array $exclude = [], array $mask = [], string $logName = 'default'): ?int
    {
        $columns = $this->columnsOf($change->role);
        $excluded = array_flip([...self::ALWAYS_EXCLUDED, ...$exclude]);
        $masked = array_flip($mask);
        $fields = match ($change->type->value) {
            'updated' => $change->changedFields(),
            'created' => array_map('strval', array_keys($change->after)),
            default => array_map('strval', array_keys($change->before)),
        };
        $fields = array_values(array_filter(
            $fields,
            static fn (string $field): bool => !self::hidden($field, $columns, $excluded),
        ));
        if ($fields === [] && $change->type->value === 'updated') {
            return null;
        }
        $properties = [];
        if ($change->type->value !== 'created') {
            $properties['old'] = self::values($change->before, $fields, $masked, $columns);
        }
        if ($change->type->value !== 'deleted') {
            $properties['attributes'] = self::values($change->after, $fields, $masked, $columns);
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
     * Applies the current rules to the entity changes already in the log: in the `old` and
     * `attributes` of every entry, secrets and the fields the entity excludes are removed, the
     * fields it masks and the text or lists of secret-named fields (SECRET_NAME_PARTS; not a
     * recorded date) become `***`, and so do the secret-named keys inside recorded JSON,
     * matched by property and column name as `recordChange()` does. Entries written by 0.8.0
     * kept secrets of fields named differently from their column (`passwordHash`), and those
     * before 0.8.4 the values of other secret-named fields (`passwordResetToken`,
     * `accessToken`, `clientSecret`) and of secret-named keys inside JSON. Idempotent.
     *
     * Manual entries (`activity()->log()`, anything that is not an entity change) get the rule
     * `maskedProperties()` applies when they are written: those before 0.8.7 kept the secret-named
     * keys of their properties in clear.
     *
     * @param bool $dryRun Count the entries that would change, without writing.
     * @return array{changed: int, scanned: int}
     */
    public function scrub(bool $dryRun = false): array
    {
        $db = $this->db();
        $changed = 0;
        $scanned = 0;
        $last = 0;
        /** @var array<string, array{list<string>, list<string>, array<string, true>}> $lists */
        $lists = [];
        do {
            $rows = $db->select(['id', 'event', 'description', 'subject_type', 'properties'])->from(self::TABLE)
                ->where('id', '>', $last)->orderBy('id')->limit(self::SCRUB_BATCH)->fetchAll();
            $first = $last;
            $updates = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $last = self::int($row['id'] ?? null);
                ++$scanned;
                // The depth json_encode() allows when writing, so no entry is skipped as too deep.
                $properties = is_string($row['properties'] ?? null)
                    ? json_decode($row['properties'], true, 512, JSON_INVALID_UTF8_SUBSTITUTE)
                    : null;
                if (!is_array($properties)) {
                    continue;
                }
                $type = self::string($row['subject_type'] ?? null) ?? '';
                $event = self::string($row['event'] ?? null);
                if (!self::entityChange($type, $event, self::string($row['description'] ?? null))) {
                    $clean = self::maskedManual($properties, 1);
                } else {
                    [$exclude, $mask, $notText] = $lists[$type] ??= $this->entityLists($type);
                    $clean = [];
                    foreach ($properties as $key => $value) {
                        $clean[$key] = ($key === 'old' || $key === 'attributes') && is_array($value)
                            ? $this->scrubbed($type, $value, $exclude, $mask, $notText)
                            : self::maskedManual([$key => $value], 1)[$key];
                    }
                }
                if ($clean !== $properties) {
                    ++$changed;
                    $updates[$last] = $clean;
                }
            }
            if (!$dryRun && $updates !== []) {
                $db->transaction(static function () use ($db, $updates): void {
                    foreach ($updates as $id => $properties) {
                        $db->update(self::TABLE, ['properties' => json_encode($properties, self::JSON_FLAGS)], ['id' => $id])->run();
                    }
                });
            }
        } while (count($rows) === self::SCRUB_BATCH && $last > $first);
        return ['changed' => $changed, 'scanned' => $scanned];
    }

    /**
     * The properties of a manual entry with the value of every secret-named key masked, at any
     * depth, by the rule of JSON values (`maskedKeys()`): null, a number, a boolean and a date
     * (RFC 3339 text or a `\DateTimeInterface`) stay; text, an array, a list or an object under
     * such a key becomes `***`. Values are read as `json_encode()` writes them, so a
     * `JsonSerializable` holding a token is masked too (and a backed enum as its value), and
     * JSON text under any key gets the entity rule (`maskedJson()`: a request body with a
     * `password`). Nesting beyond MAX_NESTED_DEPTH is masked whole. Returns `$properties` itself
     * when nothing changes, so an entry with no secret is written exactly as before.
     *
     * @internal Called by `PendingActivity::log()`; entity changes are masked by `recordChange()`.
     * @param array<string, mixed> $properties
     * @return array<mixed>
     */
    public static function maskedProperties(array $properties): array
    {
        // The JSON of an array is an object or a list, which decodes to an array.
        /** @var array<mixed> $decoded */
        $decoded = json_decode(json_encode($properties, self::JSON_FLAGS), true, 512, JSON_THROW_ON_ERROR);
        $masked = self::maskedManual($decoded, 1);
        return $masked === $decoded ? $properties : $masked;
    }

    /**
     * Writes one entry and returns its id.
     *
     * @internal Use activity()->log() or the AuditObserver.
     * @param array<mixed> $properties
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
            'properties' => json_encode($properties, self::JSON_FLAGS),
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
     * @param array<string, string> $columns
     * @return array<string, mixed>
     */
    private static function values(array $values, array $fields, array $masked, array $columns): array
    {
        $kept = [];
        foreach ($fields as $field) {
            $value = $values[$field] ?? null;
            $kept[$field] = match (true) {
                self::listed($field, $columns, $masked), self::secretValue($field, $columns, $value) => self::MASK,
                $value === null, is_int($value), is_float($value), is_bool($value) => $value,
                default => self::maskedJson(EntityChange::normalize($value)),
            };
        }
        return $kept;
    }

    /**
     * Recorded values of one entry section under the current rules (for `scrub()`); the keys
     * stay as decoded, so an entry that needs no change compares equal.
     *
     * @param array<mixed> $values
     * @param list<string> $exclude
     * @param list<string> $mask
     * @param array<string, true> $notText Properties whose declared type holds no text or list.
     * @return array<mixed>
     */
    private function scrubbed(string $role, array $values, array $exclude, array $mask, array $notText): array
    {
        $columns = $this->columnsOf($role);
        $excluded = array_flip([...self::ALWAYS_EXCLUDED, ...$exclude]);
        $masked = array_flip($mask);
        $kept = [];
        foreach ($values as $key => $value) {
            $field = (string) $key;
            if (!self::hidden($field, $columns, $excluded)) {
                // recordChange() keeps a value of a secret-named field only when it is null, a
                // number, a boolean, a date or an enum. In the log a date and a backed enum are
                // text, so the declared type of the property decides; without one, a date
                // (RFC 3339, EntityChange::normalize()) still stays.
                $masks = self::listed($field, $columns, $masked)
                    || self::secretNumber($field, $columns, $value)
                    || (self::secretValue($field, $columns, $value)
                        && !isset($notText[$field]) && !self::recordedDate($value));
                $kept[$key] = $masks ? self::MASK : self::maskedJson($value);
            }
        }
        return $kept;
    }

    /**
     * Whether a field is never recorded: a secret by its normalized property or column name,
     * or excluded by either name.
     *
     * @param array<string, string> $columns
     * @param array<string, int> $excluded
     */
    private static function hidden(string $field, array $columns, array $excluded): bool
    {
        return self::listed($field, $columns, $excluded) || EntityFields::isSecretField($field, $columns);
    }

    /**
     * Whether a field with a secret name (property or column, see SECRET_NAME_PARTS) holds a
     * value that may be a credential: anything but null, a number, a boolean, a date or an
     * enum. Text, a list (a history of hashes) and any other object (a `Stringable` or
     * `JsonSerializable` token, whose text `EntityChange::normalize()` would record) are
     * masked. The mask already written (`***`) counts too, so scrubbing twice changes nothing.
     * A field named as a code (secretNumber()) masks a number as well.
     *
     * @param array<string, string> $columns
     */
    private static function secretValue(string $field, array $columns, mixed $value): bool
    {
        return self::secretNumber($field, $columns, $value) || (!self::recordedAsIs($value)
            && (EntityFields::isSecretName($field) || EntityFields::isSecretName(EntityFields::column($field, $columns))));
    }

    /**
     * Whether a field whose property or column is named as a code (`otpCode`, `pin`,
     * `verification_code`; `EntityFields::isSecretCodeName()`) holds a number, which is then
     * the code itself.
     *
     * @param array<string, string> $columns
     */
    private static function secretNumber(string $field, array $columns, mixed $value): bool
    {
        return (is_int($value) || is_float($value))
            && (self::isSecretCodeName($field) || self::isSecretCodeName(EntityFields::column($field, $columns)));
    }

    /**
     * EntityFields::isSecretCodeName(), new in the pushinbr/nimbus release after 0.8.21. With an
     * older core no number counts as a code (numbers are recorded as they are), as before; the
     * release that ships the method raises this package's floor and calls it directly.
     */
    private static function isSecretCodeName(string $name): bool
    {
        // @phpstan-ignore function.alreadyNarrowedType (true with the monorepo core, false with 0.8.21)
        return method_exists(EntityFields::class, 'isSecretCodeName') && EntityFields::isSecretCodeName($name);
    }

    /** Whether the value under a secret-named key of a JSON value stays: no text a credential can be. */
    private static function keptUnderSecretKey(string $key, mixed $value): bool
    {
        if (is_int($value) || is_float($value)) {
            return !self::isSecretCodeName($key);
        }
        return $value === null || is_bool($value) || self::recordedDate($value);
    }


    /**
     * A recorded value with the secret-named keys of its JSON masked: `$value` itself when it
     * is not JSON text of an object or a list, or when nothing in it changes, so an entry with
     * no such key keeps its exact text. Arrays and `JsonSerializable` values reach the log as
     * this text (`EntityChange::normalize()`).
     */
    private static function maskedJson(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        // A UTF-8 byte order mark or invalid UTF-8 would make json_decode() fail, and the
        // value would then be recorded in clear: read past both.
        $text = ltrim($value);
        if (str_starts_with($text, "\u{FEFF}")) {
            $text = ltrim(substr($text, 3));
        }
        if ($text === '' || ($text[0] !== '{' && $text[0] !== '[')) {
            return $value;
        }
        $decoded = json_decode($text, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (json_last_error() === JSON_ERROR_DEPTH) {
            return self::MASK;
        }
        if (!is_array($decoded)) {
            return $value;
        }
        $masked = self::maskedKeys($decoded, 1);
        return $masked === $decoded
            ? $value
            : json_encode($masked, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * `$values` with the value of every secret-named key masked, at any depth up to
     * MAX_NESTED_DEPTH, by the rule of top-level fields: null, a number, a boolean and a date
     * stay; text, an array or a list under such a key becomes `***`.
     *
     * @param array<mixed> $values
     * @return array<mixed>
     */
    private static function maskedKeys(array $values, int $depth): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && EntityFields::isSecretName($key) && !self::keptUnderSecretKey($key, $value)) {
                $values[$key] = self::MASK;
            } elseif (is_array($value)) {
                $values[$key] = $depth >= self::MAX_NESTED_DEPTH ? self::MASK : self::maskedKeys($value, $depth + 1);
            }
        }
        return $values;
    }

    /**
     * Decoded manual properties under the rule of `maskedProperties()`: `maskedKeys()` that
     * also keeps a `\DateTimeInterface` as `json_encode()` writes it under a secret-named key,
     * and masks the secret-named keys of JSON text under any other key. Idempotent: `***` is
     * masked again to itself.
     *
     * @param array<mixed> $values
     * @return array<mixed>
     */
    private static function maskedManual(array $values, int $depth): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && EntityFields::isSecretName($key)) {
                $keep = self::keptUnderSecretKey($key, $value) || self::encodedDate($value);
                $values[$key] = $keep ? $value : self::MASK;
            } elseif (is_array($value)) {
                $values[$key] = $depth >= self::MAX_NESTED_DEPTH ? self::MASK : self::maskedManual($value, $depth + 1);
            } elseif (is_string($value)) {
                $values[$key] = self::maskedJson($value);
            }
        }
        return $values;
    }

    /**
     * Whether a row of the log is an entity change as `recordChange()` writes it: event
     * `created`, `updated` or `deleted` and the description `<subject type> <event>`. Any other
     * row is a manual entry.
     */
    private static function entityChange(string $type, ?string $event, ?string $description): bool
    {
        return in_array($event, ['created', 'updated', 'deleted'], true) && $description === $type . ' ' . $event;
    }

    /** Whether a decoded value is a `\DateTimeInterface` as `json_encode()` writes it. */
    private static function encodedDate(mixed $value): bool
    {
        if (!is_array($value) || array_keys($value) !== ['date', 'timezone_type', 'timezone']
            || !is_string($value['date']) || !is_int($value['timezone_type']) || !is_string($value['timezone'])) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $value['date']);
        return $date !== false && $date->format('Y-m-d H:i:s.u') === $value['date'];
    }

    /** Whether a value of a secret-named field is recorded as it is: it holds no secret text. */
    private static function recordedAsIs(mixed $value): bool
    {
        return $value === null || is_int($value) || is_float($value) || is_bool($value)
            || $value instanceof \DateTimeInterface || $value instanceof \UnitEnum;
    }

    /** Whether a recorded value is a date as `EntityChange::normalize()` writes one. */
    private static function recordedDate(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339_EXTENDED, $value);
        return $date !== false && $date->format(\DateTimeInterface::RFC3339_EXTENDED) === $value;
    }

    /**
     * Whether `$names` holds the field's property name or its column name.
     *
     * @param array<string, string> $columns
     * @param array<string, int> $names
     */
    private static function listed(string $field, array $columns, array $names): bool
    {
        return isset($names[$field]) || isset($names[EntityFields::column($field, $columns)]);
    }

    /**
     * Column name by entity field of a role, from the Arcano schema (`#[Column(name:)]`);
     * empty without Arcano or for an unknown role, and the callers fall back to snake_case.
     *
     * @return array<string, string>
     */
    private function columnsOf(string $role): array
    {
        if ($this->arcano === null || $role === '') {
            return [];
        }
        if (isset($this->columns[$role])) {
            return $this->columns[$role];
        }
        try {
            $columns = EntityFields::columns($this->arcano->orm()->getSchema(), $role);
        } catch (\Throwable) {
            $columns = [];
        }
        return $this->columns[$role] = $columns;
    }

    /**
     * `auditExclude()` and `auditMask()` of the entity behind a subject type (an Arcano role or,
     * without Arcano, a class name), and the properties whose declared type holds no text or
     * list (`notTextProperties()`), for `scrub()`; empty when it is not an `Auditable` entity.
     *
     * @return array{list<string>, list<string>, array<string, true>}
     */
    private function entityLists(string $type): array
    {
        $class = null;
        if ($type !== '' && $this->arcano !== null) {
            try {
                $entity = $this->arcano->orm()->getSchema()->define($type, SchemaInterface::ENTITY);
                $class = is_string($entity) && class_exists($entity) ? $entity : null;
            } catch (\Throwable) {
                $class = null;
            }
        } elseif ($type !== '' && class_exists($type)) {
            $class = $type;
        }
        // Only an Auditable class is instantiated (without its constructor) to read its lists.
        if ($class === null || !AuditObserver::isAuditableClass($class)) {
            return [[], [], []];
        }
        try {
            $reflection = new \ReflectionClass($class);
            $entity = $reflection->newInstanceWithoutConstructor();
            return [
                self::names(method_exists($entity, 'auditExclude') ? $entity->auditExclude() : []),
                self::names(method_exists($entity, 'auditMask') ? $entity->auditMask() : []),
                self::notTextProperties($reflection),
            ];
        } catch (\Throwable) {
            return [[], [], []];
        }
    }

    /**
     * The properties of a class and its parents whose declared type only admits values that
     * `recordChange()` records as they are (`recordedAsIs()`: null, a number, a boolean, a date,
     * an enum), so `scrub()` must not mask them. Untyped and `mixed` properties, and any type
     * that admits text, a list or another object, are left out and are masked.
     *
     * @param \ReflectionClass<object> $class
     * @return array<string, true>
     */
    private static function notTextProperties(\ReflectionClass $class): array
    {
        $notText = [];
        for ($current = $class; $current !== false; $current = $current->getParentClass()) {
            foreach ($current->getProperties() as $property) {
                $type = $property->getType();
                if (!$property->isStatic() && $type !== null && !self::holdsText($type)) {
                    $notText[$property->getName()] ??= true;
                }
            }
        }
        return $notText;
    }

    /**
     * Whether a declared type admits a value that `recordChange()` masks: every member of a
     * union must be recorded as it is, and one such member is enough for an intersection.
     */
    private static function holdsText(\ReflectionType $type): bool
    {
        if ($type instanceof \ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if (self::holdsText($member)) {
                    return true;
                }
            }
            return false;
        }
        if ($type instanceof \ReflectionIntersectionType) {
            foreach ($type->getTypes() as $member) {
                if (!self::holdsText($member)) {
                    return false;
                }
            }
            return true;
        }
        if (!$type instanceof \ReflectionNamedType) {
            return true;
        }
        $name = $type->getName();
        if ($type->isBuiltin()) {
            return !in_array(strtolower($name), ['int', 'float', 'bool', 'false', 'true', 'null'], true);
        }
        return !is_a($name, \DateTimeInterface::class, true) && !is_a($name, \UnitEnum::class, true);
    }

    /** @return list<string> */
    private static function names(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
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
