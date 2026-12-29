<?php

return [

    /*
     * Social sign-in and account-deletion messages. Each travels in the
     * `message` key beside a stable `code` the client switches on, and is
     * rendered verbatim.
     */

    'social_email_taken' => 'An account with this email already exists. Sign in and link the provider from your profile.',

    'social_email_unverified' => 'Your provider has not verified this email address. '
        . 'Sign up with your email address instead.',

    'social_account_taken' => 'This provider account is already linked to another account.',

    'last_login_method' => 'This is your only login method. Add a password or link another provider before removing this one.',

    'provider_not_supported' => 'This provider is not supported.',

    'platform_not_configured' => 'This provider is not configured on this platform. Try again later.',

    'flow_expired' => 'Your sign-in took too long. Try again.',

    'invalid_identity' => 'Could not verify your identity. Try again.',

    'provider_email_missing' => 'Your provider did not provide an email address. Try another provider or sign up with email.',

    'password_already_set' => 'Your account already has a password set.',

    // Owned teams other people still belong to block an account deletion.
    'owns_shared_teams' => 'You own teams that other people belong to. Remove their members or delete those teams before deleting your account.',

    'team_has_active_subscription' => 'One of your teams has an active subscription. Cancel it first.',

    // Under user billing, the account's own subscription blocks its deletion.
    'subscription_active' => 'Your account has an active subscription. Cancel it before deleting your account.',

    // With account deletion releasing billing, the rail could not end the subscription, so nothing was scheduled.
    'billing_release_failed' => 'We could not cancel your subscription, so your account was not scheduled for deletion. Try again in a moment.',

    // Every session was just signed out, so signing in again is the only way to cancel.
    'deletion_scheduled' => 'Your account will be deleted in :days days. Sign in again before then to cancel the deletion.',

    // The purge is queued at once; signing in can no longer be relied on to cancel it.
    'deletion_immediate' => 'Your account is being deleted. This cannot be undone.',

    // With `account_deletion.allow_immediate` off, the answer to `immediately`.
    'immediate_deletion_not_allowed' => 'Your account cannot be deleted right away. It can only be scheduled for deletion.',

    'deletion_cancelled' => 'Account deletion cancelled. Your account is active again.',

    'step_up_required' => 'Please confirm your identity to continue.',

    'password_not_set' => 'This account has no password yet. Set one instead of changing it.',

    'provider_unavailable' => 'The sign-in provider could not be reached. Please try again later.',

    // The mailed confirmation that links a provider to an account holding its address.
    'social_link_confirmation_required' => 'An account with this email already exists. Open the link we email you to connect it.',

    'social_link_sent' => 'We sent you a new link. Check your email.',

    'social_link_resend_too_soon' => 'Please wait before asking for another email.',

    'social_link_unconfirmed' => 'Open the link in the email to continue.',

    'social_link_confirmed' => 'Your accounts are connected. Go back to the app to continue.',

    'social_link_invalid' => 'This link is no longer valid. Sign in again to get a new one.',

    'social_link_handle_invalid' => 'This sign-in is no longer valid. Sign in again.',

    // The page behind the mailed link, for an application without a client page of its own.
    'link_page' => [
        'title' => 'Connect your account',
        'confirm_heading' => 'Connect your account?',
        'confirm_body' => 'Confirm only if you just tried to sign in. If you did not, close this page and nothing happens.',
        'confirm_button' => 'Connect',
        'done_heading' => 'Accounts connected',
        'done_body' => 'Go back to the app to continue.',
        'invalid_heading' => 'Link no longer valid',
        'invalid_body' => 'Sign in again to get a new link.',
        'taken_heading' => 'Already connected',
        'taken_body' => 'This provider account or your place for it is already taken.',
        'suspended_heading' => 'Account suspended',
        'suspended_body' => 'This account is suspended, so nothing was connected.',
    ],

];
