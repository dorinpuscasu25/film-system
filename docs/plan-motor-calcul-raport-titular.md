# Plan concret: motorul de calcul și raportul titularului, conform cerințelor clientului

**Data:** 27.11.2026
**Bază:**
- specificația clientului (motor de calcul financiar și raportare)
- `FILMOTECA_Schema_de_Recuperare.xlsx`
- Excelul validat intern `DEMO-raport-titular-noiembrie-2026-v2-cu-formule.xlsx` (30 din 30 de teste trecute)
- analiza `raport-titular-motor-calcul-analiza.md`
- auditul codului: API (film.md-admin-api), panoul admin (film.md-admin), site-ul public (film.md-client)

---

## 1. Concluzia auditului

**Ce e solid:**
- **Fiecare cumpărare devine o „vânzare de raportare”** (`reporting_sales`). Vânzarea păstrează cota și profilul fiscal valabile la data ei.
- **Se știe din ce bani a fost plătit filmul:** bonus, App Store sau bani proprii (`wallet_funding_lots`).
- **Titularul vede doar filmele lui**, iar datele personale ale spectatorilor nu apar în raport.

**Ce trebuie schimbat** e regula de calcul, plus trei lucruri care lipsesc complet:
- închiderea lunii;
- regularizările;
- evidența plăților către titulari.

Site-ul public se schimbă foarte puțin. Cea mai mare parte e în **API** și în **admin**.

## 2. Constatările auditului, pe componente

### 2.1 API: datele

| # | Constatare | Unde | Gravitate |
|---|---|---|---|
| A1 | **Datele fiscale sunt în două locuri:** `content_creators` (`is_vat_payer`, `idno`, `iban`, `vat_code`) și `creator_fiscal_profiles` (`is_vat_registered`, `tax_identifier`, `iban`). Pagina „Titulari” editează primele, calculul le folosește pe celelalte. Pot ajunge să nu coincidă. | migrații `2026_11_13…`, `2026_08_30…` | Mare |
| A2 | **Statutul TVA e doar da/nu.** Nu există „Neaplicabil”, nici „necompletat”. | `creator_fiscal_profiles.is_vat_registered` | Mare |
| A3 | **Lipsește câmpul „TVA deductibilă pentru agregator”.** De aceea scenariul D nu poate fi calculat. | — | Mare |
| A4 | **Pragul de plată e fix în cod** (`MIN_PAYOUT = 1000`), nu se poate seta per titular. | `RightsReportingService` | Medie |
| A5 | **Codul titularului (T0001) lipsește.** Contractul nu are modele de exploatare. | — | Mică |
| A6 | **Pe tranzacție nu se păstrează toți pașii** (BF, TVA exclusă, TVAt, TVAd, rezultatul agregatorului, statutul decontării, validarea). Unele valori sunt doar în snapshot JSON. | `reporting_sales`, `reporting_sale_allocations` | Mare |
| A7 | **Nu există tabele pentru** perioade închise, regularizări, plăți către titulari sau facturi primite de la titulari. | — | Mare |
| A8 | **`creator_monthly_statements`** e un model vechi, în USD (costuri și profit). Nu are legătură cu cap. 6. | `CreatorMonthlyStatement` | Mică (de scos) |
| A9 | **Un singur titular per film în atribuiri** (`content_creator_assignments` unic pe film), dar contractele permit mai mulți titulari pe același film. Regulile se contrazic. | migrația `2026_11_13…` | Medie (Î12) |

### 2.2 API: calculul

