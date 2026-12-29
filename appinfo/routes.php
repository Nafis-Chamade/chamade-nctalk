<?php

declare(strict_types=1);

/**
 * Routes for the {brand_id}_talk NC app.
 * All API routes are public (HMAC-verified at controller level).
 */

return [
    'routes' => [
        ['name' => 'settings#save', 'url' => '/settings', 'verb' => 'POST'],

        // Per-bot proof and withdrawal (N1).
        ['name' => 'botUser#show', 'url' => '/api/v1/bot/{uid}', 'verb' => 'GET'],
        ['name' => 'botUser#delete', 'url' => '/api/v1/bot/{uid}', 'verb' => 'DELETE'],

        // Admin session; POST uses Nextcloud CSRF protection.
        ['name' => 'authorize#show', 'url' => '/connect/authorize', 'verb' => 'GET'],
        ['name' => 'authorize#approve', 'url' => '/connect/authorize', 'verb' => 'POST'],
    ],
];
