<?php

return [
    // Enable only after QA and commercial approval. Existing orders are never enrolled.
    'enabled' => (bool) env('PURCHASE_FEES_ENABLED', false),
];
