# Achiziție și activare la primul play

Închirierile noi au 30 de zile de la cumpărare pentru prima redare. La prima
redare efectivă raportată de player, API-ul setează atomic activarea și expirarea,
folosind durata cumpărată, salvată ca instantaneu. Modificarea ulterioară a
ofertei nu scurtează și nu prelungește accesul. Un film pornit în ziua 29 primește
întreaga durată cumpărată, chiar dacă aceasta se termină după ziua 30.

Achiziția, deschiderea detaliilor, pregătirea playerului, un preload eșuat și
trailerul nu activează închirierea. Web și iOS păstrează spectatorul pe pagina
filmului după cumpărare; pornirea filmului este o acțiune separată.

Achizițiile istorice păstrează expirarea stabilită anterior. Accesul permanent
și conținutul gratuit nu primesc o limită artificială de 30 de zile.

## Sesiuni și continuarea vizionării

Prima redare și fiecare progres/heartbeat verifică proprietarul sesiunii,
conținutul, calitatea, disponibilitatea teritorială, revocarea și expirarea.
Pornirile sunt serializate printr-un lock pe cont, inclusiv între profiluri și
filme diferite. Există o singură redare activă per cont. Pauza sau oprirea
eliberează locul; un dispozitiv deconectat fără a anunța oprirea îl eliberează
după 90 de secunde fără heartbeat. Playerele trimit progres la 5–10 secunde și
opresc redarea când API-ul răspunde cu 401/403/404/409. Dacă API-ul nu mai
răspunde, redarea se oprește după cel mult aproximativ 85 de secunde de la
ultima verificare reușită, înaintea expirării lease-ului serverului. Web și iOS programează
și oprirea la expirarea returnată de server.

Progresul rămâne pe cont/profil/film/episod, deci se poate continua pe alt
dispozitiv. Un mesaj întârziat de la vechiul dispozitiv nu suprascrie progresul
unei alte redări active. După terminarea filmului, o nouă redare pornește de la
zero. Revizionarea nu resetează activarea sau expirarea.

## Notificări și evidență

`rentals:remind-unstarted` rulează orar prin schedulerul Laravel. În ultimele
trei zile ale ferestrei de activare trimite o singură notificare pe închiriere,
în limba contului. Jobul revalidează accesul și activarea înainte să trimită.
Necesită workerul de queue și configurația SMTP existente.

Admin → Playback afișează separat procurări, activări, închirieri neîncepute,
revizionări și trafic Bunny. Pauza/continuarea nu se numără ca o revizionare;
o sesiune nouă sau reluarea după finalizare/oprire se numără. Traficul reprezintă
octeții raportați de Bunny per video/zi și afișează ultima sincronizare. Nu este
o estimare din timpul vizionat și nu identifică traficul exact per utilizator.
Notificările și statistica nouă se aplică închirierilor create după această
schimbare; activările istorice nu se inventează retroactiv.

## Full HD/4K și verificarea Bunny înainte de lansare

API-ul selectează numai calitatea la care contul are acces și refuză să folosească
un asset cunoscut ca fiind comun pentru calități plătite diferite. Biblioteca
publică nu mai expune URL-ul complet al episoadelor. Tokenurile noi sunt limitate
de expirarea închirierii; semnătura iframe folosește cheia de securitate a
bibliotecii, separat de tokenul HMAC pentru SDK-ul nativ:

- `MOVIES_BUNNY_TOKEN_KEY` / `TRAILERS_BUNNY_TOKEN_KEY`: cheile Token Authentication din Security;
- `MOVIES_BUNNY_API_KEY` / `TRAILERS_BUNNY_API_KEY`: cheile API ale bibliotecilor, numai pe backend;
- `BUNNY_STREAM_TOKEN_KEY`: fallback pentru cheia de securitate din configurația veche.

**Eticheta „Full HD” din aplicație nu garantează că master playlist-ul Bunny nu
conține 4K.** În mediul real trebuie rulat:

```sh
php artisan bunny:audit-playback --remote
```

Auditul citește rezoluțiile asseturilor și setările bibliotecilor. Semnalează
surse comune Full HD/4K, rezoluții peste limita formatului, URL-uri directe,
KeepOriginalFiles, EnableMP4Fallback, autentificarea token și DRM. O bază fără
formate sau chei lipsă produce o verificare incompletă, nu un rezultat pozitiv.
Nu modifică setări și nu șterge fișiere.

Pentru izolarea efectivă Full HD/4K, folosiți asseturi distincte cu rezoluția
maximă corespunzătoare sau o politică DRM aplicată de furnizor. La seriale trebuie
verificate și sursele fiecărui episod. URL-urile directe neprotejate, endpointurile
Bunny accesibile doar cu un Referer ușor de reprodus și licențele DRM deja emise
pot ocoli controalele aplicației. Oprirea strictă și prevenirea accesului direct
la CDN necesită verificarea autentificării CDN și a politicii de licență în
producție; testele API și oprirea playerului nu certifică aceste setări externe.

Keep Original Files poate fi dezactivat numai după confirmarea arhivei și a
nevoilor de re-encoding. MP4 fallback poate fi dezactivat dacă niciun client nu
folosește acele fișiere. Setările pentru uploaduri viitoare nu trebuie confundate
cu ștergerea copiilor existente; curățarea stocării necesită verificare separată.
Documentație: [Bunny security](https://bunny.net/docs/stream/security),
[tokenuri iframe](https://bunny.net/docs/stream/token-authentication),
[MP4 fallback](https://bunny.net/docs/stream/mp4-downloads).

## Livrare și verificări

1. Aplicați migrarea `2026_12_13_220000_add_deferred_rentals_and_playback_leases`.
2. Publicați API-ul, webul și versiunile actualizate iOS/Android TV/TV web.
   Clienții vechi care ignoră refuzul heartbeat-ului nu oferă aceleași garanții.
3. Verificați schedulerul, workerul queue, SMTP și sincronizarea Bunny existentă.
4. Rulați auditul Bunny pe datele reale și rezolvați toate sursele neizolate sau neprotejate.
5. Verificați cu DRM real: cumpărare Full HD, încercare 4K, expirare în timpul
   redării, două dispozitive/profiluri și continuare după oprirea primului.

Teste backend: `php artisan test --filter=RentalPlaybackLifecycleTest`.
Teste browser fără bază sau cont real: `cd e2e && npm run test:commerce`.
