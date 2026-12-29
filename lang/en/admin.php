<?php

return [

    /*
     * The sidebar's groups, in AdminNavigationGroup case order. The plugin's
     * `navigationGroup()` puts every package resource under one name instead.
     */
    'navigation_groups' => [
        'customers' => 'Customers',
        'support' => 'Support',
        'billing' => 'Billing',
        'ai' => 'AI',
        'communication' => 'Communication',
        'operations' => 'Operations',
    ],

    // The code view a payload, a prompt or a trace is shown in.
    'code' => [
        'json' => 'JSON',
        'text' => 'Text',
        'lines' => ':count line|:count lines',
        'copy' => 'Copy',
        'copied' => 'Copied',
    ],

    'two_factor' => [
        // Shown where Filament's profile page lists second factors.
        'managed_in_app' => 'Two-factor authentication is turned on and off in the app. The panel asks for a code at sign in when it is on.',
        'label' => 'Authenticator app',
        'below_content' => 'Sign in asks for a code from your authenticator app, here and in the app.',
        'enabled' => 'On',
        'disabled' => 'Off',
        'set_up' => 'Set up',
        'set_up_again' => 'Set up again',
        'set_up_heading' => 'Set up two-factor authentication',
        'set_up_description' => 'Confirm it is you to continue.',
        'replace_description' => 'Your current authenticator and recovery codes stop working as soon as you continue.',
        'replace_required_description' => 'Your current authenticator and recovery codes stop working as soon as you continue, and you set the new one up on the next page.',
        'password' => 'Current password',
        'current_code' => 'Code from your authenticator app',
        'continue' => 'Continue',
        'confirm_heading' => 'Scan and confirm',
        'scan' => 'Scan this with your authenticator app, then enter the code it shows.',
        'qr_alt' => 'QR code for your authenticator app',
        'key' => 'Or enter this key by hand:',
        'code' => 'Code',
        'confirm' => 'Confirm',
        'turned_on' => 'Two-factor authentication is on.',
        'view_codes' => 'Show recovery codes',
        'view_codes_description' => 'Confirm it is you to see your recovery codes.',
        'renew_codes' => 'Renew recovery codes',
        'renew_codes_description' => 'Your current recovery codes stop working.',
        'codes_renewed' => 'Recovery codes renewed.',
        'codes_heading' => 'Recovery codes',
        'codes_description' => 'Each code signs you in once if you lose your authenticator. Keep them somewhere safe.',
        'done' => 'Done',
        'turn_off' => 'Turn off',
        'turn_off_heading' => 'Turn off two-factor authentication',
        'turn_off_description' => 'Sign in will no longer ask for a code.',
        'turned_off' => 'Two-factor authentication is off.',
        'no_proof' => 'Your account has no password. Turn two-factor authentication on in the app.',
        'rate_limited' => 'Too many attempts. Try again in :seconds seconds.',
    ],

];
