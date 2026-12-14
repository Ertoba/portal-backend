<?php

namespace App\Http\Resources\Common\System;

use App\Models\UserNotification;
use App\Support\Notification\VendorNotificationText;
use Illuminate\Http\Request;

class VendorNotificationResource extends NotificationResource
{
    public function toArray(Request $request): array
    {
        $row = parent::toArray($request);
        if ($this->resource instanceof UserNotification && is_array($row['data'] ?? null)) {
            $row['data'] = VendorNotificationText::localize($row['data'], app()->getLocale());
        }

        return $row;
    }
}
