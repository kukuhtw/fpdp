<?php

declare(strict_types=1);

// Owner login: the two-factor code step (public/assets/owner-login-mfa.js).
return [
    'js.mfa.title' => 'Two-factor authentication',
    'js.mfa.help' => 'Enter the 6-digit code from your authenticator app. Lost your phone? Enter one of your recovery codes instead.',
    'js.mfa.code_label' => 'Code',
    'js.mfa.cancel' => 'Cancel',
    'js.mfa.verify' => 'Verify',
    'js.mfa.cancelled' => 'Sign-in cancelled.',
    'js.mfa.incorrect' => 'That code is not correct.',
    'js.mfa.network' => 'Could not reach the server. Try again.',
    'auth.auth_login_limited' => 'Too many login attempts: more than :max in :window minutes from the same IP address (successful ones count too). Try again in :retry minute(s). IP address: :ip. User agent: :agent',
    'auth.auth_login_verify_limited' => 'Too many verification code attempts: more than :max in :window minutes from the same IP address (successful ones count too). Try again in :retry minute(s). IP address: :ip. User agent: :agent',
];
