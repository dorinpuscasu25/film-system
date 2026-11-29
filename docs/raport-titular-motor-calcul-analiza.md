# Raportul titularului: analiza motorului de calcul față de Schema de recuperare

**Data:** 26.11.2026
**Pentru:** beneficiarul Filmoteca.md și contabilitate
**Referințe:**
- FILMOTECA_Schema_de_Recuperare.xlsx
- Specificația funcțională a motorului de calcul financiar
- DEMO-raport-titular-noiembrie-2026 (v1)
- Contractul-cadru, Capitolul 6

**Livrabil:** `DEMO-raport-titular-noiembrie-2026-v2-cu-formule.xlsx`

Ce s-a făcut în această etapă:
- Am analizat algoritmul actual și l-am comparat cu schema.
- Am construit Excelul DEMO cu formule funcționale.

**Backendul nu a fost modificat.** Se modifică după ce validați formulele și răspundeți la întrebările din secțiunea 6 (§19, punctele 1–6).

---

## 1. Rezultatul pe scurt

- **Teste:** Excelul v2 reproduce exact toate valorile din specificație: cele șase scenarii, testele 1–6 și exemplul din §15. Rezultat: **30 din 30 de verificări trecute**, 0 erori de formulă (recalculat cu LibreOffice).
- **Verificare independentă:** fiecare tranzacție DEMO a fost recalculată separat, cu aritmetică zecimală. Diferențe față de Excel: **0**.
- **Motorul actual** implementează deja corect scenariile 1, 2, 3, 5 și 6. Probleme:
  1. Scenariul D (PJ plătitor TVA, cu TVA nedeductibilă) lipsește.
  2. Când lipsesc datele fiscale, sistemul presupune titular neplătitor de TVA.
  3. Comisionul App Store este estimat (30%), nu cel efectiv.
  4. Pragul de 1.000 MDL și soldul reportat sunt doar semnalate. Nu există un registru de plăți.
  5. Rambursarea unei vânzări modifică retroactiv vânzarea inițială, inclusiv într-o lună deja raportată.
  6. Calculele se fac în virgulă mobilă, cu rotunjire, nu în aritmetică zecimală.
- **Suma de 160,44 MDL din DEMO v1** era calculată ca pentru **PJ neplătitor de TVA** (scenariul 2). Raportul nu spunea însă acest lucru. Totalurile din Excel nu foloseau aceeași definiție a TVA și a rambursărilor ca PDF-ul (vezi secțiunea 2).

## 2. De ce raportul DEMO v1 nu putea fi validat (§3)

