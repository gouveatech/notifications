<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Preferences;

use GouveaTech\Notifications\Contract\PreferenceStoreInterface;
use GouveaTech\Notifications\Locale;
use GouveaTech\Notifications\TenantRef;

/**
 * Preferences kept in this PHP process only: for tests, demos and applications that load preferences from their
 * own storage at boot. Nothing survives the process and nothing is shared between processes.
 */
final class InMemoryPreferenceStore implements PreferenceStoreInterface
{
    /** @var array<string, array<string, array<string, bool>>> tenant key => recipient => rule => enabled */
    private array $rules = [];

    /** @var array<string, array<string, string>> */
    private array $locales = [];

    public function forRecipient(?TenantRef $tenant, string $recipientId): RecipientPreferences
    {
        $key = TenantRef::key($tenant);
        $recipientId = PreferenceKey::recipient($recipientId);

        return new RecipientPreferences($this->rules[$key][$recipientId] ?? [], $this->rules[$key]['*'] ?? [], $this->locales[$key][$recipientId] ?? null);
    }

    public function set(?TenantRef $tenant, string $recipientId, string $category, string $channel, bool $enabled): void
    {
        $this->rules[TenantRef::key($tenant)][PreferenceKey::recipient($recipientId)][PreferenceKey::rule($category, $channel)] = $enabled;
    }

    public function remove(?TenantRef $tenant, string $recipientId, string $category, string $channel): void
    {
        unset($this->rules[TenantRef::key($tenant)][PreferenceKey::recipient($recipientId)][PreferenceKey::rule($category, $channel)]);
    }

    public function setLocale(?TenantRef $tenant, string $recipientId, ?string $locale): void
    {
        $recipientId = PreferenceKey::recipient($recipientId);
        if ($locale === null) {
            unset($this->locales[TenantRef::key($tenant)][$recipientId]);

            return;
        }
        $this->locales[TenantRef::key($tenant)][$recipientId] = Locale::normalize($locale);
    }
}
