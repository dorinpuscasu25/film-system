# Audit: plăți, rapoarte, sursa banilor, retururi

_Data: 24.11.2026. Bazat pe codul din `film.md-admin-api`, `film.md-client`, `film.md-admin` (inclusiv modificările necomise pentru Victoriabank)._

Legendă prioritate: **P0** blochează lansarea / bani greșiți · **P1** necesar înainte de producție · **P2** îmbunătățire.

---

## 1. Plăți — ce mai trebuie

### Stare pe canale

| Canal | Stare cod | Stare bancă / config | Ce lipsește |
|---|---|---|---|
| Card Victoriabank (CyberSource, Unified Checkout) | ✅ testat pe sandbox real (plată 200 MDL, 3DS) | cont `film_test001`, cheie REST, UC publicat, Look & feel | redeploy backend cu fix-ul de status/ECI; certificare; producție |
| Google Pay / Apple Pay (prin UC) | ✅ acceptă criptograma (configurabil) | ❌ neactivate de bancă pe MID; Apple Pay cere certificat de domeniu | activare bancă, `CYBERSOURCE_PAYMENT_TYPES`, test T-14/T-15 |
| MIA (QR instant) | ✅ testat cu mock-uri | ❌ fără credențiale | user/parolă, IBAN, înregistrare `/api/signals`, test cu simulatorul băncii |
| pay.filmoteca.md (vechi) | rămâne pentru istoric | serviciul nu mai merge | dezactivat după trecerea pe CyberSource; refund-urile vechi doar manual (vezi §4) |
| Apple IAP (iOS) | neschimbat | — | — |

### De făcut

- **P0 — Commit + deploy** al modificărilor de plăți (nimic nu e comis). Inclusiv `packages/victoriabank-cybersource-sdk`, `composer.lock`, migrarea `2026_11_18_100000`.
- **P0 — Producție card**: transportul oficial `cybersource/rest-client-php` cu **MLE** (clientul folosit acum refuză `production`), chei noi de producție (cheia de test a fost scrisă în chat — regenerați-o), `CYBERSOURCE_ENVIRONMENT=production`.
- **P1 — Certificare Victoriabank**: fișa simulatorului cu verdict PREGĂTIT + pachetul de dovezi (Request ID-uri pentru T-UC-03 plată card, T-UC-04 plată + void, T-14/T-15 portofele). De confirmat cu banca: certificare doar pe scenariul A (simulatorul cere și T-01/T-13 pentru card salvat, pe care nu le folosim).
- **P1 — Webhook CyberSource**: abonare în Business Center la `https://<api>/api/v1/webhooks/cybersource` + cheia de semnătură + cheia privată MLE (`CYBERSOURCE_WEBHOOK_*`). Fără el plățile se confirmă tot (browser + polling la 1 min), doar mai lent când clientul închide pagina.
- **P1 — Alerte**: nu există. Ghidul cere alertă pentru plăți rămase „în confirmare” > 10 min și pentru eliberări eșuate (log `critical` „could not be released — needs manual void/reversal”). Propunere: comandă `payments:health` în scheduler care trimite email/Telegram adminilor.
- **P1 — Buton „Verifică la bancă”** în admin pe un top-up (forțează `refreshStatus`), ca suportul să nu aștepte cron-ul.
- **P1 — CSP** pe web (`testup/up.cybersource.com`, `centinelapi.cardinalcommerce.com`, domeniile Google/Apple Pay) — recomandat de bancă; acum site-ul nu are CSP deloc.
- **P2 — Reconciliere zilnică cu banca**: comparație automată a plăților noastre cu raportul CyberSource (Transaction Search / Payment Batch Detail) și cu `GET /api/v1/reconciliation/transactions` la MIA; diferențele într-un raport.
- **P2 — Chitanță / confirmare pe email** după suplinire (acum nu se trimite nimic). De verificat cu contabilul dacă e nevoie de bon fiscal / factură pentru suplinire.
- **P2 — TV**: în loc de QR spre pagina web, QR MIA direct pe ecran.

