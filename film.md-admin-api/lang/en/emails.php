<?php

return [
    'registration' => [
        'subject' => 'Confirm your filmoteca.md account',
        'heading' => 'Confirm your account',
        'intro' => 'Hi, :name! Use the code below or the confirmation button to finish creating your account.',
        'button' => 'Confirm account',
        'expires' => '{1} The code and link expire in one minute.|[2,*] The code and link expire in :minutes minutes.',
        'ignore' => 'If you did not request this account, you can ignore this message.',
    ],
    'password_reset' => [
        'subject' => 'Reset your filmoteca.md password',
        'heading' => 'Reset your password',
        'intro' => 'Hi, :name! Use the code below to choose a new password.',
        'expires' => '{1} The code expires in one minute.|[2,*] The code expires in :minutes minutes.',
        'ignore' => 'If you did not request a password reset, you can ignore this message — your password stays unchanged.',
    ],
    'login_code' => [
        'subject' => 'Your filmoteca.md sign-in code',
        'heading' => 'Confirm your sign-in',
        'intro' => 'Hi, :name! Someone (hopefully you) entered the correct password for your account. Enter the code below to finish signing in.',
        'details' => 'Request from IP :ip, :time.',
        'expires' => '{1} The code expires in one minute.|[2,*] The code expires in :minutes minutes.',
        'ignore' => 'If this was not you, someone else knows your password: change it right away using "Forgot password?".',
    ],
];
