# Paritate funcțională — Web vs. Mobil (iOS)

**Data:** 7 decembrie 2026 · **Ramura:** `e2e/titular-playwright`
**Ce s-a comparat:**
- **Web:** `film.md-client` (React/Vite): rutele din `App.tsx`, paginile, componentele și apelurile din `lib/session.ts`, `lib/storefront.ts` și `lib/ads.ts`.
- **Mobil:** `film.md-ios/Filmoteca` (SwiftUI): `Services/APIClient.swift`, `AdService.swift`, `StoreKitService.swift`, `Views/` și `Features/`.
- **Referință:** API-ul, adică `film.md-admin-api/routes/api.php` și controllerele.

> **Sfera auditului.** Singura aplicație mobilă din repo este cea iOS. Nu există o aplicație Android pentru telefon. `film.md-tv` (Android TV) și `film.md-tv-web` sunt clienți TV, iar target-ul `FilmotecaTV` din proiectul iOS e doar un schelet. Toate trei au rămas în afara acestui audit.
>
> Acest document înlocuiește concluziile depășite din [ios-feature-parity-audit.md](ios-feature-parity-audit.md) (septembrie). De atunci, **reclamele VAST/VMAP** și **countdown-ul de premieră** au ajuns pe ambele platforme. Iar pe iOS, alimentarea nu mai trece prin formularul web: folosește acum Apple IAP.

---

## Rezumat

1. **Partea de bază e la paritate.** Ambele platforme au: catalog, căutare, detalii, seriale, player cu subtitrări, calitate și viteză, reclame, continue watching, profiluri, favorite, recenzii, cumpărare și închiriere, istoric portofel, adresă de facturare, asociere TV, ștergere cont și pagini CMS.
2. **Diferența mare e la plăți, și e intenționată.** Web-ul alimentează portofelul prin CyberSource (card cu 3-D Secure, carduri salvate) și MIA (QR). iOS alimentează doar prin Apple IAP (pachete de credite). Consecința: **iOS nu poate descărca bonul de plată** pentru alimentările făcute pe web și nu poate gestiona cardurile salvate.
3. **Trei diferențe de comportament cu impact fiscal sau de raportare (🔴):**
   - iOS **nu trimite `access_location`** la cumpărare. Web-ul o cere obligatoriu (locul prestării, art. 111 Cod fiscal).
   - iOS **nu trimite `country_code`** la pornirea sesiunii de redare, așa că sesiunile iOS rămân fără țară în `playback_sessions`.
   - Pe iOS, **profilul KIDS poate alimenta prin IAP** și vede foaia de cumpărare. Web-ul le blochează pe amândouă în interfață.
4. **Ce are doar web-ul:** Watch Party, filtre avansate în catalog (colecție, tag, badge, sortare), meniul de header din CMS, GA4 și pagina de status plată.
5. **Ce are doar iOS-ul:** raportarea unei recenzii și blocarea autorului (cerință App Store 1.2), Picture-in-Picture și AirPlay, share nativ și intro animat.
6. **Ce nu are niciun client, deși API-ul există:** PIN parental, cupoane, card implicit, deblocare utilizator și `tracking/heartbeat`. Componentele web `ParentalPinModal.tsx`, `CouponField.tsx`, `TrailerAutoplay.tsx` și `LanguageSwitcher.tsx` sunt orfane: nu le importă nimeni.

---

## Tabel de paritate

Legendă: ✅ există · 🟡 parțial / diferit · ❌ lipsește · — nu se aplică

### Autentificare și cont