| Problema semnalată | Cauza în v1 | Ce se schimbă |
|---|---|---|
| **TVA diferită în Excel (77,18) și PDF (55,69)** | Excelul arăta TVA pe tot prețul, inclusiv pe partea plătită cu bonus și pe cumpărarea returnată. PDF-ul arăta TVA doar pe banii încasați. | O singură definiție, TVAc = BF × 20/120 pe tranzacție. Toate foile o adună pe aceeași. |
| **Rambursări diferite (29 față de 49)** | Indicatorul „Rambursări” număra banii returnați din portofel pe card, adică retur de suplinire. Fluxul număra returul cumpărării filmului. | „Rambursare” înseamnă doar R: componenta monetară returnată pentru cumpărarea filmului. |
| **Statutul TVA al Studio Demo SRL nu apare** | Raportul afișa doar „Companie (PJ)”. | Prima pagină afișează tipul, rezidența, statutul TVA și deductibilitatea. |
| **Rezidența fiscală nu apare** | Câmpul există în profilul fiscal, dar nu e afișat și nu e folosit în calcul. | Se afișează. Titularii nerezidenți primesc statutul NEVALIDAT. |
| **Baza de repartizare nu ține cont de statut** | Se diferenția doar plătitor sau neplătitor TVA. Nu exista câmp „TVA deductibilă pentru agregator”. | Câmpul nou G. Formula R din §12. |
| **Nu apar TVA deductibilă și TVA din factura titularului** | Se calculau, dar nu se afișau. | Coloanele V, W și pasul 11 din raport. |
| **Excel fără formule** | Exportul scria doar valori. | Foaia „Calcul tranzacții” cu formule. Toate totalurile sunt SUMIFS. |
| **Comision App Store fix 30%** | Estimat din setări (commission_rate = 0,30), pentru că nu avem încă raportul financiar Apple. | Coloana „Comision efectiv magazin”, per tranzacție. Vezi întrebarea Î4. |
| **Remunerație calculată și sumă de plată nu se disting** | Exista „de plătit”, dar fără sold reportat, prag sau plăți efectuate. | Secțiunea „Situația decontărilor”. |
| **Pragul de 1.000 MDL lipsește** | Doar un semnal `below_minimum`, fără reportare. | Disponibil = exigibil dacă depășește pragul, altfel reportat. |
| **Rambursările nu sunt regularizate fiscal** | Vânzarea returnată era pusă pe zero retroactiv. | Formulele aduc TVA la zero pentru partea rambursată. Pentru luni închise, vezi întrebarea Î10. |
| **Totalurile nu se reconciliază** | Totalul „Partea platformei” din foaia „Pe filme” era 0 (bug). Valorile se rotunjeau diferit în secțiuni diferite. | 12 verificări automate de reconciliere în foaia „Teste fiscale” și 6 în „Rezumat”. |

## 3. Diferențele dintre algoritmul actual și schema de recuperare

**Cod analizat:**
- `RightsReportingService::capturePurchase` / `applyAllocations` / `commercialReport`
- `WalletFundingLedger`
- `CreatorFiscalProfile`
- `CreatorContractVersion`

