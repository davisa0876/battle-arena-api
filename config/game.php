<?php

$frontendUrl = rtrim(trim(explode(',', (string) env('FRONTEND_URL', 'http://localhost:3000'))[0]), '/');

return [

    /*
    |--------------------------------------------------------------------------
    | Game Rules Version
    |--------------------------------------------------------------------------
    |
    | Bumped whenever the machine-readable rules exposed at GET /api/game/rules
    | change in a way clients should notice.
    |
    */

    'rules_version' => '4.2.0',

    /*
    |--------------------------------------------------------------------------
    | Trainer Progression (authoritative)
    |--------------------------------------------------------------------------
    |
    | Arithmetic curve:
    |   xp_to_next_level(level) = xp_increment_per_level * level
    |   total_xp_for_level(L)   = 50 * (L - 1) * L
    |
    | Trainer level is account progression. It is NOT creature evolution_stage
    | and NOT owned-creature level.
    |
    */

    'progression' => [
        'starting_level' => 1,
        'starting_xp' => 0,
        'xp_increment_per_level' => 100,
        'max_level' => 100,
        'formula' => 'xp_to_next = xp_increment_per_level * current_level; total_xp_for_level(L) = 50 * (L - 1) * L',
        'curve_sample_levels' => 20,
    ],

    /*
    |--------------------------------------------------------------------------
    | Creature Selection Entitlements
    |--------------------------------------------------------------------------
    |
    | Selection = acquiring a catalog creature into the personal collection.
    | Entitlements are keyed by the ORIGINAL evolution_stage at acquisition
    | (ledger), never by the creature's current stage after evolution.
    |
    | stage1Allowance = min(trainerLevel, allowance_cap)
    | stage2Allowance = max(0, trainerLevel - (unlock_level - allowance_at_unlock))
    |                 = max(0, trainerLevel - 9) with defaults below
    |
    */

    'selection' => [
        'stage_1' => [
            'unlock_level' => 1,
            'allowance_cap' => 10,
        ],
        'stage_2' => [
            'unlock_level' => 10,
            'allowance_at_unlock' => 1,
            'increment_per_level' => 1,
            'defined_through_level' => 20,
        ],
        'stage_3' => [
            'unlock_level' => null,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Battle Eligibility & Rewards
    |--------------------------------------------------------------------------
    */

    'battle' => [
        'pve_min_trainer_level' => 1,
        'pvp_min_trainer_level' => 6,
        /*
         * PvP "online" discovery (GET /api/pvp/online):
         * trainers appear online while authenticated in the app with PvP level unlocked.
         * Being on the PvP lobby screen is NOT required.
         */
        'pvp_online_presence' => [
            'while_authenticated' => true,
            'requires_pvp_min_level' => true,
            'requires_pvp_screen' => false,
        ],
        'rewards' => [
            'pve' => [
                'win' => 10,
                'loss' => 5,
            ],
            'pvp' => [
                'win' => 20,
                'loss' => 10,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | PvE Combat Rules (PROVISIONAL — versioned, snapshotted per match)
    |--------------------------------------------------------------------------
    |
    | Compatibility note: public Game Rules continue to expose `features.pve`
    | (not `features.pve_playable`) so existing clients keep working. Flip
    | features.pve to true only after the full playable flow is verified.
    |
    | Version group for imported move learnsets: scarlet-violet (Gen 9).
    |
    */

    'pve' => [
        'rules_version' => 'pve-0.2',
        'version_group' => 'scarlet-violet',
        /*
         | PokéAPI learn methods kept for battle/catalog loadouts.
         | Default is level-up only so TM/egg/tutor pools (Thunder Punch on Charmander, etc.)
         | do not flood every species. Empty array = allow all methods (legacy behaviour).
         */
        'learn_methods' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('PVE_LEARN_METHODS', 'level-up')),
        ))),
        // null / 0 = no loadout cap — equip every supported learnable move the creature has.
        'max_moves' => null,
        'stamina_max' => 100,
        'stab' => 1.5,
        'random_damage_min' => 1.0,
        'random_damage_max' => 1.0,
        'stamina_cost' => [
            'base' => 3,
            'per_ten_power' => 3,
            'min' => 10,
            'max' => 35,
        ],
        'defense' => [
            'endure' => ['stamina_cost' => 0, 'damage_multiplier' => 1.0],
            'block' => ['stamina_cost' => 10, 'damage_multiplier' => 0.5],
            'dodge' => ['stamina_cost' => 20, 'success_chance' => 0.6, 'damage_multiplier' => 1.0],
            'recover' => ['stamina_cost' => 0, 'stamina_restore' => 15, 'damage_multiplier' => 1.0],
            // Spend stamina to patch HP after taking the hit (no damage reduction).
            'heal' => ['stamina_cost' => 25, 'hp_restore' => 20, 'damage_multiplier' => 1.0],
        ],
        'basic_strike' => [
            'slug' => 'basic_strike',
            'name' => 'Basic Strike',
            'power' => 20,
            'accuracy' => 100,
            'pp_max' => 0,
            'stamina_cost' => 0,
            'damage_class' => 'physical',
            'type_slug' => 'normal',
            'priority' => 0,
        ],
        'effective_stats' => [
            // Simplified level formula without IVs/EVs/nature (PROVISIONAL).
            'formula' => 'hp = floor((2*base*level)/100) + level + 10; other = floor((2*base*level)/100) + 5',
        ],
        'difficulties' => ['easy', 'normal'],
        'default_difficulty' => 'normal',
        'opponent_creature_slugs' => [
            'bulbasaur', 'charmander', 'squirtle', 'pikachu', 'eevee',
            'oddish', 'growlithe', 'poliwag', 'machop', 'geodude',
            'gastly', 'magnemite', 'cubone', 'ponyta', 'abra',
            'caterpie', 'weedle', 'pidgey', 'rattata', 'spearow',
        ],
        'mvp_move_slugs' => [
            'tackle', 'scratch', 'pound', 'quick-attack', 'bite',
            'crunch', 'night-slash', 'snarl',
            'ember', 'flamethrower', 'vine-whip', 'razor-leaf', 'water-gun',
            'bubble', 'thunder-shock', 'thunderbolt', 'confusion', 'psybeam',
            'rock-throw', 'mud-slap', 'gust', 'peck', 'absorb',
        ],
        'max_concurrent_active' => 1,
    ],

    /*
    |--------------------------------------------------------------------------
    | Starter Creatures
    |--------------------------------------------------------------------------
    |
    | Stage-1 base forms only. Selecting a starter consumes the first stage-1
    | selection entitlement.
    |
    */

    'starters' => [
        'creature_slugs' => ['bulbasaur', 'charmander', 'squirtle', 'pikachu', 'eevee'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Feature Flags
    |--------------------------------------------------------------------------
    */

    'features' => [
        'auth' => true,
        'profiles' => true,
        'collection' => true,
        'starter_selection' => true,
        'creature_selection' => true,
        'pve' => true,
        // Master server-side PvP switch. Off unless GAME_FEATURE_PVP is explicitly true.
        'pvp' => filter_var(env('GAME_FEATURE_PVP', false), FILTER_VALIDATE_BOOLEAN),
        'evolution_execution' => false,
        'multiplayer' => false,
        'rankings' => false,
        'achievements' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Avatars
    |--------------------------------------------------------------------------
    */

    'avatar' => [
        'disk' => env('PROFILES_DISK', 'profiles_local'),
        // Product file size accepted by Laravel validation (KB). Independent of edge/WAF limits.
        'max_upload_kb' => (int) env('AVATAR_MAX_UPLOAD_KB', 2048),
        'max_dimension' => (int) env('AVATAR_MAX_DIMENSION', 1024),
        'min_dimension' => (int) env('AVATAR_MIN_DIMENSION', 32),
        'output_dimension' => (int) env('AVATAR_OUTPUT_DIMENSION', 512),
        /*
         | Optional edge / infrastructure request-body ceiling in KB (entire multipart request).
         | Null locally (Compose gateway allows ~10 MiB). Production CloudFront WAF
         | AWSManagedRulesCommonRuleSet SizeRestrictions_BODY is ~8 KB — set
         | AVATAR_MAX_REQUEST_BODY_KB=8 there so clients compress before upload.
         | This does NOT change WAF; it only publishes the limit to clients via /api/game/rules.
         */
        'max_request_body_kb' => env('AVATAR_MAX_REQUEST_BODY_KB') !== null && env('AVATAR_MAX_REQUEST_BODY_KB') !== ''
            ? (int) env('AVATAR_MAX_REQUEST_BODY_KB')
            : null,
        'allowed_extensions' => ['jpg', 'jpeg', 'png', 'webp'],
        'allowed_mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Frontend URLs used in emails
    |--------------------------------------------------------------------------
    */

    'frontend' => [
        'url' => $frontendUrl,
        'email_verified_url' => env('FRONTEND_EMAIL_VERIFIED_URL', $frontendUrl.'/verify-email'),
        'reset_password_url' => env('FRONTEND_PASSWORD_RESET_URL', $frontendUrl.'/reset-password'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limits (attempts per minute)
    |--------------------------------------------------------------------------
    */

    'rate_limits' => [
        'login' => 5,
        'register' => 10,
        'password_recovery' => 5,
        'email_verification' => 6,
    ],

];
