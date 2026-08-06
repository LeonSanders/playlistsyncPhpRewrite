<?php

namespace App\Enums;

enum SyncDirection: string
{
    case SourceToTarget = 'SourceToTarget';
    case TargetToSource = 'TargetToSource';
    case Bidirectional = 'Bidirectional';

    public static function parse(?string $value): ?self
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match (strtolower($value)) {
            'sourcetotarget' => self::SourceToTarget,
            'targettosource' => self::TargetToSource,
            'bidirectional' => self::Bidirectional,
            default => null,
        };
    }
}