| Funcție | Web | Mobil | Observații |
|---|---|---|---|
| Înregistrare + cod de confirmare pe email | ✅ `AuthModal.tsx`, `auth/register`, `register/verify`, `register/resend` | ✅ `AuthView.swift`, aceleași endpointuri | Ambele trimit `preferred_locale`. |
| Pagina „înregistrare confirmată” (link din email) | ✅ `/registration-confirmed` | — | Pe iOS se confirmă doar cu codul primit. |
| Login + cod 2FA + retrimitere cod | ✅ `auth/login`, `login/verify`, `login/resend` (`app: "client"`) | ✅ identic (`app = "client"`) | — |
| Schimbare parolă forțată la login | ✅ `auth/login/password` | ✅ `changePasswordOnLogin` | — |
| Recuperare parolă | ✅ `forgot-password`, `reset-password` | ✅ | — |
| Editare nume, email, limbă | ✅ tab-ul Setări din `UserDashboardPage.tsx` | ✅ `AccountSettingsSheet` | — |
| Schimbare parolă | ✅ | ✅ `PasswordSettingsSheet` | — |
| Ștergere cont | ✅ confirmare prin cuvânt tastat | ✅ `DeleteAccountSheet`: parolă și motiv opțional | **Flux diferit:** iOS trimite `reason`, web-ul nu. Același endpoint, `DELETE settings/account`. |
| Logout | ✅ | ✅ | — |
| Comutare limbă (ro/ru/en) | ✅ în header | ✅ meniu în Setări | Pe iOS mai sunt texte netraduse; vezi auditul vechi, §3.1. |

### Catalog și conținut

| Funcție | Web | Mobil | Observații |
|---|---|---|---|
| Home curatoriat (hero, rânduri) | ✅ `public/home` + `public/home-version` (cache) | ✅ `public/home` | iOS nu folosește `home-version`, deci reîncarcă tot home-ul de fiecare dată. iOS ascunde Top 10 pe profilul KIDS. |
| Catalog / căutare | ✅ `public/catalog`: `query, type, genre, collection, tag, badge, access, year, country, min_rating, sort` | 🟡 `query, type, genre, year, country, access, min_rating` | **Lipsesc pe iOS:** `collection`, `tag`, `badge`, `sort`. Un link web de tipul „vezi toată colecția” nu are echivalent pe mobil. |
| Detalii film / serial, sezoane, episoade | ✅ `MovieDetailPage.tsx` | ✅ `ContentDetailView.swift` | — |
| Trailer | ✅ `UniversalVideoPlayer` | ✅ `MediaSourceResolver.trailer` | `TrailerAutoplay.tsx` e orfan. |
| Galerie, distribuție | ✅ | ✅ | — |
| Recomandări | ✅ `storefront/content/{id}/recommendations` | ✅ | iOS le ascunde pe profilul KIDS. Web-ul nu le ascunde (de verificat dacă API-ul le filtrează). |
| Countdown premieră | ✅ `MovieDetailPage.tsx:965` și în `PlayerPage` (din eroarea 423) | ✅ `PremiereCountdown` în `ContentDetailView.swift:26` | Rezolvat față de auditul din septembrie. `public/content/{slug}/premiere` nu e apelat de niciun client. |
| Share | ✅ `navigator.share` sau copiere link | ✅ `ShareLink` nativ | — |
| Favorite („Lista mea”) | ✅ `PUT/DELETE storefront/profiles/{p}/favorites/{id}` | ✅ identic | — |

### Recenzii

| Funcție | Web | Mobil | Observații |
|---|---|---|---|
| Citire recenzii | ✅ `public/content/{slug}/reviews` **fără token** | ✅ același endpoint **cu token** (`attachTokenIfAvailable`) | Web-ul nu trimite token, deci **nu ascunde autorii blocați**. |
| Scriere recenzie | ✅ trimite `rating, comment, locale, account_profile_id` | 🟡 trimite doar `rating, comment` | iOS nu trimite `locale` și `account_profile_id`, deci recenzia nu e legată de profil. |
| Ștergere recenzie proprie | ✅ | ✅ | — |
| Raportare recenzie | ❌ | ✅ `reviews/{r}/report` | Doar pe iOS (cerință App Store). |
| Blocare autor | ❌ | ✅ `users/{u}/block` | Doar pe iOS. Deblocarea (`DELETE users/{u}/block`) lipsește peste tot: un utilizator blocat din greșeală nu mai poate fi deblocat. |

### Profiluri