---

## 2. Rapoarte — ce există și ce e greșit

### Ce există

| Raport | Unde | Ce conține | Format |
|---|---|---|---|
| **Plăți și refunduri** | Admin → Billing (`/admin/payments/top-ups`) | ultimele 100 top-up-uri, status, refundabil, refund | ecran |
| **Contabilitate** | Admin → Billing → Contabilitate (`AccountingLedgerService`) | intrări (top-up plătite) și ieșiri (refund-uri reușite), filtre perioadă / țară / regiune / piață / status, totaluri brut/refund/net | ecran + export CSV/XLSX (scope `accounting`) |
| **Export facturare** | scope `billing` | tranzacții portofel + costuri video lunare + extrase creatori | CSV/XLSX |
| **Raport financiar** | `FinanceReportController` (admin îl transformă în Excel/PDF) | sumar top-up-uri + costuri Bunny/DRM pe lună | Excel/PDF în frontend |
| **Raportare drepturi** | `RightsReportingService` | vânzări pe film, alocări pe deținători, comisioane App Store, extrase deținători, raport comercial | ecran + export (`reporting-accounting`, `reporting-holder`) |
| **Extrase creatori** | scope `creator-statements` | venit/cost/payout pe creator pe lună | CSV/XLSX |
| **Export platformă / reclame** | scope `full-platform`, `ads-campaign` | catalog, campanii | CSV/XLSX |

### Probleme găsite

- **P0 — Raportul financiar numără greșit refund-urile** (`FinanceReportController::topUps`): `refunded_amount` = suma top-up-urilor cu status `refunded` (rambursate **integral**); refund-urile **parțiale** nu apar deloc, iar data folosită e a plății, nu a refund-ului. Corect: suma din `payment_refunds` cu `status=succeeded` și `processed_at` în perioadă.
- **P0 — Exportul „billing” e incomplet**: ia doar **200** de tranzacții și ignoră perioada aleasă (calculează „ultimele N zile de azi”). Pentru contabilitate trebuie toată perioada `from`–`to`, fără limită.
- **P1 — Registrul contabil nu spune prin ce canal au venit banii**: rândurile au doar ID-urile providerului. Lipsesc coloanele `canal` (Card Victoriabank / MIA / Apple Pay / Google Pay / Card MAIB vechi), `rețea` (Visa/Mastercard), `card` (ultimele 4 cifre), `ID tranzacție bancă`, `RRN`. Fără ele nu se poate reconcilia cu extrasul băncii pe canale.
- **P1 — Banii din App Store lipsesc din registrul contabil**: registrul citește doar `payment_top_ups`; pachetele Apple IAP (`apple_iap_transactions`) nu apar. Ar trebui incluse ca intrări separate (canal „App Store”, valoare estimată, plătite de Apple lunar).
- **P1 — Raportarea drepturilor etichetează tot ce nu e Apple/promo ca `card_maib`** (`RightsReportingService::paymentMethodLabel`). După trecerea pe Victoriabank eticheta e falsă; trebuie derivată din top-up-ul care a finanțat vânzarea (lotul de finanțare → `provider`/`payment_method`).
- **P2 — Totaluri pe canale** (card / MIA / portofele / App Store) în sumarul contabil și în raportul financiar.

---

## 3. Tranzacții — de unde vin banii

### Ce se vede acum

