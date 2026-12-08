<?php

declare(strict_types=1);

return [
    'ctrl' => [
        'title' => 'Select values item',
        'label' => 'title',
        'type'  => 'item_type',
        'security' => ['ignorePageTypeRestriction' => true],
    ],
    'columns' => [
        'item_type' => [
            'label'  => 'Type',
            'config' => [
                'type'       => 'select',
                'renderType' => 'selectSingle',
                'items'      => [
                    ['label' => 'A', 'value' => 'a'],
                    ['label' => 'B', 'value' => 'b'],
                ],
            ],
        ],
        'title' => [
            'label'  => 'Title',
            'config' => ['type' => 'input'],
        ],
        'mode' => [
            'label'  => 'Mode',
            'config' => [
                'type'       => 'select',
                'renderType' => 'selectSingle',
                'items'      => [
                    ['label' => 'None', 'value' => ''],
                    ['label' => 'One', 'value' => 'one'],
                    ['label' => 'Two', 'value' => 'two'],
                ],
            ],
        ],
        'level' => [
            'label'  => 'Level',
            'config' => [
                'type'       => 'select',
                'renderType' => 'selectSingle',
                'items'      => [
                    ['label' => 'Low', 'value' => 1],
                    ['label' => 'High', 'value' => 2],
                ],
                'default'    => 1,
            ],
        ],
        'flags' => [
            'label'  => 'Flags',
            'config' => [
                'type'       => 'select',
                'renderType' => 'selectCheckBox',
                'items'      => [
                    ['label' => 'X', 'value' => 'x'],
                    ['label' => 'Y', 'value' => 'y'],
                    ['label' => 'Z', 'value' => 'z'],
                ],
                'maxitems'   => 3,
            ],
        ],
        'color' => [
            'label'  => 'Color',
            'config' => [
                'type'          => 'select',
                'renderType'    => 'selectSingle',
                'foreign_table' => 'tx_myext_domain_model_color',
                'items'         => [['label' => '- none -', 'value' => 0]],
                'default'       => 0,
            ],
        ],
        'colors' => [
            'label'  => 'Colors',
            'config' => [
                'type'          => 'select',
                'renderType'    => 'selectMultipleSideBySide',
                'foreign_table' => 'tx_myext_domain_model_color',
                'maxitems'      => 10,
            ],
        ],
        'parent_item' => [
            'label'  => 'Parent item',
            'config' => [
                'type'          => 'select',
                'renderType'    => 'selectSingle',
                'foreign_table' => 'tx_testselectvalues_item',
                'items'         => [['label' => '- none -', 'value' => 0]],
                'default'       => 0,
            ],
        ],
        'dynamic' => [
            'label'  => 'Dynamic',
            'config' => [
                'type'          => 'select',
                'renderType'    => 'selectSingle',
                'items'         => [['label' => 'Static', 'value' => 'static']],
                'itemsProcFunc' => 'MaikSchneider\\TcaApiTestSelectValues\\ItemsProvider->addItems',
            ],
        ],
    ],
    'types' => [
        'a' => ['showitem' => 'item_type, title, mode, level, flags, color, colors, parent_item, dynamic'],
        'b' => [
            'showitem'         => 'item_type, title, mode, level, flags, color, colors, parent_item, dynamic',
            'columnsOverrides' => [
                'mode' => [
                    'config' => [
                        'items' => [
                            ['label' => 'None', 'value' => ''],
                            ['label' => 'One', 'value' => 'one'],
                            ['label' => 'Two', 'value' => 'two'],
                            ['label' => 'Three', 'value' => 'three'],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
