<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Inbox;

use GouveaTech\Notifications\Clock\SystemClock;
use GouveaTech\Notifications\Contract\ClockInterface;
use GouveaTech\Notifications\Contract\InAppStoreInterface;
use GouveaTech\Notifications\Contract\TenantGuardInterface;
use GouveaTech\Notifications\Exception\InboxAccessDeniedException;
use GouveaTech\Notifications\Observer\NotificationArchived;
use GouveaTech\Notifications\Observer\NotificationRead;
use GouveaTech\Notifications\Observer\ObserverDispatcher;

/**
 * The in-app inbox as the application's controllers use it. Every call names the authenticated actor; the inbox
 * defaults to the actor's own and any other inbox needs the access policy's permission (OwnerOnlyPolicy refuses
 * all others). The tenant guard, when given, also checks the inbox tenant against the current tenant scope.
 * Denials throw InboxAccessDeniedException; an id outside the inbox behaves as missing (null or false), so the
 * answer never reveals whether another recipient's notification exists.
 */
final class Inbox
{
    private readonly InboxAccessPolicyInterface $policy;

    private readonly ObserverDispatcher $observers;

    private readonly ClockInterface $clock;

    public function __construct(
        private readonly InAppStoreInterface $store,
        ?InboxAccessPolicyInterface $policy = null,
        ?ObserverDispatcher $observers = null,
        ?ClockInterface $clock = null,
        private readonly ?TenantGuardInterface $tenantGuard = null,
    ) {
        $this->policy = $policy ?? new OwnerOnlyPolicy();
        $this->observers = $observers ?? new ObserverDispatcher();
        $this->clock = $clock ?? new SystemClock();
    }

    public function page(InboxActor $actor, InboxQuery $query = new InboxQuery(), ?InboxOwner $owner = null): InboxPage
    {
        return $this->store->page($this->authorize($actor, $owner, InboxAction::READ), $query, $this->clock->now());
    }

    public function find(InboxActor $actor, string $id, ?InboxOwner $owner = null): ?InAppNotification
    {
        return $this->store->find($this->authorize($actor, $owner, InboxAction::READ), $id, $this->clock->now());
    }

    public function unreadCount(InboxActor $actor, ?InboxOwner $owner = null): int
    {
        return $this->store->unreadCount($this->authorize($actor, $owner, InboxAction::READ), $this->clock->now());
    }

    public function markRead(InboxActor $actor, string $id, ?InboxOwner $owner = null): bool
    {
        $owner = $this->authorize($actor, $owner, InboxAction::MODIFY);
        $now = $this->clock->now();
        $item = $this->store->find($owner, $id, $now);
        if ($item === null || !$this->store->markRead($owner, $id, $now)) {
            return false;
        }
        $this->observers->dispatch(new NotificationRead($item->notificationId, $item->type, $now, $owner, $item->id, $actor->subjectId));

        return true;
    }

    /** Marks every unread notification as read in one statement; returns how many changed. No per-item events. */
    public function markAllRead(InboxActor $actor, ?InboxOwner $owner = null): int
    {
        return $this->store->markAllRead($this->authorize($actor, $owner, InboxAction::MODIFY), $this->clock->now());
    }

    public function archive(InboxActor $actor, string $id, ?InboxOwner $owner = null): bool
    {
        $owner = $this->authorize($actor, $owner, InboxAction::MODIFY);
        $now = $this->clock->now();
        $item = $this->store->find($owner, $id, $now);
        if ($item === null || !$this->store->archive($owner, $id, $now)) {
            return false;
        }
        $this->observers->dispatch(new NotificationArchived($item->notificationId, $item->type, $now, $owner, $item->id, $actor->subjectId));

        return true;
    }

    public function unarchive(InboxActor $actor, string $id, ?InboxOwner $owner = null): bool
    {
        return $this->store->unarchive($this->authorize($actor, $owner, InboxAction::MODIFY), $id, $this->clock->now());
    }

    public function delete(InboxActor $actor, string $id, ?InboxOwner $owner = null): bool
    {
        return $this->store->delete($this->authorize($actor, $owner, InboxAction::DELETE), $id);
    }

    private function authorize(InboxActor $actor, ?InboxOwner $owner, InboxAction $action): InboxOwner
    {
        $owner ??= $actor->ownInbox();
        $this->tenantGuard?->assertTenant($owner->tenant);
        if (!$this->policy->allows($actor, $owner, $action)) {
            throw new InboxAccessDeniedException('The actor may not ' . $action->value . ' this inbox.');
        }

        return $owner;
    }
}
