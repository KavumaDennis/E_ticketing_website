<?php

return [
    /*
    |---------------------------------------------------------------------------
    | Rewards & Reputation
    |---------------------------------------------------------------------------
    |
    | Master switch. When disabled, token application at checkout is skipped and
    | earning rules report zero; balances/ledger are never mutated.
    |
    */

    'enabled' => env('REWARDS_ENABLED', true),

    /*
    |---------------------------------------------------------------------------
    | Token Value
    |---------------------------------------------------------------------------
    |
    | 1 reward token is worth 1 unit of the base currency (UGX). Balances and
    | checkout discounts are always whole tokens.
    |
    */

    'token_value' => 1,

    /*
    |---------------------------------------------------------------------------
    | Checkout Redemption
    |---------------------------------------------------------------------------
    |
    | max_percent: hard cap on the share of total_base (post-promo, incl. service
    |               fee) that can be paid with tokens in a single checkout.
    | min_balance: minimum balance required before tokens can be applied.
    |
    */

    'redemption' => [
        'max_percent' => 20,
        'min_balance' => 100,
    ],

    /*
    |---------------------------------------------------------------------------
    | Earning Rules
    |---------------------------------------------------------------------------
    |
    | Only 'ticket_purchase' is wired automatically today (RewardService::
    | earnForPaidPurchase runs on the payment-confirmed transition). The flat
    | 'tokens' rules are available for future wiring via RewardService::earn.
    | 'reputation' points feed users.reputation_score through recordReputation.
    |
    */

    'earn' => [
        'ticket_purchase' => [
            'label' => 'Ticket purchase',
            'tokens_percent' => 5,   // % of base_total (post-promo ticket subtotal)
            'max_tokens' => 25000,   // safety ceiling per purchase
            'reputation' => 20,
        ],
        'experience_post' => [
            'label' => 'Shared an experience',
            'tokens' => 20,
            'reputation' => 2,
        ],
        'review' => [
            'label' => 'Wrote a review',
            'tokens' => 50,
            'reputation' => 5,
        ],
    ],

    /*
    |---------------------------------------------------------------------------
    | Rule Catalogue (seed defaults)
    |---------------------------------------------------------------------------
    |
    | These values populate reward_rules and are only a fallback when the table
    | has not been seeded. The database row is authoritative, so an
    | administrator can re-tune rewards without a deployment.
    |
    | condition_type is for reporting; the code references `key`.
    |
    */

    'rules' => [
        'attendance_first' => [
            'name' => 'First verified attendance',
            'category' => 'attendance',
            'tokens' => 500,
            'reputation' => 25,
            'condition_type' => 'attendance_count',
            'condition_params' => ['count' => 1],
            'is_repeatable' => false,
            'max_per_user' => 1,
            'sort_order' => 10,
        ],
        'attendance_repeat' => [
            'name' => 'Verified attendance',
            'category' => 'attendance',
            'tokens' => 200,
            'reputation' => 10,
            'condition_type' => 'attendance_count',
            'condition_params' => ['count' => 1],
            'is_repeatable' => true,
            'sort_order' => 20,
        ],
        'attendance_explorer' => [
            'name' => 'New event category explored',
            'category' => 'attendance',
            'tokens' => 300,
            'reputation' => 15,
            'condition_type' => 'attendance_new_category',
            'is_repeatable' => true,
            'max_per_user' => 12,
            'sort_order' => 30,
        ],
        'attendance_milestone_5' => [
            'name' => 'Five verified events',
            'category' => 'attendance',
            'tokens' => 1000,
            'reputation' => 50,
            'condition_type' => 'attendance_count',
            'condition_params' => ['count' => 5],
            'is_repeatable' => false,
            'max_per_user' => 1,
            'sort_order' => 40,
        ],
        'attendance_milestone_10' => [
            'name' => 'Ten verified events',
            'category' => 'attendance',
            'tokens' => 2000,
            'reputation' => 100,
            'condition_type' => 'attendance_count',
            'condition_params' => ['count' => 10],
            'is_repeatable' => false,
            'max_per_user' => 1,
            'sort_order' => 50,
        ],
        'community_join' => [
            'name' => 'Joined an event community',
            'category' => 'community',
            'tokens' => 50,
            'reputation' => 2,
            'condition_type' => 'community_join',
            'is_repeatable' => true,
            'sort_order' => 60,
        ],
        'community_contribution_10' => [
            'name' => 'Meaningful community participation',
            'category' => 'community',
            'tokens' => 150,
            'reputation' => 8,
            'condition_type' => 'community_messages',
            'condition_params' => ['count' => 10, 'distinct_days' => 2],
            'is_repeatable' => true,
            'sort_order' => 70,
        ],
        'community_contribution_50' => [
            'name' => 'Community contributor',
            'category' => 'community',
            'tokens' => 400,
            'reputation' => 20,
            'condition_type' => 'community_messages',
            'condition_params' => ['count' => 50, 'distinct_days' => 5],
            'is_repeatable' => true,
            'sort_order' => 80,
        ],
        'content_event' => [
            'name' => 'Published event-related content',
            'category' => 'content',
            'tokens' => 150,
            'reputation' => 8,
            'condition_type' => 'event_content',
            'is_repeatable' => true,
            'sort_order' => 90,
        ],
        'content_postcard' => [
            'name' => 'Shared a postcard',
            'category' => 'content',
            'tokens' => 20,
            'reputation' => 2,
            'condition_type' => 'postcard',
            'is_repeatable' => true,
            'daily_cap' => 2,
            'sort_order' => 100,
        ],
        'recommendation_share' => [
            'name' => 'Recommended an event',
            'category' => 'recommendation',
            'tokens' => 25,
            'reputation' => 2,
            'condition_type' => 'event_share',
            'is_repeatable' => true,
            'sort_order' => 110,
        ],
        'recommendation_converted' => [
            'name' => 'Recommendation converted to a ticket',
            'category' => 'recommendation',
            'tokens' => 500,
            'reputation' => 30,
            'condition_type' => 'recommendation_conversion',
            'is_repeatable' => true,
            'sort_order' => 120,
        ],
        'organizer_recognition' => [
            'name' => 'Organiser recognition',
            'category' => 'recognition',
            'tokens' => 100,
            'reputation' => 10,
            'condition_type' => 'organizer_award',
            'is_repeatable' => true,
            'sort_order' => 130,
        ],
        'wishlist_gift_fulfilled' => [
            'name' => 'Gifted a friend\'s wish list ticket',
            'category' => 'gifting',
            'tokens' => 300,
            'reputation' => 25,
            'condition_type' => 'wishlist_gift',
            'is_repeatable' => true,
            'daily_cap' => 5,
            'sort_order' => 140,
        ],
        'promoter_ticket_sale' => [
            'name' => 'Fan promotion drove a ticket sale',
            'category' => 'marketing',
            'tokens' => 250,
            'reputation' => 20,
            'condition_type' => 'promoter_sale',
            'is_repeatable' => true,
            'sort_order' => 150,
        ],
        'squad_drop_unlocked' => [
            'name' => 'Squad Ticket Drop unlocked',
            'category' => 'marketing',
            'tokens' => 1500,
            'reputation' => 35,
            'condition_type' => 'squad_drop',
            'is_repeatable' => true,
            'sort_order' => 160,
        ],
        'hype_challenge_winner' => [
            'name' => 'Won an Event Hype Challenge',
            'category' => 'marketing',
            'tokens' => 2000,
            'reputation' => 50,
            'condition_type' => 'hype_challenge',
            'is_repeatable' => true,
            'sort_order' => 170,
        ],
    ],

    /*
    |---------------------------------------------------------------------------
    | Achievement Catalogue (seed defaults)
    |---------------------------------------------------------------------------
    */

    'achievements' => [
        ['key' => 'first_experience', 'name' => 'First Experience', 'description' => 'Your first verified event check-in.', 'category' => 'attendance', 'criteria_type' => 'attendance_count', 'criteria_params' => ['count' => 1], 'artwork' => 'badge-first', 'reputation_points' => 10, 'tokens' => 100, 'sort_order' => 10],
        ['key' => 'event_regular', 'name' => 'Event Regular', 'description' => 'Checked in at five events.', 'category' => 'attendance', 'criteria_type' => 'attendance_count', 'criteria_params' => ['count' => 5], 'artwork' => 'badge-regular', 'reputation_points' => 40, 'tokens' => 400, 'sort_order' => 20],
        ['key' => 'festival_explorer', 'name' => 'Festival Explorer', 'description' => 'Checked in at ten events.', 'category' => 'attendance', 'criteria_type' => 'attendance_count', 'criteria_params' => ['count' => 10], 'artwork' => 'badge-explorer', 'reputation_points' => 80, 'tokens' => 800, 'sort_order' => 30],
        ['key' => 'concert_enthusiast', 'name' => 'Concert Enthusiast', 'description' => 'Attended three concerts.', 'category' => 'attendance', 'criteria_type' => 'attendance_in_category', 'criteria_params' => ['category' => 'concert', 'count' => 3], 'artwork' => 'badge-concert', 'reputation_points' => 60, 'tokens' => 500, 'sort_order' => 40],
        ['key' => 'scene_explorer', 'name' => 'Scene Explorer', 'description' => 'Attended five different event categories.', 'category' => 'attendance', 'criteria_type' => 'attendance_categories', 'criteria_params' => ['count' => 5], 'artwork' => 'badge-scene', 'reputation_points' => 60, 'tokens' => 500, 'sort_order' => 50],
        ['key' => 'community_connector', 'name' => 'Community Connector', 'description' => 'Joined three event communities.', 'category' => 'community', 'criteria_type' => 'community_count', 'criteria_params' => ['count' => 3], 'artwork' => 'badge-connector', 'reputation_points' => 20, 'tokens' => 150, 'sort_order' => 60],
        ['key' => 'active_participant', 'name' => 'Active Participant', 'description' => 'Sent 100 community messages across five days.', 'category' => 'community', 'criteria_type' => 'community_messages', 'criteria_params' => ['count' => 100, 'distinct_days' => 5], 'artwork' => 'badge-participant', 'reputation_points' => 50, 'tokens' => 300, 'sort_order' => 70],
        ['key' => 'trusted_contributor', 'name' => 'Trusted Contributor', 'description' => 'Received 50 reactions from the community.', 'category' => 'community', 'criteria_type' => 'reactions_received', 'criteria_params' => ['count' => 50], 'artwork' => 'badge-trusted', 'reputation_points' => 80, 'tokens' => 500, 'sort_order' => 80],
        ['key' => 'trendsetter', 'name' => 'Trendsetter', 'description' => 'Published five event Trends.', 'category' => 'content', 'criteria_type' => 'event_trends', 'criteria_params' => ['count' => 5], 'artwork' => 'badge-trendsetter', 'reputation_points' => 40, 'tokens' => 300, 'sort_order' => 90],
        ['key' => 'creative_voice', 'name' => 'Creative Voice', 'description' => 'Shared ten postcards.', 'category' => 'content', 'criteria_type' => 'postcards', 'criteria_params' => ['count' => 10], 'artwork' => 'badge-creative', 'reputation_points' => 40, 'tokens' => 300, 'sort_order' => 100],
        ['key' => 'event_storyteller', 'name' => 'Event Storyteller', 'description' => 'Published three Trends tied to events.', 'category' => 'content', 'criteria_type' => 'event_trends', 'criteria_params' => ['count' => 3], 'artwork' => 'badge-storyteller', 'reputation_points' => 30, 'tokens' => 200, 'sort_order' => 110],
        ['key' => 'event_ambassador', 'name' => 'Event Ambassador', 'description' => 'Recommended an event that a friend attended.', 'category' => 'recognition', 'criteria_type' => 'recommendation_conversions', 'criteria_params' => ['count' => 1], 'artwork' => 'badge-ambassador', 'reputation_points' => 50, 'tokens' => 300, 'sort_order' => 120],
        ['key' => 'loyal_supporter', 'name' => 'Loyal Supporter', 'description' => 'Recognised three times by organisers.', 'category' => 'recognition', 'criteria_type' => 'organizer_awards', 'criteria_params' => ['count' => 3], 'artwork' => 'badge-loyal', 'reputation_points' => 60, 'tokens' => 400, 'sort_order' => 130],
        ['key' => 'organizers_choice', 'name' => "Organizer's Choice", 'description' => 'Hand-picked by an event organiser.', 'category' => 'recognition', 'criteria_type' => 'organizer_awards', 'criteria_params' => ['count' => 1], 'artwork' => 'badge-choice', 'reputation_points' => 40, 'tokens' => 250, 'sort_order' => 140],
        ['key' => 'generous_friend', 'name' => 'Generous Friend', 'description' => 'Surprised a friend by gifting a ticket from their wish list.', 'category' => 'gifting', 'criteria_type' => 'wishlist_gifts_sent', 'criteria_params' => ['count' => 1], 'artwork' => 'badge-gift', 'reputation_points' => 30, 'tokens' => 200, 'sort_order' => 150],
    ],

    /*
    |---------------------------------------------------------------------------
    | Leaderboard Windows
    |---------------------------------------------------------------------------
    |
    | period key => days back (null = all time). The app reads this map, so an
    | administrator can add a window without a mobile release.
    |
    */

    'leaderboards' => [
        'periods' => [
            '7d' => 7,
            '30d' => 30,
            'all' => null,
        ],
        'default_period' => 'all',
    ],

    /*
    |---------------------------------------------------------------------------
    | Reputation Ladder (seed defaults)
    |---------------------------------------------------------------------------
    */

    'levels' => [
        ['key' => 'newcomer', 'name' => 'Newcomer', 'min_score' => 0, 'color' => '#CBD5E1', 'icon' => 'sparkles', 'sort_order' => 10],
        ['key' => 'explorer', 'name' => 'Explorer', 'min_score' => 100, 'color' => '#10B981', 'icon' => 'compass', 'sort_order' => 20],
        ['key' => 'regular', 'name' => 'Regular', 'min_score' => 300, 'color' => '#05df72', 'icon' => 'repeat', 'sort_order' => 30],
        ['key' => 'insider', 'name' => 'Insider', 'min_score' => 700, 'color' => '#FF8904', 'icon' => 'key', 'sort_order' => 40],
        ['key' => 'trendsetter', 'name' => 'Trendsetter', 'min_score' => 1500, 'color' => '#EC4899', 'icon' => 'flame', 'sort_order' => 50],
        ['key' => 'icon', 'name' => 'Icon', 'min_score' => 3000, 'color' => '#F97316', 'icon' => 'trophy', 'sort_order' => 60],
    ],
];
