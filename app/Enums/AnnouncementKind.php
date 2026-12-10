<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * `notice` = a normal announcement; `welcome` = the one "Jaunajiem kaimiņiem" page of a house (INFO-002),
 * always pinned, house-wide and never expiring (partial UNIQUE index + CHECK).
 */
enum AnnouncementKind: string
{
    case Notice = 'notice';
    case Welcome = 'welcome';
}