| # | Constatare | Gravitate |
|---|---|---|
| C1 | **Scenariul D lipsește** (plătitor TVA cu TVA nedeductibilă). Orice plătitor e tratat ca scenariul A. | Mare |
| C2 | **Profil fiscal lipsă:** calculul presupune titular neplătitor de TVA și calculează totuși suma. Contrar TEST 6. | Mare |
| C3 | **Titular nerezident:** primește formulele rezidenților. | Mare |
| C4 | **Cotă TVA a facturii lipsă:** se pune automat 20%. | Medie |
| C5 | **Calcule în virgulă mobilă** (`float`), cu `round` la fiecare pas. Specificația cere aritmetică zecimală. | Medie |
| C6 | **TVA deductibilă și rezultatul agregatorului nu se calculează.** `platform_vat` = TVAc − TVAt e o aproximare. | Medie |
| C7 | **App Store:** comisionul e estimat (30% + 3% conversie, din setări), nu cel efectiv din raportul Apple. | Mare (Î4) |
| C8 | **Returul cumpărării** (`markReturned`) modifică vânzarea originală, chiar dacă luna e deja raportată. | Mare |
| C9 | **Sincronizarea la 5 minute** (`reporting:sync`) și `reporting:rebuild-funding --all-sales` pot recalcula vânzări vechi. Niciuna nu respectă lunile închise. | Mare |
| C10 | **Apple returnează banii unui pachet deja cheltuit pe filme:** se scrie doar un avertisment în log. Vânzarea filmului nu se regularizează. | Medie (Î6) |
| C11 | **Țara necunoscută („XX”) e tratată ca export,** cu TVA 0. | Mare (Î9) |
| C12 | **Dovada exportului e doar declarația** spectatorului și adresa de facturare. Țara după IP nu se salvează la cumpărare, deși serviciul de geolocalizare există. | Medie |
| C13 | **Bonusul e consumat primul** (ordinea: bonus → App Store → bani proprii), deci titularul primește mai puțin. | Mare (Î3) |

### 2.3 API: rapoarte și exporturi

| # | Constatare |
|---|---|
| R1 | **Trei calcule de raport diferite:** `financeReport` (folosit în admin), `commercialReport` (art. 6.27, nefolosit de interfață) și `exportRows` (exportul vechi de server). De aici au venit cifrele diferite din DEMO v1. |
| R2 | **Exportul vechi „reporting-holder”** (PDF cu diacritice stricate) încă poate fi apelat prin API. |
| R3 | **Nu există sold reportat, plăți efectuate și disponibil după prag.** `carried_over` e mereu gol. |
| R4 | **Termenele nu sunt automatizate:** raport până pe 8, plată până pe 20, notificare către titular. |

### 2.4 Panoul admin

| # | Constatare | Fișier |
|---|---|---|
| U1 | **Formularul „Titular nou” și „Profil fiscal” are valori presetate:** PF, reținere 12% pornită, neplătitor TVA, cotă 20%. Asta înseamnă exact „a presupune statutul fiscal”, ce interzice specificația. | `pages/Reporting.tsx` (dialogurile Onboard și Configuration) |
| U2 | **Rezidența e un câmp liber de 2 litere,** fără efect. | `pages/Reporting.tsx` |
| U3 | **Pagina „Titulari” editează alt set de date fiscale** decât cel folosit în calcul (vezi A1). | `pages/ContentCreators.tsx` |
| U4 | **Lista tranzacțiilor e limitată la 100 de rânduri.** Starea are doar două valori: „Calculat” / „De verificat”. | `pages/Reporting.tsx` |
| U5 | **Cardul „Taxe / rețineri” adună TVA cu impozitul reținut.** Sunt lucruri diferite. | `pages/Reporting.tsx` |
| U6 | **Lipsesc pagini pentru:** decontări (sold, plăți, facturi), închiderea lunii, tranzacții nevalidate. | — |
| U7 | **PDF-ul și Excelul titularului** (`financeReport.ts`) au designul bun, dar Excelul are doar valori, fără formule, iar cifrele vin din calculul vechi. | `lib/financeReport.ts` |

### 2.5 Site-ul public (film.md-client)

| # | Constatare | Fișier |
|---|---|---|
| S1 | **La cumpărare spectatorul alege doar „Moldova” / „în afara Moldovei”,** fără țară. Ajunge pentru TVA doar dacă clientul acceptă declarația ca dovadă. | `components/AccessLocationStep.tsx` |
| S2 | **Altceva nu trebuie schimbat pe site pentru raport.** Dacă clientul decide să se consume întâi banii (Î3), schimbarea e doar în API. | — |

## 3. Ce trebuie decis înainte (blocante)

Fără aceste răspunsuri nu se poate termina motorul. Lista completă e în analiză, secțiunea 6.

| Întrebare | Blochează |
|---|---|
| **Î3** Ordinea de consum: bonus întâi sau bani întâi? | Faza 2 (consumul creditelor) |
| **Î4** App Store: comision efectiv din raportul Apple; V în credite sau în bani reali; baza TVA | Faza 5 |
| **Î9** Țară necunoscută: export, intern sau NEVALIDAT; ce dovadă e acceptată | Fazele 2 și 6 |
| **Î10** Retur într-o lună închisă: regularizare negativă în luna curentă | Faza 3 |
| **Î12** Film cu mai mulți titulari, cu statut fiscal diferit | Faza 1 (modelul de date) |
| **Î1, Î2, Î6, Î7, Î8, Î13, Î14, Î15** Bonus și TVA, momentul TVA, comisioane nerecuperabile, rotunjire, scenariul D, prag față de sume în curs, plăți cu tranzacții nevalidate, cote TVA | Faza 2 (parametri: se pot implementa configurabil și fixa la răspuns) |