| Funcție | Web | Mobil | Observații |
|---|---|---|---|
| Alegere profil la intrare | ✅ `/profiles` | ✅ `ProfilePickerView` | — |
| Creare, editare, ștergere, profil KIDS | ✅ `avatar_color`, `avatar_label` ales de utilizator | 🟡 `avatar_label` = prima literă din nume, mereu | Diferență minoră de câmpuri. |
| PIN parental (set / clear / unlock) | ❌ `ParentalPinModal.tsx` e orfan | ❌ | API-ul există (`profiles/{p}/parental/*`), dar nu îl folosește niciun client. |

### Portofel, cumpărare, plăți

| Funcție | Web | Mobil | Observații |
|---|---|---|---|
| Sold și istoric tranzacții | ✅ tab-ul Portofel din `UserDashboardPage.tsx` | ✅ `walletCard` + `transactionsSheet` | — |
| Cumpărare / închiriere ofertă | ✅ `PurchaseModal.tsx`: trimite `account_profile_id` și **`access_location`** | 🟡 `PurchaseSheet` trimite doar `account_profile_id` | 🔴 **iOS nu întreabă și nu trimite locul prestării.** Pe web pasul e obligatoriu (`AccessLocationStep.tsx`). API-ul acceptă `null` (`StorefrontController.php:101`), iar `RightsReportingService::resolveCountryCode` cade pe țara din adresa de facturare, apoi pe `null`. Achizițiile de pe iOS ajung în rapoartele titularilor fără loc declarat. |
| Sold insuficient → alimentare | ✅ deschide `WalletModal` | ✅ deschide `CreditPackSheet` | — |
| Restricție KIDS la cumpărare | ✅ blocat în UI (`PurchaseModal.tsx:229`) | 🟡 doar pe server (`StorefrontController.php:115`) | Pe iOS foaia de cumpărare se deschide, iar eroarea apare abia la confirmare. |
| Alimentare cu card (CyberSource, 3-D Secure) | ✅ `CardCheckout.tsx`: `top-ups`, `card-authorize`, `card-result` | — | Intenționat: pe iOS creditele digitale trebuie cumpărate prin IAP. |
| Carduri salvate (listă, ștergere) | ✅ `wallet/cards`, `DELETE wallet/cards/{id}` | — | `POST wallet/cards/{card}/default` nu e apelat de niciun client. |
| Alimentare MIA (QR) | ✅ `MiaQrPayment.tsx` | — | Intenționat (IAP). |
| Alimentare Apple IAP | — | ✅ `wallet/apple-iap/packs`, `apple-iap/redeem` (`StoreKitService.swift`) | 🔴 Pe iOS butonul „Alimentează” rămâne vizibil pe profilul KIDS. `StorefrontAppleIapController::redeem` nu verifică profilul, deși top-up-ul web îl verifică (`StorefrontWalletTopUpController.php:189`). |
| Locul prestării la alimentare | ✅ `access_location` la `top-ups` | ❌ la IAP | Același gol fiscal ca la cumpărare. |
| Adresă de facturare | ✅ `BillingAddressForm.tsx`, obligatorie înainte de plată | ✅ `BillingAddressSheet` (ascunsă pe KIDS) | La IAP nu e cerută înainte de plată (Apple facturează). |
| Bon de plată PDF | ✅ `wallet/top-ups/{id}/receipt` (`UserDashboardPage.tsx:524`) | ❌ | Modelul iOS `Transaction` nu are `payment_top_up_id`. Pentru alimentările IAP bonul vine de la Apple, dar o alimentare făcută pe web nu-și poate descărca bonul din aplicație. |
| Status plată după redirect | ✅ `/payment/success`, `/payment/failed`, `top-ups/latest` | — | Nu e nevoie pe iOS (fără redirect). |
| Anulare alimentare în curs | ✅ `top-ups/{id}/cancel` | — | Specific web. |
| Cupoane | ❌ `CouponField.tsx` e orfan | ❌ | API-ul `coupons/preview` există, dar nu îl folosește niciun client. |

### Redare

