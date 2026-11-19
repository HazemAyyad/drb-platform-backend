<?php

return [
    // Phase 1 prepares the switch. Platform HTTP traffic stays closed until
    // central identity and tenant resolution are implemented in later phases.
    'mode' => env('PLATFORM_MODE', 'legacy'),
    'inventory_audit_token' => env('INVENTORY_AUDIT_TOKEN'),
];
