<?php

namespace App\Enums;

/**
 * Where a doctor's request to join the platform stands.
 */
enum ApplicationStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
