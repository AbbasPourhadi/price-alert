<?php

return [
    'batch_size' => max(1, (int) env('ALERT_BATCH_SIZE', 1000)),
];