| # | Etapa | Algoritmul actual | Schema / specificația | Impact |
|---|---|---|---|---|
| 1 | **V = P − B − R** | Bonusul e exclus (corect). Creditele App Store sunt evaluate la prețul pachetului × cursul USD, nu 1 credit = 1 MDL. | V în MDL, din tranzacție. | Pentru App Store, V diferă de P − B − R. Vezi Î4. |
| 2 | **D, deduceri** | Comision = 30% configurabil, conversie = marjă configurabilă. Ambele sunt estimate. | Comisionul și costul **efective**, atribuite tranzacției. | Trebuie importat raportul financiar Apple / Google. |
| 3 | **Comisioane bancare** | Nu se deduc. | Nu se deduc. | ✅ Conform. |
| 4 | **TVAc** | TVA inclusă, 20% (configurabil). 0 la export. Calculată doar pe partea plătită cu bani (bonusul exclus). | TVAc = BF × cota / (1 + cota). BF se stabilește de motorul fiscal. | Formula e corectă. Excluderea bonusului din BF trebuie validată (§17.A). |
| 5 | **BR, scenariile A, B, C și export** | Plătitor TVA: V − D. Neplătitor sau PF: V − D − TVAc. Export: V − D. | La fel. | ✅ Conform pentru 1, 2, 3, 4, 5, 6. |
| 6 | **BR, scenariul D** | Nu există câmpul „TVA deductibilă”. Orice plătitor TVA e tratat ca A. | V − D − TVAc dacă TVA nu e deductibilă. | ❌ Lipsește. |
| 7 | **RT = BR × CT** | Cota din contractul valabil la data tranzacției, cu istoric. | La fel. | ✅ Conform. |
| 8 | **TVAt** | RT × cota / (1 + cota). Dacă profilul are cota 0, se folosește 20% implicit. | Cota din profilul fiscal. | ⚠️ Cota implicită ascunde lipsa datelor. Trebuie NEVALIDAT. |
| 9 | **TVAd** | Nu se calculează separat. Se presupune deductibilă întotdeauna. | TVAd = TVAt numai dacă e deductibilă. Se separă TVA estimată de TVA efectivă. | ❌ Lipsește. |
| 10 | **IR** | (RT − TVAt) × cota. | RT × 12%. | ✅ Identic la PF, unde TVAt = 0. Pentru PF plătitor TVA, care nu e scenariu standard, devine NEVALIDAT. |
| 11 | **Statut fiscal necompletat** | Calculează ca neplătitor TVA și marchează `missing_fiscal_profile`. | Nu se presupune nimic. Calculul e NEVALIDAT și nu se plătește. | ❌ Contrar TEST 6. |
| 12 | **Titular nerezident** | Aplică formulele rezidenților. | Regim separat, validat de contabilitate. | ❌ Trebuie blocat. |
| 13 | **Rambursare** | Vânzarea originală e trecută „refunded” și recalculată la 0, chiar dacă luna e închisă. | Rapoartele închise nu se modifică. Se face regularizare în luna curentă. | ❌ Contrar §16.15. |
| 14 | **Prag și sold** | `MIN_PAYOUT` = 1.000 MDL fix în cod. `carried_over` = null. Nu există registru de plăți. | Prag configurabil per titular, sold reportat, plăți efectuate, încetarea contractului. | ❌ Lipsește. |
| 15 | **În curs de decontare** | Doar App Store, dedus din „estimated”. | Toate sumele încă neîncasate de la intermediari. | ⚠️ Parțial. |
| 16 | **Precizie și rotunjire** | Valori PHP `float` cu `round(…, 2)` la fiecare pas. | Aritmetică zecimală. Regulă documentată, identică cu Excelul. | ⚠️ De trecut pe aritmetică zecimală (de exemplu brick/math). |
| 17 | **Rezultatul agregatorului** | „platform_vat” = TVAc − TVAt (aproximare). | V − D − RT − TVAc + TVAd. | ⚠️ De înlocuit. |
| 18 | **Țara livrării** | Din locația aleasă de spectator sau din adresa de facturare. „XX” (țară necunoscută, în afara RM) e tratat ca **export**, cu TVA 0. | Clasificare fiscală la nivel de tranzacție, cu justificare. | ⚠️ Vezi Î9. |

## 4. Date care lipsesc din modelul actual

**Titular (§4):**
- **Statut TVA cu trei valori și „necompletat”.** Azi e doar `is_vat_registered` da/nu, fără „Neaplicabil” și fără stare necompletată.
- **TVA deductibilă pentru agregator (DA / NU).** Lipsește.
- **Prag minim de plată per titular.** Azi e fix în cod.
- **Cod Titular ID afișabil** (de exemplu T0001). Azi există doar id-ul numeric.
- Există deja: tipul persoanei, rezidența, cota TVA, cota de reținere, IDNO/IDNP, IBAN și istoricul (`effective_from` / `effective_until`).

**Film și contract (§5):**
- Lipsesc: **modelele de exploatare autorizate**.
- Lipsește **cota agregatorului** ca valoare afișată. Se derivă din cota titularului.
- Există deja: contractul cu cotă, valabilitate, teritorii și referința contractului (`contract_reference`).

**Tranzacție (§6). Câmpuri care trebuie adăugate în `reporting_sales`:**
- Sumele P, B, R, V, D, cu D defalcat în comision magazin, conversie și alte deduceri.
- BF, TVAc, TVA exclusă, BR, RT, TVAt, TVAd, IR, ST, RA și rezultatul agregatorului.
- Clasificarea fiscală, plus țara declarată și justificarea ei.
- Statutul decontării: decontat sau în curs.
- Statutul validării.
- Suma restituită în credit promoțional.

Unele valori există deja agregat sau în snapshot (`calculation_snapshot`), dar nu ca rânduri auditabile.

**Registre noi:**
- **Plăți către titulari:** sold, plăți efectuate, documente fiscale primite.
- **Perioade închise.**
- **Regularizări.**