**Ce poate începe imediat** (nu depinde de răspunsuri): faza 1 (fără Î12), faza 2 cu parametrii configurabili, faza 3 (fără regula finală de la Î10) și faza 4.

## 4. Planul pe faze

Mărime: **S** ≈ o zi, **M** ≈ 2–3 zile, **L** ≈ 4–5 zile de lucru.

### Faza 1. Date corecte despre titulari și contracte (M)

**API:**
1. **Profilul fiscal devine singura sursă** a datelor fiscale (cu istoric). Câmpurile fiscale din `content_creators` devin doar afișare, sincronizate din profilul valabil (rezolvă A1).
2. **Câmpuri noi în `creator_fiscal_profiles`** (migrație):
   - `vat_status`: payer / non_payer / not_applicable / **null = necompletat**; înlocuiește `is_vat_registered`;
   - `invoice_vat_rate`, cota TVA a facturii titularului, **fără valoare implicită**;
   - `vat_deductible_for_aggregator` (DA / NU / null);
   - `min_payout_amount`, implicit 1.000.
3. **`content_creators.code`** (T0001, generat automat). În contract: `exploitation_models` (listă).
4. **Validare la salvare:**
   - PF + plătitor TVA → refuz;
   - „deductibilă = DA” fără „plătitor” → refuz;
   - plătitor TVA fără cota facturii → refuz;
   - rezidență ≠ MD → profilul se salvează cu nota „regim nerezident nevalidat”.
5. **Migrarea datelor existente:**
   - `is_vat_registered = true` → payer;
   - false + PJ → **null (necompletat)**, pentru că nu presupunem;
   - PF → not_applicable.
   - Adminul completează ce lipsește.

**Admin:**
1. **Formularele profilului fiscal** (dialogul „Titular nou” și „Profil fiscal”):
   - fără valori presetate;
   - statut TVA cu 3 opțiuni + câmpul „TVA deductibilă pentru agregator”;
   - rezidență din listă de țări;
   - prag de plată.
2. **Pagina „Titulari”** afișează datele fiscale din profil, doar pentru citire, cu link „schimbă profilul fiscal”.
3. **Cardul fiecărui titular** arată clar ce lipsește. Exemplu: „Statut TVA necompletat → vânzările lui nu se plătesc”.

**Gata când:** fiecare titular are statutul complet sau e marcat vizibil ca „necompletat”, și nu există două surse de date fiscale.

### Faza 2. Motorul de calcul unic (L)

**API:**
1. **O clasă nouă `HolderRemunerationCalculator`,** cu o funcție pură pe tranzacție, care implementează exact formulele din foaia „Calcul tranzacții”: V, D, BF, TVAc, TVA exclusă, BR, RT, TVAt, TVAd, IR, ST, RA și rezultatul agregatorului. Folosește aritmetică zecimală (`brick/math`) și rotunjire „jumătate în sus” la 2 zecimale după fiecare înmulțire sau împărțire.
2. **Validarea înaintea calculului,** exact ca în coloana AC din Excel:
   - motive posibile: date fiscale lipsă, nerezident, regim neacoperit, regim vânzare lipsă, bonus + rambursare > preț;
   - o vânzare nevalidată primește `calculation_status = unvalidated` + motivul, iar sumele de plată rămân 0.
3. **Câmpuri noi pe vânzare și pe alocarea titularului:**
   - P, B, R, V;
   - D defalcat în: comision magazin, conversie, alte deduceri;
   - BF, cota TVA, TVAc, TVA exclusă, BR, CT, RT, cota TVA a facturii, TVAt, TVAd, cota IR, IR, ST, RA, rezultat agregator;
   - clasificarea fiscală (RM / EXPORT) + dovada: declarație, țara de facturare, țara după IP;
   - statutul decontării;
   - motivul validării.
4. **Parametri configurabili** (versionați, cu dată de aplicare), folosiți până vin răspunsurile:
   - bonus inclus în BF: DA/NU (Î1);
   - tratamentul țării necunoscute (Î9);
   - ordinea de consum a creditelor (Î3).
