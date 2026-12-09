<?php

declare(strict_types=1);

return [
    'ctrl' => [
        'title' => 'Preview item',
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'languageField' => 'sys_language_uid',
        'transOrigPointerField' => 'l10n_parent',
        'versioningWS' => true,
        'type' => 'item_type',
        'enablecolumns' => [
            'disabled' => 'hidden',
            'starttime' => 'starttime',
            'endtime' => 'endtime',
            'fe_group' => 'fe_group',
        ],
        'security' => [
            'ignorePageTypeRestriction' => true,
        ],
    ],
    'columns' => [
        'sys_language_uid' => [
            'label' => 'Language',
            'config' => ['type' => 'language'],
        ],
        'l10n_parent' => [
            'label' => 'Translation parent',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [['label' => '', 'value' => 0]],
                'foreign_table' => 'tx_testpreview_item',
                'default' => 0,
            ],
        ],
        'hidden' => [
            'label' => 'Hidden',
            'config' => ['type' => 'check'],
        ],
        'starttime' => [
            'label' => 'Start',
            'config' => ['type' => 'datetime', 'default' => 0],
        ],
        'endtime' => [
            'label' => 'Stop',
            'config' => ['type' => 'datetime', 'default' => 0],
        ],
        'fe_group' => [
            'label' => 'Frontend groups',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectMultipleSideBySide',
                'foreign_table' => 'fe_groups',
                'size' => 5,
            ],
        ],
        'title' => [
            'label' => 'Title',
            'config' => ['type' => 'input'],
        ],
        'item_type' => [
            'label' => 'Type',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => 'Default', 'value' => '0'],
                    ['label' => 'Special', 'value' => 'special'],
                ],
            ],
        ],
        'tags' => [
            'label' => 'Tags',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectMultipleSideBySide',
                'foreign_table' => 'tx_testpreview_tag',
                'MM' => 'tx_testpreview_item_tag_mm',
                'multiple' => true,
            ],
        ],
        'children' => [
            'label' => 'Children',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_testpreview_child',
                'foreign_field' => 'parent_id',
                'foreign_sortby' => 'sorting',
            ],
        ],
        'children_ctrl' => [
            'label' => 'Children in ctrl.sortby order',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_testpreview_child',
                'foreign_field' => 'parent_id',
            ],
        ],
        'children_title' => [
            'label' => 'Children by title',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_testpreview_child',
                'foreign_field' => 'parent_id',
                'foreign_default_sortby' => 'title DESC',
            ],
        ],
        'children_qualified' => [
            'label' => 'Children by qualified sorting',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_testpreview_child',
                'foreign_field' => 'parent_id',
                'foreign_default_sortby' => 'tx_testpreview_child.sorting DESC',
            ],
        ],
        'children_priority' => [
            'label' => 'Children by nullable priority',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_testpreview_child',
                'foreign_field' => 'parent_id',
                'foreign_default_sortby' => 'priority',
            ],
        ],
        'featured' => [
            'label' => 'Featured children',
            'config' => [
                'type' => 'inline',
                'foreign_table' => 'tx_testpreview_child',
                'foreign_field' => 'parent_id',
                'foreign_match_fields' => ['role' => 'featured'],
                'foreign_sortby' => 'sorting',
            ],
        ],
        'main_tag' => [
            'label' => 'Main tag',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [['label' => '', 'value' => 0]],
                'foreign_table' => 'tx_testpreview_tag',
                'default' => 0,
            ],
        ],
    ],
    'types' => [
        '0' => ['showitem' => 'item_type, title, tags, main_tag, children, featured, hidden, starttime, endtime, fe_group'],
        'special' => ['showitem' => 'item_type, title, hidden'],
    ],
];