| Funcție | Web | Mobil | Observații |
|---|---|---|---|
| Playback + DRM / Bunny | ✅ `storefront/content/{id}/playback` | ✅ | — |
| Pornire sesiune de redare | ✅ trimite `content_format_id, account_profile_id, device_type, country_code` | 🟡 trimite `content_format_id, account_profile_id, device_type="ios"` | 🔴 **iOS nu trimite `country_code`.** Serverul îl rezolvă pentru geo-blocare, dar salvează doar valoarea din request (`StorefrontTrackingController.php:87`). Sesiunile iOS rămân cu `country_code = NULL`. ⚠️ Pe web, `device_type` e `"landscape"`/`"portrait"` (`PlayerPage.tsx:106`), nu tipul dispozitivului, deci raportarea pe dispozitive e inconsistentă între clienți. |
| Progres / evenimente vizionare | ✅ `tracking/watch-progress` (trimite și `country_code`) | ✅ `play/progress/complete/stop` la 10 s | iOS nu trimite `country_code`. `tracking/heartbeat` nu e folosit de nimeni. |
| Continue watching | ✅ | ✅ | — |
| Subtitrări, calitate, viteză | ✅ `VideoPlayer.tsx` | ✅ `PlayerView.swift` | — |
| Reclame VAST/VMAP | ✅ `lib/ads.ts` + `AdBreakOverlay.tsx` (`platform=web`) | ✅ `AdService.swift` + `AdBreakOverlayView.swift` (`platform=ios`) | La paritate. Ambele trimit mereu `group=movies`, inclusiv pentru episoade de serial; de verificat dacă e intenționat. |
| Picture-in-Picture, AirPlay | — | ✅ `PlayerView.swift:318` | Specific platformei. |
| Watch Party (cameră, chat) | ✅ `/watch-party/:roomCode`: `public/watch-parties/*`, `storefront/watch-parties/*/join` și `chat` | ❌ | Lipsește pe mobil. Un link de watch party deschis pe telefon duce doar la site. |

### Dispozitive, CMS, diverse

| Funcție | Web | Mobil | Observații |
|---|---|---|---|
| Asociere TV (device code) | ✅ `/tv`, `device/{code}`, `device/authorize` (approve/deny) | ✅ `TVPairingView` (Conectează/Refuză) | — |
| Pagini CMS | ✅ `/page/:slug`, `/contacte`, `/politica-de-preturi` | ✅ `CmsPageView`, inclusiv maparea rutelor standalone (`AccountView.swift:525`) | — |
| Meniu footer | ✅ `public/menus/footer` | ✅ în contul utilizatorului | — |
| Meniu header | ✅ `public/menus/header` (`Header.tsx:149`) | ❌ | Linkurile puse de admin în meniul de header nu apar pe iOS. |
| Analytics (GA4) | ✅ `lib/ga4.ts` + `public/settings` | ❌ | iOS declară „Analytics” în `PrivacyInfo.xcprivacy` dar nu are SDK de analytics; de aliniat declarația. |
| SEO / meta | ✅ `lib/seo.ts` | — | Specific web. |
| Intro animat | — | ✅ `IntroView` | Specific iOS. |

---

## Golurile, în ordinea priorității

### 🔴 P1: corectitudine fiscală și de raportare

1. **iOS nu trimite `access_location` la cumpărare.**
   - Unde: `film.md-ios/Filmoteca/Services/APIClient.swift:287` (`purchase`), `Features/ContentDetail/ContentDetailViewModel.swift:91` și `Views/ContentDetailView.swift:327` (`PurchaseSheet`).
   - Pe web: `components/PurchaseModal.tsx:154–167` + `components/AccessLocationStep.tsx`.
   - Impact: entitlement-urile de pe iOS ajung fără loc declarat în `RightsReportingService` (`deliveryEvidence`, `resolveCountryCode`), deci nu respectă art. 111 la fel ca web-ul.
   - Remediere: un pas de selecție Moldova / în afara Moldovei în `PurchaseSheet`.
   - De decis cu contabilitatea: se aplică și la IAP (`apple-iap/redeem`)?
2. **iOS nu trimite `country_code` la sesiunea de redare.**
   - Unde: `APIClient.swift:299` (`startPlaybackSession`) și `:306` (`track`).
   - Impact: `playback_sessions.country_code` rămâne `NULL` pentru tot traficul iOS.
   - Remediere, una dintre:
     - iOS citește `country_code` din răspunsul `playback` (cum face web-ul, `PlayerPage.tsx:107`);
     - pe server, în `StorefrontTrackingController.php:87`, fallback la `$countryCode` deja rezolvat. Această variantă repară toți clienții deodată.