5. **`capturePurchase` și `applyAllocations` folosesc noul calculator.** `financeReport`, `commercialReport` și `exportRows` citesc **aceleași câmpuri**, nu mai recalculează nimic. Se elimină codul de calcul duplicat (R1).
6. **Teste automate:** toate cele 14 rânduri de test din foaia „Teste fiscale”, testul pragului și reconcilierea, cu exact aceleași valori.
7. **Datele existente:** toate vânzările de până acum se recalculează o singură dată cu motorul nou, **înainte de primul raport oficial**. Încă nu s-a închis nicio lună, deci nu se încalcă regula „rapoartele închise nu se modifică”.

**Gata când:** testele dau aceleași cifre ca Excelul, iar o vânzare a unui titular cu date lipsă apare „NEVALIDAT”, nu calculată.

### Faza 3. Luna închisă, regularizări, decontări (L)

**API:**
1. **Tabelul `reporting_periods`** (lună, stare open / closed, închis de, când). Închiderea îngheață vânzările lunii: nicio recalculare, nici din `reporting:sync`, nici din `rebuild-funding` (rezolvă C9).
2. **Tabelul `reporting_adjustments`** (regularizări):
   - **retur de film:** pentru o lună deschisă, se trece pe zero ca acum; pentru o lună închisă, se creează în luna curentă un rând negativ cu aceleași componente (−P, −TVAc, −BR, −RT, −IR, −ST) (rezolvă C8);
   - **Apple returnează un pachet deja cheltuit** (C10): regularizare după regula de la Î6.
3. **Registrul de plăți către titulari** (`holder_payouts`): titular, perioadă, sumă, dată, document fiscal primit (factură sau act de cesiune), referința plății.
4. **Calculul decontării per titular și lună,** ca în foaia „Titulari”:
   - sold precedent + ST validat curent ± regularizări − plăți;
   - minus sumele în curs de decontare;
   - prag (sau contract încetat);
   - disponibil, sold reportat.
5. **TVA deductibilă:** „estimată” până la primirea facturii titularului, „efectivă” după (§16.18).

**Admin:**
1. **Pagina nouă „Decontări titulari”:**
   - pe fiecare titular: sold, curent, în curs, disponibil, reportat;
   - butonul „Marchează plătit”, cu dată, sumă și referință;
   - bifa „factură primită”.
2. **Butonul „Închide luna”** (cu confirmare și verificare că nu există tranzacții nevalidate) și lista lunilor închise.
3. **Lista „Tranzacții nevalidate”,** cu motivul și link spre titularul de completat.

**Gata când:** returul dintr-o lună închisă nu schimbă raportul acelei luni, iar soldul și pragul ies ca în TEST 5.

### Faza 4. Rapoartele (M)

**Admin (PDF și pagina din admin, design păstrat):**
1. **Prima pagină:** cod titular, tip, rezidență, statut TVA (+ deductibilitate), perioada, moneda, starea calculului.
2. **Indicatorii din §14.2,** inclusiv „Suma disponibilă pentru plată” și „Sold reportat”.
3. **„De la vânzări la remunerația ta”** în cei 13 pași din §14.3, cu TVA colectată (informativ) separată de TVA exclusă.
4. **„Pe filme”** cu coloanele din §14.4. **„Situația decontărilor”** (§14.5).
5. **Cardul „Taxe / rețineri”** se separă în TVA și impozit reținut (U5). Lista tranzacțiilor primește paginare în loc de limita de 100 (U4).

**Excelul titularului** (generat în admin, cu exceljs):
- Aceeași structură ca Excelul DEMO v2 (10 foi), cu **formule**. Datele de intrare vin din API.
- O coloană în plus, „Valoare sistem”, la fiecare rezultat, cu o verificare care arată imediat orice diferență între formula Excel și backend.

**API:**
- Se șterge exportul vechi `reporting-holder` (R2) și modelul `creator_monthly_statements` (A8).

**Gata când:** PDF-ul, pagina din admin și Excelul arată aceleași cifre pentru aceeași lună, iar verificările din Excel sunt toate „OK”.

### Faza 5. App Store: comision efectiv și decontare (M, după Î4)

**API:**
1. **Importul raportului financiar lunar Apple** (Financial Report / Sales and Trends, CSV din App Store Connect, sau prin API): comisionul real, cursul și data plății.
2. **Atribuirea pe tranzacții:** comisionul efectiv se distribuie proporțional pe vânzările plătite din pachetele acelei luni. Vânzările trec din „estimat / în curs de decontare” în „decontat”. Diferența față de estimare intră ca regularizare, dacă luna e închisă.
3. **Google Play:** aceeași structură, când apare aplicația Android.

