<?php

return [
    'period_closing_enabled' => filter_var(
        env('ACCOUNTING_PERIOD_CLOSING_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),
];