## 5. Cum se implementează cele șase scenarii

**Principiu:** o singură funcție de calcul pe tranzacție, cu intrările fixate la data tranzacției. Pașii:

1. **Ia datele valabile la data tranzacției:** contractul (CT) și profilul fiscal al titularului (D tip, E rezidență, F plătitor TVA, G deductibilitate, U cota TVA a facturii, X cota de reținere).
2. **Validează.** Dacă lipsește un câmp sau titularul e nerezident, apare NEVALIDAT și nu se generează rezultat final.
3. **Calculează în ordinea din §8,** cu formulele de mai jos, identice cu coloanele din foaia „Calcul tranzacții”:

| Etapa | Formula | Coloana Excel |
|---|---|---|
| Valoarea monetară netă | V = P − B − R | `L = I − J − K` |
| Deduceri admise | D = comision efectiv magazin + cost efectiv conversie + alte deduceri | `M = AK + AL + AM` |
| Baza fiscală TVA | BF = P − R − (B, dacă bonusul nu intră în baza TVA) | `N` (comutator în „Parametri fiscali”) |
| Cota TVA vânzare | 20% în RM, 0% la export | `O` |
| TVA colectată | TVAc = ROUND(BF × cota / (1 + cota); 2) | `P` |
| TVA exclusă din BR | 0 dacă PJ ∧ plătitor ∧ deductibilă, altfel TVAc | `R` (formula din §12) |
| Baza de repartizare | BR = V − D − TVA exclusă | `S` |
| Remunerația titularului | RT = ROUND(BR × CT; 2) | `T` |
| TVA factura titularului | TVAt = ROUND(RT × U / (1 + U); 2) | `V` |
| TVA deductibilă (estimată) | TVAd = TVAt dacă e deductibilă, altfel 0 | `W` |
| Impozit reținut | IR = ROUND(RT × X; 2) | `Y` |
| Suma netă cuvenită | ST = RT − IR | `Z` |
| Partea agregatorului | RA = BR − RT | `AA` |
| Rezultat agregator înainte de cheltuieli | V − D − RT − TVAc + TVAd | `AB` |

Cele șase scenarii nu sunt șase formule separate. Ies din combinația regim vânzare (RM / EXPORT) × statut titular. Scenariul D rezultă automat din G = NU.

**Rotunjire (propunere de aprobat):** 2 zecimale, jumătate în sus. Se aplică pe tranzacție, după fiecare înmulțire sau împărțire (TVAc, RT, TVAt, IR). Totalurile sunt sume ale valorilor rotunjite. Rezultatul e că pe filme, pe titulari și în rezumat totalurile coincid la ban. Backendul va folosi aceeași regulă, în aritmetică zecimală.

**Decontări:**

| Mărime | Formula |
|---|---|
| **Total acumulat** | sold precedent + ST curent (validat) − plăți efectuate |
| **Exigibil** | total acumulat − sume în curs de decontare |
| **Disponibil** | exigibil, dacă exigibil ≥ prag sau contractul a încetat, altfel 0 |
| **Sold reportat** | total acumulat − disponibil |

## 6. Întrebări și ambiguități care trebuie clarificate (§17 și altele)

Fără răspuns la acestea nu automatizăm definitiv. În DEMO am pus o soluție provizorie, marcată „DE VALIDAT”.

**Î1. Bonusul și baza TVA (§17.A).**
- Azi TVA se calculează doar pe partea plătită cu bani.
- În Excel există un comutator. Cu „DA”, bonusul intră în BF.
- Cum tratăm bonusul?

**Î2. Momentul TVA la suplinirea portofelului (§17.B).**
- Azi TVA apare la cumpărarea filmului, nu la suplinire.
- Confirmați?

