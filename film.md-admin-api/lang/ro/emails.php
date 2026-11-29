<?php

return [
    'registration' => [
        'subject' => 'Confirmă contul tău filmoteca.md',
        'heading' => 'Confirmă contul',
        'intro' => 'Salut, :name! Folosește codul de mai jos sau butonul de confirmare pentru a finaliza crearea contului.',
        'button' => 'Confirmă contul',
        'expires' => '{1} Codul și linkul expiră într-un minut.|[2,*] Codul și linkul expiră în :minutes minute.',
        'ignore' => 'Dacă nu ai solicitat crearea acestui cont, poți ignora mesajul.',
    ],
    'password_reset' => [
        'subject' => 'Resetează parola filmoteca.md',
        'heading' => 'Resetează parola',
        'intro' => 'Salut, :name! Folosește codul de mai jos pentru a-ți alege o parolă nouă.',
        'expires' => '{1} Codul expiră într-un minut.|[2,*] Codul expiră în :minutes minute.',
        'ignore' => 'Dacă nu ai solicitat resetarea parolei, poți ignora mesajul — parola rămâne neschimbată.',
    ],
    'login_code' => [
        'subject' => 'Codul tău de autentificare filmoteca.md',
        'heading' => 'Confirmă autentificarea',
        'intro' => 'Salut, :name! Cineva (sperăm că tu) a introdus parola corectă pentru contul tău. Introdu codul de mai jos pentru a finaliza autentificarea.',
        'details' => 'Cerere de la IP :ip, :time.',
        'expires' => '{1} Codul expiră într-un minut.|[2,*] Codul expiră în :minutes minute.',
        'ignore' => 'Dacă nu ai încercat tu să te autentifici, parola ta este cunoscută de altcineva: schimb-o imediat folosind „Ai uitat parola?”.',
    ],
];