**Admin:**
- Pagina „Import raport Apple”, cu încărcare de fișier și rezumatul potrivirilor.

**Gata când:** nicio vânzare App Store dintr-o lună decontată de Apple nu mai are comision estimat.

### Faza 6. Dovada locului de livrare (S, după Î9)

**API:**
- La cumpărare se salvează și țara după IP (`IpGeoLocationService`), alături de declarația spectatorului și țara de facturare.
- Clasificarea RM / EXPORT respectă regula aleasă la Î9. Dovezile rămân pe tranzacție.

**Site (film.md-client):**
- Doar dacă clientul cere: în `AccessLocationStep.tsx`, la „în afara Moldovei”, se alege și țara.

### Faza 7. Termene și notificări (S)

- **Până pe 8:** raportul lunii precedente e generat automat, iar titularul primește email cu link spre raport.
- **Alertă internă înainte de 20:** lista titularilor cu sumă disponibilă și documente lipsă.

### Faza 8. Validare cu clientul și lansare (M)

1. **Pe staging,** cu datele reale ale unei luni: exportăm Excelul din sistem și verificăm că toate verificările sunt „OK” și că nu există diferențe între sistem și formule.
2. **Clientul și contabilul** verifică raportul pentru 2–3 titulari reali, cu statut diferit.
3. **Se completează datele fiscale** ale tuturor titularilor reali (fără ele, vânzările lor rămân nevalidate).
4. **Se închide prima lună oficială.** De aici încolo se aplică regula „fără modificări retroactive”.

## 5. Ordinea recomandată și dependențele

```
Răspunsuri client (Î1–Î16) ──────────────┐
                                          ▼
Faza 1 (date) → Faza 2 (motor) → Faza 3 (lună închisă, decontări) → Faza 4 (rapoarte) → Faza 8 (validare)
                                   ▲                                   ▲
                          Faza 6 (Î9)                         Faza 5 (Î4, App Store)
                                                              Faza 7 (termene)
```

- **Prima livrare utilă clientului** (fazele 1, 2, 4): raportul calculat corect pentru toate cele 6 scenarii, cu Excel cu formule. Total aproximativ: M + L + M.
- **Livrarea completă** (+ fazele 3, 5, 6, 7, 8): sold, prag, plăți, luni închise, App Store efectiv.

## 6. Cine ce face

| Cine | Ce |
|---|---|
| **Clientul / contabilul** | Răspunde la Î1–Î16; validează Excelul DEMO v2; confirmă datele fiscale ale fiecărui titular; dă acces la rapoartele financiare Apple (App Store Connect). |
| **Tu (admin Filmoteca)** | Completezi statutul fiscal al titularilor după faza 1; închizi lunar luna; marchezi plățile; încarci raportul Apple. |
| **Noi (dezvoltare)** | Fazele 1–7, testele automate, migrarea datelor, deploy pe staging și producție. |

## 7. Riscuri

- **Titulari reali cu date incomplete:** după faza 2, vânzările lor apar „NEVALIDAT” și nu se plătesc până la completare. Așa cere specificația, dar trebuie anunțat dinainte.
- **Recalcularea istoricului (faza 2):** cifrele din rapoartele deja trimise informal (de exemplu DEMO v1) se vor schimba. Recalcularea se face o singură dată, înainte de prima lună închisă.
- **App Store:** până la importul raportului Apple, sumele rămân „în curs de decontare”, cu comision estimat. Titularii le văd separat și nu le primesc până la decontare.

---

## 8. Stare implementare (27.11.2026)

**Toate fazele 1–7 sunt implementate.** Nimic nu e comis sau livrat încă.

Ce s-a verificat:
- Motorul nou dă exact valorile din specificație. Testele automate acoperă cele 6 scenarii, scenariul D, TEST 1–6 și exemplul din §15.
- Datele DEMO trecute prin sistem dau aceleași cifre ca Excelul validat: T0001 cuvenit 270,28, disponibil 1.148,80, reportat 41,48 · T0002 130,42 · T0003 119,12 · T0004 nevalidat.
- Excelul generat din admin pe aceste date: 0 erori de formulă, 29/29 teste trecute, fiecare rând identic cu valoarea din sistem.
- Exemple: `exemple-raport-titular/DEMO-raport-titular-noiembrie-2026-v3-din-sistem.pdf` și `.xlsx`.