**Î3. Ordinea de consum a creditelor (§17.C).**
- Azi se consumă întâi **bonusul**, apoi creditele App Store, apoi banii proprii, fiecare categorie începând cu cel mai vechi credit.
- Consecință: un spectator care are bonus și bani plătește filmul întâi din bonus, iar titularul primește mai puțin din acea cumpărare.
- Păstrăm această ordine sau consumăm întâi banii?

**Î4. App Store / Google Play (§17.D).**
- **a) Comisionul efectiv.** Îl luăm din raportul financiar lunar Apple, atribuit proporțional pe tranzacții? Până la import, tranzacțiile rămân „în curs de decontare” cu comision estimat. E acceptabil?
- **b) Valoarea în MDL.** V = prețul filmului în credite (1 credit = 1 MDL)? Sau valoarea reală încasată de la Apple pentru acele credite (preț pachet × curs)? Azi se folosește a doua variantă.
- **c) Baza TVA pentru vânzările prin App Store.** Apple acționează ca revânzător.

**Î5. Titularii nerezidenți (§17.E), de exemplu cei din România.**
- În DEMO apare NEVALIDAT, fără formulă.
- Avem nevoie de regimul validat de contabilitate: TVA, convenție fiscală, reținere.

**Î6. Comisioane nerecuperabile la rambursări și chargeback (§17.F).**
- Propunem să le suporte agregatorul, fără efect asupra titularului.
- Confirmați?

**Î7. Regula de rotunjire** din secțiunea 5.
- Aprobați rotunjirea pe tranzacție, după fiecare pas?
- Alternativa e rotunjirea doar pe totaluri. Ar produce diferențe de câțiva bani între secțiuni.

**Î8. Scenariul D (PJ plătitor TVA, cu TVA nedeductibilă).**
- §10 nu dă valori de verificare pentru el.
- Din §8.5.D, §8.7 și §8.8 rezultă: la 120 MDL cu cota 50%, BR = 100, RT = 50, din care TVAt = 8,33, TVAd = 0, ST = 50.
- Confirmați?

**Î9. Țara de livrare necunoscută.**
- Azi un spectator care declară „în afara Moldovei”, fără țară, e tratat ca **export** (TVA 0).
- Ce dovadă e necesară pentru export: țara declarată, adresa de facturare, țara cardului, IP-ul?
- Dacă dovada lipsește, tratăm vânzarea ca internă (TVA 20%) sau NEVALIDAT?

**Î10. Rambursarea unei vânzări dintr-o lună deja raportată.**
- Propunem un rând de regularizare negativ în luna rambursării: −P, −RT, −TVAc etc. Raportul închis nu se modifică.
- Dacă titularul a fost deja plătit, regularizarea reduce soldul următor. Poate deveni negativ.
- Confirmați?

**Î11. Rambursări parțiale ale unei cumpărări de film.**
- Azi returul e doar integral.
- Avem nevoie de rambursare parțială? Formula o suportă: R < P.

**Î12. Filme cu mai mulți titulari, cu statut fiscal diferit (coproducție).**
- BR depinde de statutul titularului: unul plătitor de TVA are BR = V − D, unul neplătitor are BR = V − D − TVAc.
- Fiecare titular își primește cota din propria BR? Atunci RA nu mai este o singură valoare per tranzacție.
- Sistemul permite azi mai multe contracte pe film (suma cotelor ≤ 100%).
- Specificația presupune un singur titular per film.

**Î13. Pragul și sumele „în curs de decontare”.**
- În DEMO, pragul se aplică pe suma exigibilă, fără App Store neîncasat.
- Exemplu: 300 sold precedent + 800 curent, din care 200 de la Apple încă neîncasați, dau exigibil 900 < 1.000, deci nu se plătește.
- Corect, sau pragul se aplică pe totalul cuvenit?

**Î14. Titular cu tranzacții nevalidate.**
- În DEMO, nicio plată nu se face până la completarea datelor.
- E corect, sau se plătesc separat tranzacțiile validate?

