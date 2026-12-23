<?php

return [

    /*
     * Remote switches: staff turn off a capability the host registered in code, for everyone or
     * for chosen platforms and builds. `orphaned` means the host no longer registers the key.
     */
    'navigation_label' => 'Remote switches',
    'model_label' => 'remote switch',
    'plural_model_label' => 'remote switches',

    'platforms' => [
        'ios' => 'iOS',
        'android' => 'Android',
        'web' => 'Web',
    ],

    'states' => [
        'on' => 'On',
        'off' => 'Off for everyone',
        'off_for_platforms' => 'Off for chosen platforms',
        'orphaned' => 'Orphaned',
    ],

    'columns' => [
        'key' => 'Key',
        'label' => 'Switch',
        'status' => 'Status',
        'platforms' => 'Platforms',
        'builds' => 'Builds',
        'updated_at' => 'Updated',
    ],

    'builds' => [
        'between' => 'builds :min to :max',
        'from' => 'builds from :min',
        'until' => 'builds up to :max',
    ],

    'fields' => [
        'key' => 'Switch',
        'state' => 'State',
        'platforms' => 'Platforms',
        'min_build' => 'First build',
        'max_build' => 'Last build',
        'builds_help' => 'Included. Leave both empty for every build.',
        'platforms_help' => 'Decided by headers the app sends. Use it to roll out a fix, never to keep someone out: '
            . 'a caller can send any header.',
        'reason' => 'Reason shown to the person (:locale)',
    ],

    'actions' => [
        'create' => 'Turn a switch off',
    ],

    'history' => [
        'title' => 'History',
        'created_at' => 'When',
        'actor' => 'Who',
        'old_state' => 'Before',
        'new_state' => 'After',
    ],

    'refusals' => [
        'unknown_key' => 'No switch is registered as [:key], so changing it would have no effect.',
        'changed_since_loaded' => 'Someone changed this switch after you opened it. '
            . 'Reload the page and check their change before you save yours.',
    ],

];
