<?php

return [
    // Platform mode exposes only /platform central administration. Operational
    // APIs stay closed until store-scoped authentication and resolution exist.
    'mode' => env('PLATFORM_MODE', 'legacy'),
    'inventory_audit_token' => env('INVENTORY_AUDIT_TOKEN'),
];
