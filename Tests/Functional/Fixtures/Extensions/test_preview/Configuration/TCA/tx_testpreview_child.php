<?php

declare(strict_types=1);

return [
    'ctrl' => [
        'title' => 'Preview child',
        'label' => 'title',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'versioningWS' => true,
        'enablecolumns' => [
            'disabled' => 'hidden',
        ],
        'security' => [
            'ignorePageTypeRestriction' => true,
        ],
    ],
    'columns' => [
        'hidden' => [
            'label' => 'Hidden',
            'config' => ['type' => 'check'],
        ],
        'title' => [
            'label' => 'Title',
            'config' => ['type' => 'input'],
        ],
        'parent_id' => [
            'label' => 'Parent',
            'config' => ['type' => 'passthrough'],
        ],
        'role' => [
            'label' => 'Role',
            'config' => ['type' => 'passthrough'],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'title, hidden'],
    ],
];
