<?php

namespace App\Enums;

/**
 * Result of a health check. Unknown means it could not run because something it depends on is down.
 */
enum HealthStatus: string
{
    case Ok = 'ok';
    case Warning = 'warning';
    case Critical = 'critical';
    case Unknown = 'unknown';
}
