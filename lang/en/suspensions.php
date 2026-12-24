<?php

return [

    /*
     * Account suspensions. `label` is what staff choose from and `message` the sentence the suspended
     * person is given. `suspended` answers for a reason the app's enum no longer has.
     */
    'suspended' => 'Your account is suspended.',

    'reasons' => [
        'spam' => [
            'label' => 'Spam',
            'message' => 'Your account is suspended for sending spam.',
        ],
        'abuse' => [
            'label' => 'Abuse',
            'message' => 'Your account is suspended for abusive behaviour towards other people.',
        ],
        'impersonation' => [
            'label' => 'Impersonation',
            'message' => 'Your account is suspended for pretending to be someone else.',
        ],
        'security' => [
            'label' => 'Security',
            'message' => 'Your account is suspended to protect it, because we saw unusual activity on it.',
        ],
        'other' => [
            'label' => 'Other',
            'message' => 'Your account is suspended for breaking our rules.',
        ],
    ],

    'refusals' => [
        'own_account' => 'You cannot suspend your own account.',
        'own_lift' => 'You cannot lift the suspension of your own account.',
    ],

];