- **Clientul** (Portofel → istoric) vede descrierea tehnică în engleză: „Wallet top-up via victoriabank.cybersource” / „…victoriabank.mia” / „…pay.filmoteca.md”. Pentru pachetele App Store și bonusuri, descrierile proprii.
- **Admin → Plăți și refunduri**: eticheta „Card · Victoriabank”, „MIA · QR”, „Card · Pay.Filmoteca”. **Nu** distinge Apple Pay / Google Pay, nici Visa/Mastercard, nici ultimele 4 cifre.
- **Admin → Tranzacții portofel**: doar „sursa de finanțare” (`own` / `apple` / `platform`), adică bani proprii / App Store / bonus.
- Datele există parțial: la CyberSource salvăm în `raw_details` `wallet` (apple_pay / google_pay), `brand`, `payment_solution`; numărul mascat al cardului îl dă tranzacția (`paymentInformation.card.suffix`) dar nu îl salvăm.

### Ce propun (P1)

Un singur câmp **`channel`** pe fiecare top-up și pe creditul din portofel, calculat la confirmare:

| `channel` | Când | Etichetă client (RO) |
|---|---|---|
| `card` | CyberSource, fără portofel | Card Visa •••• 2701 |
| `apple_pay` | `paymentSolution` 001 | Apple Pay |
| `google_pay` | `paymentSolution` 012 | Google Pay |
| `mia` | MIA QR | MIA – plată instant |
| `card_legacy` | pay.filmoteca.md (MAIB) | Card (MAIB) |
| `app_store` | Apple IAP | App Store |
| `bonus` | credit promoțional | Bonus |

Plus `card_brand` și `card_last4` (doar ultimele 4 cifre — permis PCI). Apoi:
- descriere localizată (RO/RU/EN) în istoricul clientului;
- coloane „Canal”, „Card” în Admin → Plăți, Tranzacții, Contabilitate și în exporturi;
- filtru pe canal în Contabilitate;
- migrare de date: top-up-urile existente primesc `card_legacy` / `mia` / `card` după `provider`.

---

## 4. Logica de retur

### Ce există

| Retur | Cum | Limitări |
|---|---|---|
| **Refund top-up card Victoriabank** | Admin → Plăți → Refund → `POST /pts/v2/payments/{captureId}/refunds`; total sau parțial, de mai multe ori | maxim = min(rest neramburs din top-up, sold propriu al clientului) |
| **Refund top-up MIA** | `DELETE /api/v1/transaction/{id}` (total) sau `/partial-refund` | **o singură rambursare per plată**; după una parțială restul nu se mai poate returna prin bancă |
| **Refund top-up pay.filmoteca.md** | API pay.filmoteca (min. 20 MDL) | **serviciul nu mai funcționează** → aceste refund-uri nu mai pot fi făcute din admin |
| **Retur App Store** | automat din notificările Apple (REFUND/REVOKE) → se retrag creditele Apple | dacă clientul a cheltuit deja creditele, se retrage doar ce a rămas |
| Rezultat necunoscut (timeout / 5xx) | refund rămâne „requested”, se confirmă automat prin căutare după referință (CyberSource) sau reconciliere (MIA) | după 24h fără confirmare → „failed” (de verificat manual) |

La refund se scad creditele din bucket-ul „bani proprii” al portofelului și se consumă întâi lotul de finanțare al acelui top-up (corect pentru raportarea drepturilor). Banii deja cheltuiți pe filme **nu** pot fi returnați pe card.

### Probleme / ce lipsește

- **P0 — Refund pentru top-up-urile vechi pay.filmoteca.md**: butonul din admin va da eroare (serviciul e oprit). Trebuie o acțiune **„Înregistrează refund manual”** (suma, motiv, referința băncii/MAIB): debitează portofelul și apare în contabilitate, fără apel API.
- **P1 — Retur pentru un film cumpărat** (filmul nu rulează, cumpărare din greșeală): nu există. Propunere: admin → „Returnează achiziția” → creditele revin în portofel în **aceleași surse** din care au fost plătite (promo / App Store / proprii), accesul la film se revocă, vânzarea din raportarea drepturilor se anulează (alocări negative). Abia apoi, dacă clientul vrea banii pe card, se face refund de top-up.
- **P1 — Void în loc de refund** la card, în aceeași zi (înainte de decontare): mai ieftin și fără comision; acum facem mereu refund pe captură.
- **P1 — Chargeback / dispute** (clientul contestă la banca lui): nu sunt tratate. Minim: înregistrare manuală în admin + blocarea creditelor rămase; ideal: notificările CyberSource de chargeback prin webhook.
- **P2 — Refund-urile „requested” > 24h** → marcate „failed” automat; de adăugat în alertele de la §1.
- **P2 — MIA**: în admin, la a doua încercare de refund, mesajul spune clar că nu se poate; pentru diferență rămâne doar transfer bancar manual (de documentat procedura).

