<?php

return [

    /*
     * The team invitation mail. A person without an account creates one from the
     * same Accept link, so the mail carries one button and no register button.
     */
    'invitation' => [
        'subject' => 'Team Invitation',
        'greeting' => 'Hello!',
        'invited' => 'You have been invited to join the :team team!',
        'no_account' => 'Select the button below to accept the invitation. '
            . 'If you do not have an account yet, you can create one from the same link.',
        'action' => 'Accept Invitation',
        'discard' => 'If you did not expect to receive an invitation to this team, you may discard this email.',
    ],

    /*
     * The email verification mail.
     */
    'verify' => [
        'subject' => 'Verify Email Address',
        'intro' => 'Please click the button below to verify your email address.',
        'action' => 'Verify Email',
    ],

    /*
     * The one-time code mail. It goes to an address that may hold no account, so
     * it promises none, and the subject stays free of the code because mail logs
     * keep subjects.
     */
    'otp' => [
        'subject' => 'Your sign-in code',
        'code' => 'Your sign-in code is **:code**.',
        'expires' => 'The code works once and expires in :minutes minutes.',
        'discard' => 'If you did not ask for this code, you can ignore this email. Do not share the code with anyone.',
    ],

    /*
     * The mail that proves the address an account asked to move to, by a code or
     * by a link. The subject stays free of the code because mail logs keep subjects.
     */
    'pending_email' => [
        'subject' => 'Confirm your new email address',
        'code' => 'Your code to confirm this email address is **:code**.',
        'code_expires' => 'Enter it in the app where you asked for the change. '
            . 'It works once and expires in :minutes minutes.',
        'link' => 'Please click the button below to use this email address for your account.',
        'action' => 'Confirm Email Address',
        'link_expires' => 'The link expires in :minutes minutes. '
            . 'Your account keeps its current address until you open it.',
        'discard' => 'If you did not ask for this change, you can ignore this email. '
            . 'Do not share the code or the link with anyone.',
    ],

    /*
     * Sent instead of `pending_email` when another account holds the address. Its
     * reader owns that account and did not necessarily ask for anything.
     */
    /*
     * The mail that asks the owner of an address to connect a provider that signed in with it.
     */
    'social_link' => [
        'subject' => 'Connect :provider to your account',
        'intro' => 'Somebody signed in with :provider using this email address, which already has an account. '
            . 'Open the link below to connect :provider to it.',
        'action' => 'Connect :provider',
        'expires' => 'The link expires in :minutes minutes.',
        'discard' => 'If you did not ask for this, you can ignore this email. Nothing happens unless you confirm. '
            . 'Do not share the link with anyone.',
    ],

    'email_in_use' => [
        'subject' => 'This email address already has an account',
        'intro' => 'Somebody asked to move their account to this email address, but it already belongs to an account. '
            . 'Nothing has changed.',
        'sign_in' => 'If it was you, sign in to the account that uses this address.',
        'discard' => 'If it was not you, you can ignore this email.',
    ],

    'pending_sign_up' => [
        'subject' => 'Confirm your email address',
        'intro' => 'Please click the button below to finish creating your account.',
        'action' => 'Confirm Email Address',
        'expires' => 'The link expires in :minutes minutes.',
        'discard' => 'If you did not sign up, you can ignore this email. No account is created until the link is opened.',
    ],

    'pending_sign_up_reset' => [
        'subject' => 'Reset your password',
        'intro' => 'Please click the button below to choose a password and finish creating your account.',
        'action' => 'Reset Password',
        'expires' => 'The link expires in :minutes minutes.',
        'discard' => 'If you did not ask for this, you can ignore this email.',
    ],

    /*
     * Sent instead of `pending_sign_up` when an account holds the address.
     */
    'sign_up_address_in_use' => [
        'subject' => 'This email address already has an account',
        'intro' => 'Somebody signed up with this email address, but it already belongs to an account. '
            . 'Nothing has changed. If it was you, sign in, or reset your password.',
        'discard' => 'If it was not you, you can ignore this email.',
    ],

];
