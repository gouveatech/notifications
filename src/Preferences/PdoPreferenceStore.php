<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Preferences;

use GouveaTech\Notifications\Contract\ClockInterface;
use GouveaTech\Notifications\Clock\SystemClock;
use GouveaTech\Notifications\Contract\PreferenceStoreInterface;
use GouveaTech\Notifications\Locale;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\Persistence\Dialect;
use GouveaTech\Notifications\TenantRef;
use PDO;

/**
 * Preferences in SQLite, MySQL or PostgreSQL (tables from PdoNotificationSchema). Every query is keyed by tenant
 * and recipient and fully parameterized; one query reads all the rules that apply to a recipient.
 */
final class PdoPreferenceStore implements PreferenceStoreInterface
{
    private readonly Dialect $dialect;

    private readonly ClockInterface $clock;

    public function __construct(private readonly PDO $pdo, string $prefix = 'gtn_', ?ClockInterface $clock = null)
    {
        $this->dialect = Dialect::of($pdo, $prefix);
        $this->clock = $clock ?? new SystemClock();
    }

    public function forRecipient(?TenantRef $tenant, string $recipientId): RecipientPreferences
    {
        $recipientId = PreferenceKey::recipient($recipientId);
        $statement = Dialect::run($this->pdo, sprintf(
            'SELECT recipient_id, rule_key, enabled FROM %s WHERE tenant_key = :tenant AND recipient_id IN (:recipient, :defaults)',
            $this->dialect->table('preferences'),
        ), ['tenant' => TenantRef::key($tenant), 'recipient' => $recipientId, 'defaults' => '*']);
        $own = [];
        $defaults = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row) || !is_string($row['rule_key'] ?? null)) {
                continue;
            }
            $enabled = is_numeric($row['enabled'] ?? null) && (int) $row['enabled'] === 1;
            if ($row['recipient_id'] === '*' && $recipientId !== '*') {
                $defaults[$row['rule_key']] = $enabled;
            } else {
                $own[$row['rule_key']] = $enabled;
            }
        }
        $locale = Dialect::run($this->pdo, sprintf('SELECT locale FROM %s WHERE tenant_key = :tenant AND recipient_id = :recipient', $this->dialect->table('recipient_locales')),
            ['tenant' => TenantRef::key($tenant), 'recipient' => $recipientId])->fetchColumn();

        return new RecipientPreferences($own, $defaults, is_string($locale) ? $locale : null);
    }

    public function set(?TenantRef $tenant, string $recipientId, string $category, string $channel, bool $enabled): void
    {
        Dialect::run($this->pdo, $this->dialect->upsert($this->dialect->table('preferences'), ['tenant_key', 'recipient_id', 'rule_key', 'enabled', 'updated_at'],
            ['tenant_key', 'recipient_id', 'rule_key'], ['enabled', 'updated_at']), [
            'tenant_key' => TenantRef::key($tenant),
            'recipient_id' => PreferenceKey::recipient($recipientId),
            'rule_key' => PreferenceKey::rule($category, $channel),
            'enabled' => $enabled ? 1 : 0,
            'updated_at' => Notification::milliseconds($this->clock->now()),
        ]);
    }

    public function remove(?TenantRef $tenant, string $recipientId, string $category, string $channel): void
    {
        Dialect::run($this->pdo, sprintf('DELETE FROM %s WHERE tenant_key = :tenant AND recipient_id = :recipient AND rule_key = :rule', $this->dialect->table('preferences')), [
            'tenant' => TenantRef::key($tenant),
            'recipient' => PreferenceKey::recipient($recipientId),
            'rule' => PreferenceKey::rule($category, $channel),
        ]);
    }

    public function setLocale(?TenantRef $tenant, string $recipientId, ?string $locale): void
    {
        $recipientId = PreferenceKey::recipient($recipientId);
        if ($locale === null) {
            Dialect::run($this->pdo, sprintf('DELETE FROM %s WHERE tenant_key = :tenant AND recipient_id = :recipient', $this->dialect->table('recipient_locales')),
                ['tenant' => TenantRef::key($tenant), 'recipient' => $recipientId]);

            return;
        }
        Dialect::run($this->pdo, $this->dialect->upsert($this->dialect->table('recipient_locales'), ['tenant_key', 'recipient_id', 'locale'],
            ['tenant_key', 'recipient_id'], ['locale']), ['tenant_key' => TenantRef::key($tenant), 'recipient_id' => $recipientId, 'locale' => Locale::normalize($locale)]);
    }
}
