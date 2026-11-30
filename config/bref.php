<?php

/*
| Overrides for bref/laravel-bridge (unlisted keys keep the package defaults).
*/

return [
    // The bridge's presigned-upload route is not used: avatars go through /api/me/avatar.
    'uploads' => [
        'route' => null,
    ],
];
