<?php

return [
    'enabled' => env('FAN_MARKETING_ENABLED', true),

    'campaign_defaults' => [
        'is_enabled' => true,
        'squads_enabled' => true,
        'commission_percent' => 5.0,
        'commission_fixed_ugx' => null,
        'token_bonus_per_sale' => 250,
        'milestone_sales_target' => 5,
        'milestone_reward_type' => 'free_regular_ticket',
        'clearing_policy' => 'after_24h',
        'squad_perk_tokens' => 1500,
        'squad_min_size' => 3,
        'squad_organizer_perk_label' => null,
    ],

    'attribution' => [
        'window_days' => 7,
    ],

    'wallet' => [
        'currency' => env('APP_CURRENCY', 'UGX'),
        'clearing_hours' => 24,
        'min_payout_ugx' => 10000,
        'cash_to_tokens_bonus_percent' => 10,
        'channels' => [
            'bank_transfer',
            'paypal',
            'wise',
            'mobile_money',
            'mtn_momo',
            'airtel_money',
        ],
    ],

    'squads' => [
        'min_size' => 3,
        'max_size' => 10,
        'default_perk_tokens_per_member' => 1500,
        'full_checkin_bonus_tokens' => 500,
        'default_expires_hours' => 72,
        'nudge_cooldown_hours' => 6,
    ],
];