3. **`device_type` inconsistent.** Web-ul trimite `"landscape"`/`"portrait"` (`film.md-client/src/pages/PlayerPage.tsx:106`), iOS trimite `"ios"`. Orice raport pe tipuri de dispozitiv iese greșit. Web-ul ar trebui să trimită `"web"` (sau `web-desktop` / `web-mobile`).

### 🟠 P2: reguli diferite pentru același API

4. **Profilul KIDS poate alimenta pe iOS.**
   - Unde: butonul „Alimentează” din `Views/AccountView.swift:162` nu verifică `app.isKidsProfile`, iar `StorefrontAppleIapController::redeem` nu primește și nu verifică profilul.
   - Remediere: ascunde butonul pe KIDS (ca `WalletModal` pe web) și, opțional, verificare pe server.
5. **Cumpărarea pe KIDS se blochează doar după confirmare pe iOS.** `PurchaseSheet` nu verifică `isKidsProfile`. Web-ul afișează mesajul `checkout.kids_restricted` de la început.
6. **Recenziile de pe iOS nu sunt legate de profil.** `APIClient.swift:312` nu trimite `account_profile_id` și `locale`. Web-ul le trimite (`lib/session.ts:875`).
7. **Web-ul nu ascunde autorii blocați.** `lib/storefront.ts:781` cere recenziile fără token. Un utilizator care a blocat pe cineva pe iPhone îl vede din nou pe site.

### 🟡 P3: funcții lipsă pe o parte

8. **Bon de plată PDF pe iOS.** Modelul `Transaction` (`Models/APIModels.swift:461`) nu are `payment_top_up_id`. De adăugat câmpul și un buton de descărcare / `ShareLink` pentru PDF.
9. **Watch Party pe iOS.** Lipsește complet. Pe web: `pages/WatchPartyPage.tsx`. De decis dacă intră în scop; auditul vechi lăsa întrebarea deschisă.
10. **Raportare și blocare recenzie pe web.** Există doar pe iOS (`ContentDetailView.swift:236–275`). Moderarea e asimetrică: pe web nu se poate raporta nimic.
11. **Filtre de catalog pe iOS.** Lipsesc `collection`, `tag`, `badge` și `sort` (`APIClient.swift:102`). Pe web: `lib/storefront.ts` (`getCatalogPage`).
12. **Meniul de header pe iOS.** `public/menus/header` nu e citit; iOS citește doar footer-ul (`APIClient.swift:124`).
13. **Cache `home-version` pe iOS.** iOS reîncarcă tot home-ul la fiecare deschidere; web-ul verifică întâi versiunea (`lib/storefront.ts:633`).

### ⚪ P4: backend gata, nefolosit de niciun client

14. **PIN parental.** `profiles/{p}/parental/*`; componenta web `ParentalPinModal.tsx` e orfană.
15. **Cupoane.** `coupons/preview`; componenta web `CouponField.tsx` e orfană.
16. **Deblocare utilizator** (`DELETE users/{u}/block`): niciun client, deci blocarea e ireversibilă pentru utilizator.
17. **Card implicit** (`POST wallet/cards/{card}/default`): web-ul nu îl apelează.
18. **`tracking/heartbeat`** și **`public/content/{slug}/premiere`**: neapelate.
19. **Curățenie pe web:** `TrailerAutoplay.tsx` și `LanguageSwitcher.tsx` sunt orfane.

### Observații laterale

- **Declarația de confidențialitate iOS.** `film.md-ios/Filmoteca/PrivacyInfo.xcprivacy` declară scopul „Analytics”, dar aplicația nu are SDK de analytics. De verificat dacă se referă la tracking-ul propriu de vizionare (caz în care e corect) sau dacă trebuie scos.
- **Mesaje de eroare.** Pe iOS, erorile serverului sunt traduse printr-un tabel fix (`APIClient.swift:20`). Mesajele noi de pe server, de exemplu „Acest conținut nu este disponibil în țara ta.”, rămân în română pentru utilizatorii ru/en.
