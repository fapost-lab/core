<?php

declare(strict_types=1);

return [
    'login' => [
        'title'       => 'Sign in',
        'heading'     => 'Sign in',
        'description' => 'Use the account of your workspace.',
        'email'       => 'Email address',
        'password'    => 'Password',
        'remember'    => 'Remember me',
        'submit'      => 'Sign in',
        'forgot'      => 'Forgot password?',
        'failed'      => 'These credentials do not match our records.',
        'throttled'   => [
            'title' => 'Too many login attempts',
            'body'  => 'Please try again in :seconds seconds.',
        ],
    ],
    'activation' => [
        'title'                 => 'Set password',
        'heading'               => 'Set your password',
        'description'           => 'Choose a password to activate your account.',
        'email'                 => 'Email address',
        'password'              => 'Password',
        'password_confirmation' => 'Confirm password',
        'submit'                => 'Activate',
        'invalid'               => 'The activation link is invalid or has expired.',
        'expired'               => [
            'title'       => 'Link expired',
            'heading'     => 'This activation link has expired',
            'description' => 'Ask an administrator to resend the invitation.',
            'back'        => 'Back',
        ],
    ],
    'password_reset' => [
        'request' => [
            'title'        => 'Reset password',
            'heading'      => 'Forgot your password?',
            'description'  => 'Enter your email address and we will send you a link to choose a new password.',
            'email'        => 'Email address',
            'submit'       => 'Send the link',
            'back'         => 'Back to sign in',
            'sent_heading' => 'Check your email',
            'sent_hint'    => 'No email? Check the spam folder, or send the link again.',
            'resend'       => 'Send the link again',
        ],
        'sent'  => 'If an account with this email exists, we have sent a link to reset the password.',
        'reset' => [
            'title'                 => 'New password',
            'heading'               => 'Choose a new password',
            'description'           => 'Enter a new password for your account.',
            'email'                 => 'Email address',
            'password'              => 'New password',
            'password_confirmation' => 'Confirm new password',
            'submit'                => 'Reset password',
            'request_new'           => 'Request a new link',
        ],
        'invalid' => 'This password reset link is invalid or has expired.',
        'done'    => 'Your password has been reset. Sign in with the new password.',
    ],
];
