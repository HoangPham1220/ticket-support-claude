<?php

declare(strict_types=1);

return [
    'data_dir' => '/var/www/html/ce249b/ticket-data',
    'api_key_file' => '/var/www/html/ticket-support-claude/.freshdesk_api_key',
    'default_site' => 'ce249b',
    'sites' => [
        'ce249b' => '/var/www/html/ce249b',
    ],
    'shift' => [
        // Tab `Bảng phân ca` của Google Sheet lịch trực, chia sẻ link công khai.
        'sheet_id' => '1VTF5fRFAYdkodu12GhJMGADffDkK05m20hmLd6N5ocY',
        'tab' => 'Bảng phân ca',
        // Slug KPI => tên hiển thị trong sheet phân ca.
        'agents' => [
            'steve' => 'Hoàng PH',
            'tony' => 'Hữu HH',
        ],
        'points' => [
            'evening' => 150,
            'weekend' => 300,
        ],
    ],
];