| Fază | Ce s-a făcut | Unde |
|---|---|---|
| **1. Date fiscale** | Statut TVA plătitor / neplătitor / neaplicabil / **necompletat**; „TVA deductibilă pentru Filmoteca”; cotă TVA factură fără valoare implicită; prag de plată per titular; cod titular T0001; modele de exploatare în contract; formulare fără valori presetate; diagnostic „statut TVA necompletat” și „nerezident” | migrația `2026_11_27_100000_…`, `App\Support\FiscalStatus`, `Reporting.tsx`, `ContentCreators.tsx`, `FiscalStatusFields.tsx` |
| **2. Motor unic** | `HolderRemunerationCalculator` (aritmetică zecimală, formulele din coloanele A–AB); validare NEVALIDAT; toți pașii salvați pe vânzare și pe titular; reguli configurabile: bonus în baza TVA, țară necunoscută, ordinea de consum a creditelor | `app/Services/Reporting/HolderRemunerationCalculator.php`, migrația `2026_11_27_110000_…` |
| **3. Lună închisă, decontări** | Închiderea lunii (vânzările se îngheață); regularizări (retur după închidere, decontare Apple); registru de plăți; sold, prag, sume în curs, disponibil, reportat; tab-ul „Decontări” în admin | `HolderSettlementService`, `ReportingSettlementController`, `pages/reporting/Settlements.tsx` |
| **4. Rapoarte** | PDF: datele fiscale ale titularului, cei 13 pași, situația decontărilor, regularizări, canale, filme. Excel: cele 10 foi cu formule + coloanele „valoare sistem”. Butonul „Excel titulari (formule)” în admin. Exportul vechi de server e scos. | `lib/financeReport.ts`, `lib/holderReportWorkbook.ts` |
| **5. App Store** | Importul raportului financiar Apple + suma primită în MDL → comisionul efectiv și decontarea pe pachete; recalculare (lună deschisă) sau regularizare (lună închisă) | `AppleSettlementService`, cardul „Decontare Apple” din „Decontări” |
| **6. Dovada exportului** | La cumpărare se salvează și țara după IP; dovezile (declarație, țara de facturare, țara IP) rămân pe vânzare | `StorefrontPurchaseService`, `delivery_evidence` |
| **7. Termene** | Pe 5 ale lunii: email către fiecare titular că raportul e gata. Pe 15: alertă către echipă cu plățile de făcut până pe 20 | `reporting:send-monthly-reports`, `reporting:payouts-due` |

### Pași la deploy

1. **API:** deploy + `php artisan migrate`.
2. **Recalcularea vânzărilor existente** cu motorul nou (o singură dată, înainte de prima lună închisă):
   - întâi `php artisan reporting:recalculate-open --dry-run`, apoi fără `--dry-run`.
3. **Admin:** deploy.
4. **Completarea datelor fiscale** pentru fiecare titular în Raportare → Contracte & fiscal: statut TVA, TVA deductibilă (DA/NU) pentru plătitori, cota TVA din factură, rezidența. Până atunci vânzările lor apar „NEVALIDAT”. După completare se recalculează automat în maximum 5 minute.
5. **`.env`:** `REPORTING_ALERT_EMAILS` (alerta de plăți; dacă lipsește, se folosește `PAYMENTS_ALERT_EMAILS`) și `ADMIN_FRONTEND_URL` (linkul din emailul către titulari).
6. **Regulile** din Raportare → Reguli fiscale rămân ca până acum până răspunde clientul:
   - țara necunoscută = export (Î9);
   - bonusul nu intră în baza TVA (Î1);
   - întâi bonusul, apoi banii (Î3).
7. **Lunar:**
   - verifici luna în „Decontări” și o închizi;
   - importi raportul financiar Apple al lunii;
   - marchezi plățile și facturile primite.

### Ce depinde încă de client

- **Î1–Î16 din analiză.** Regulile care depind de răspunsuri sunt configurabile și se schimbă din admin, fără cod.
- **Î12 (mai mulți titulari pe film)** rămâne de stabilit. Azi sistemul permite un singur titular per film.
- **Î4 (App Store):** în V contează creditele, 1 credit = 1 MDL, iar diferența până la banii primiți de la Apple intră în deduceri (comision efectiv + conversie). Varianta trebuie confirmată.
