<?php

declare(strict_types=1);

return [
    'frontend' => [
        'maikschneider/tca-api-test-preview/simulate-admin-panel-visibility' => [
            'target' => \MaikSchneider\TcaApiTestPreview\SimulateAdminPanelVisibility::class,
            'after' => [
                'typo3/cms-frontend/backend-user-authentication',
            ],
            'before' => [
                'maikschneider/tca-api/middleware',
            ],
        ],
    ],
];
