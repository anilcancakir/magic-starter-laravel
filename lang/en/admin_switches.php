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

    'bulk' => [
        'turn_on' => [
            'label' => 'Turn on',
            'heading' => 'Turn on the selected switches',
            'description' => 'Turn on for every client: :switches. Any platform or build range and the reason '
                . 'they have are cleared.',
            'submit' => 'Turn on',
            'done' => ':count switch turned on|:count switches turned on',
            'unchanged' => 'Nothing to change',
            'unchanged_body' => 'Every selected switch is already on.',
        ],
        'turn_off' => [
            'label' => 'Turn off',
            'heading' => 'Turn off the selected switches',
            'description' => 'Turn off for every client: :switches. A platform or build range they have is dropped, '
                . 'and so is their reason.',
            'submit' => 'Turn off',
            'done' => ':count switch turned off|:count switches turned off',
            'unchanged' => 'Nothing to change',
            'unchanged_body' => 'Every selected switch is already off for everyone.',
        ],
        'refused' => ':switch: :reason None of the selected switches was changed.',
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
