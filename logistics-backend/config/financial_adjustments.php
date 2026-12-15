<?php

return [
    // Stops new enrollment only. Existing enrolled obligations remain enforced.
    'enabled' => (bool) env('FINANCIAL_ADJUSTMENTS_ENABLED', false),
    'policy_version' => 1,
];
