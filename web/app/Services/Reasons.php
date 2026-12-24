<?php

namespace App\Services;

use App\Models\Transfer;

/** Turns a reason code into words: what happened, then what to do. */
final class Reasons
{
    /** @return array{title: string, action: string} */
    public static function explain(Transfer $transfer, ?string $code): array
    {
        if ($code === null || $code === '') {
            return ['title' => '', 'action' => ''];
        }
        [$side, $name] = preg_match('/^(source|dest)_(.+)$/', $code, $m) === 1 ? [$m[1], $m[2]] : ['', $code];
        $profile = $side === '' ? '' : ($side === 'source' ? $transfer->source_profile : $transfer->dest_profile);
        $title = __("reasons.$name.title");
        if (! is_string($title) || $title === "reasons.$name.title") {
            return ['title' => __('reasons.unknown.title'), 'action' => __('reasons.unknown.action', ['code' => $code])];
        }
        $action = __("reasons.$name.action_$profile");
        if ($profile === '' || $action === "reasons.$name.action_$profile") {
            $action = __("reasons.$name.action");
        }

        return ['title' => ($side === '' ? '' : __("reasons.$side")).$title, 'action' => (string) $action];
    }

    /** The side whose password has to be typed again, if that is the remedy. */
    public static function passwordSide(?string $code): ?string
    {
        return preg_match('/^(source|dest)_(auth|app_password_required|not_an_app_password|password_\w+|box_password_rules|account_blocked)$/', (string) $code, $m) === 1 ? $m[1] : null;
    }
}