---

## Stare (24.11.2026) — ce s-a rezolvat în cod

| Punct | Stare | Unde |
|---|---|---|
| Raport financiar: refund-uri parțiale, după data refund-ului, + `net_amount` | ✅ | `FinanceReportController::topUps`, `film.md-admin/src/lib/financeReport.ts` |
| Export „billing”: toată perioada (`from`/`to`), fără limita de 200 | ✅ | `ExportGenerationService::buildBillingExport` |
| Refund manual + chargeback (și pentru pay.filmoteca.md) | ✅ | `POST /admin/payments/top-ups/{uuid}/manual-refunds`, `TopUpSettlementService::recordManualRefund`, fereastra Refund din admin |
| Canal de plată + rețea + ultimele 4 cifre | ✅ | migrare `2026_11_24_100000`, `App\Support\PaymentChannel`, client (istoric portofel), admin (Plăți, Contabilitate, Tranzacții), exporturi |
| Registru contabil: canal, tip rambursare, filtru și totaluri pe canal, App Store | ✅ | `AccountingLedgerService` (`by_channel`, `channel`, rânduri `app_store`; Sandbox nu se contabilizează) |
| Raportarea drepturilor: metoda reală (`card_victoriabank`, `apple_pay`, `google_pay`, `mia`, `card_maib`) | ✅ | `RightsReportingService::paymentMethodLabel` |
| Retur achiziție film (credite înapoi pe surse, acces revocat, vânzare anulată) | ✅ | `PurchaseReturnService`, `POST /admin/wallet-transactions/{id}/return`, buton „Returnează” în admin |
| Void în aceeași zi la refund integral (apoi refund dacă e deja decontat) | ✅ testat și pe simulatorul VB | `CyberSourcePaymentService::tryVoid` |
| Buton „Verifică la bancă” | ✅ | `POST /admin/payments/top-ups/{uuid}/recheck` |
| Alerte (`payments:health` la 10 min, email la `PAYMENTS_ALERT_EMAILS`) | ✅ | `PaymentHealthService` |
| CSP pe web | ❌ rămâne (riscă să blocheze GA/fonturi/CDN — de făcut cu `Report-Only` întâi) | — |
| Transport oficial CyberSource cu MLE (producție) | ❌ rămâne | — |
| Reconciliere zilnică cu banca, email de confirmare, TV cu MIA | ❌ P2 | — |

Teste noi: `PaymentOperationsTest` (7), `PurchaseReturnTest` (2), extinse `CyberSourceTopUpTest` (22). Notă: rolul „Admin” din seed nu are `commerce.process_refunds` — se acordă din Setări → Roluri.

## Plan de implementare propus

1. **P0** — commit + deploy; fix raport financiar (refund-uri); fix export billing (perioadă completă, fără limită); refund manual pentru pay.filmoteca.
2. **P1** — câmpul `channel` + card brand/last4 + etichete localizate + coloane și filtre în admin și exporturi; App Store în registrul contabil; eticheta din raportarea drepturilor.
3. **P1** — retur achiziție film; void în aceeași zi; buton „Verifică la bancă”; alerte.
4. **P1** — producție CyberSource (MLE, chei noi, certificare), webhook, CSP.
5. **P2** — reconciliere zilnică cu banca, email de confirmare, totaluri pe canale, TV cu MIA.
