<?php

namespace Flarum0x\Core;

use Flarum\Notification\NotificationSyncer;

/**
 * Reply delivery is additive. A newer read cursor must not retract an earlier
 * alert, and a retry must not revive alerts removed by moderation. The separate
 * Hidden/Deleted/Restored listeners still use core's delete/restore methods.
 */
final class ReplyNotificationSyncer extends NotificationSyncer
{
    protected function setDeleted(array $ids, bool $isDeleted): void
    {
    }
}