**Î15. Cota TVA a facturii titularului.**
- Doar 20%, sau pot exista cote reduse sau scutiri?
- Lipsa cotei la un plătitor înseamnă NEVALIDAT. Azi sistemul pune 20% implicit.

**Î16. Modelele de exploatare autorizate.**
- Ce valori folosim (TVOD, EST, SVOD, AVOD)?
- Blocăm vânzarea dacă modelul nu e autorizat în contract?

## 7. Ce conține Excelul DEMO v2

| Foaia | Ce conține |
|---|---|
| **Rezumat** | Raportul titularului: date fiscale, indicatori §14.2, fluxul de la vânzări la remunerație (13 pași, §14.3), 6 verificări, situația decontărilor (§14.5). Se alege titularul în celula **B4** (T0001…T0004) și tot raportul se recalculează. |
| **Pe filme** | Valorile din §14.4 per film, plus verificarea cu tranzacțiile. |
| **Titulari** | Centralizarea pe titular, plus decontările: sold, în curs, exigibil, prag, disponibil, reportat. |
| **Pe zile / Cum s-a vândut / Lista vânzărilor** | Ca în v1. Toate valorile sunt formule. Canalele de plată separă Apple Pay de App Store. |
| **Explicații** | Termenii, formulele, regula de rotunjire, legenda culorilor, punctele de validat din §17. |
| **Parametri fiscali** | Cotele generale, titularii (§4), filmele și contractele (§5), cota agregatorului = 1 − cota titularului. |
| **Calcul tranzacții** | Coloanele A–AB **exact ca în §12**, plus coloane suplimentare (AC–AN): validare, dată, canal, decontare, comision efectiv, conversie etc. 200 de rânduri pregătite. Rândurile NEVALIDATE apar cu roșu. |
| **Teste fiscale** | S1–S6, S-D, TEST 1–4, TEST 6, exemplul din §15 (RM 7.200 + export 4.800), TEST 5 (prag pe 2 luni, exemplul din §14.5, încetarea contractului), 12 verificări de reconciliere. Celula „TOATE TESTELE” arată starea generală. |

**Culori (§13):**
- albastru: date de intrare;
- negru: formule;
- verde: sumele nete cuvenite;
- roșu: deduceri, rambursări, impozite și erori.

**Date DEMO** (fictive, noiembrie 2026, 16 tranzacții):

| Titular | Statut | Scenarii acoperite | ST perioadă | Decontare |
|---|---|---|---:|---|
| **T0001** Studio Demo SRL | PJ plătitor TVA, deductibilă | 1 și 4 (Carbon 50%, Teambuilding 40%; bonus, retur, App Store) | 270,28 | sold 920 + 270,28, din care 41,48 App Store în curs → **disponibil 1.148,80**, reportat 41,48 |
| **T0002** Nord Film SRL | PJ neplătitor TVA | 2 și 5 | 130,42 | sub prag → disponibil 0, reportat 130,42 |
| **T0003** Ion Regizorul | PF, reținere 12% | 3 și 6 (inclusiv App Store) | 119,12 | sold 300 → exigibil 396,80 sub prag → reportat 419,12 |
| **T0004** Studio Nou SRL | PJ, **statut TVA necompletat** | TEST 6 în date reale | 0 | NEVALIDAT, nu se plătește |

**Cum se verifică independent:**
- Schimbați în „Parametri fiscali” cota unui film, statutul TVA al unui titular sau prețul ori deducerile unei tranzacții. Toate foile se recalculează.
- Foaia „Teste fiscale” arată imediat dacă o regulă nu mai e respectată.

## 8. Rezultatele testelor

