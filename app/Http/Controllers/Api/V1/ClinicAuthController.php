<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Portal;

/**
 * The clinic dashboard, run by the doctor.
 */
class ClinicAuthController extends PortalAuthController
{
    protected function portal(): Portal
    {
        return Portal::Clinic;
    }
}
