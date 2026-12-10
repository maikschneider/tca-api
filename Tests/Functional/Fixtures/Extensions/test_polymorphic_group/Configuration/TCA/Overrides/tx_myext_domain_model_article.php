<?php

declare(strict_types=1);

defined('TYPO3') or die();

$GLOBALS['TCA']['tx_myext_domain_model_article']['columns']['related_items']['config']['allowed']
    = 'tx_myext_domain_model_article,tx_myext_domain_model_color,tx_myext_domain_model_note';