| Test | BR | RT | TVAt | IR | ST | RA | TVAd | Rezultat agregator | Rezultat |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---|
| S1: RM, PJ plătitor TVA | 120,00 | 60,00 | 10,00 | 0,00 | 60,00 | 60,00 | 10,00 | 50,00 | ✅ |
| S2: RM, PJ neplătitor TVA | 100,00 | 50,00 | 0,00 | 0,00 | 50,00 | 50,00 | 0,00 | 50,00 | ✅ |
| S3: RM, PF | 100,00 | 50,00 | 0,00 | 6,00 | 44,00 | 50,00 | 0,00 | 50,00 | ✅ |
| S4: Export, PJ plătitor TVA | 120,00 | 60,00 | 10,00 | 0,00 | 60,00 | 60,00 | 10,00 | 70,00 | ✅ |
| S5: Export, PJ neplătitor TVA | 120,00 | 60,00 | 0,00 | 0,00 | 60,00 | 60,00 | 0,00 | 60,00 | ✅ |
| S6: Export, PF | 120,00 | 60,00 | 0,00 | 7,20 | 52,80 | 60,00 | 0,00 | 60,00 | ✅ |
| S-D: RM, plătitor TVA, nedeductibilă | 100,00 | 50,00 | 8,33 | 0,00 | 50,00 | 50,00 | 0,00 | 50,00 | ✅ (de confirmat, Î8) |
| TEST 1: cotă 40% | 100,00 | 40,00 | — | — | 40,00 | 60,00 | — | — | ✅ |
| TEST 2: deduceri 36, export | 84,00 | 42,00 | — | — | 42,00 | 42,00 | — | — | ✅ |
| TEST 3: comision bancar 3 | 100,00 | 50,00 | — | — | 50,00 | 50,00 (47,00 după comision) | — | — | ✅ |
| TEST 4: rambursare integrală | 0,00 | 0,00 | 0,00 | 0,00 | 0,00 | 0,00 | 0,00 | 0,00 | ✅ |
| TEST 5: prag (850 → 0 / 850; +200 → 1.050) | | | | | | | | | ✅ |
| TEST 6: statut TVA necompletat | NEVALIDAT | | | | | | | | ✅ |
| §15: 7.200 RM + 4.800 export, PJ plătitor | 12.000 | 6.000 | 1.000 | 0 | 6.000 | 6.000 | 1.000 | 5.800 | ✅ |

**Reconciliere pe datele DEMO:**
- **Σ prețuri:** 1.459,00, identic în „Calcul tranzacții”, „Pe filme”, „Titulari” și „Lista vânzărilor”.
- **Σ BR validat:** 1.119,51.
- **Σ ST validat:** 519,82.
- **RT + RA = BR** pe toate tranzacțiile.
- **V − D − TVA exclusă − BR = 0** și **RT − IR − ST = 0** pe fiecare rând.
- **Disponibil + sold reportat = total acumulat.**

## 9. Pașii următori, după validarea Excelului

**1. Date:**
- Profilul fiscal primește: statut TVA cu trei valori, TVA deductibilă (DA/NU), prag de plată, cod titular.
- Contractul primește modelele de exploatare.
- Tranzacția primește câmpurile din secțiunea 4.
- Se adaugă registrul de plăți și perioade închise.

**2. Motor:**
- O singură clasă de calcul pe tranzacție, cu formulele din secțiunea 5.
- Aritmetică zecimală.
- Validarea ca în coloana AC.
- Copie a datelor fiscale și contractuale la data tranzacției.
- Regularizări în loc de modificări retroactive.

**3. Rapoarte:**
- PDF-ul, pagina din platformă și Excelul citesc aceleași rânduri calculate.
- Excelul generat automat are structura acestui DEMO, cu formulele lui.
- O coloană ascunsă „valoare backend” permite verificarea automată că formula Excel și backendul dau același rezultat.

**4. Teste automate:**
- Toate scenariile și testele din foaia „Teste fiscale” devin teste în backend, cu aceleași valori.

**5. App Store:**
- Importul raportului financiar Apple (comision efectiv și decontare), după răspunsul la Î4.
