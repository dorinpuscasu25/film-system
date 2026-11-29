# Raportul titularului: ce s-a schimbat în v4 față de v3

Fișiere noi: `DEMO-raport-titular-noiembrie-2026-v4-din-sistem.pdf` și `.xlsx`. Ambele sunt generate din sistem, pe aceleași date DEMO ca v3.

## 1. Regula TVA: aceeași pentru toți titularii

**În v3** calculul depindea de statutul TVA al titularului:
- pentru PJ plătitor de TVA, TVA din vânzare **nu** se scădea din baza de repartizare;
- TVA din factura titularului era **extrasă** din remunerație.

Efectul: la vânzările externe, Filmoteca primea economic 58,33% în loc de 50%.

**În v4** se aplică o singură regulă pentru toți titularii (PF / PJ, plătitori sau neplătitori de TVA):

| Pas | Formula |
|---|---|
| Valoarea monetară netă | V = P − bonusuri − rambursări |
| Baza de repartizare | BR = V − deduceri comerciale − TVA aferentă vânzărilor |
| Remunerația titularului (fără TVA) | RT = BR × cota din contract |
| Partea Filmoteca | RA = BR − RT |
| TVA factură titular (doar plătitori) | TVAt = RT × cota TVA, **adăugată peste** remunerație |
| Total factură | RT + TVAt |
| Total de achitat | RT + TVAt − impozit reținut (impozitul se reține doar la PF și se calculează pe RT) |

Statutul TVA nu mai schimbă nici BR, nici RT, nici RA. TVA deductibilă pentru Filmoteca apare separat, informativ.

În Excel, în foaia „Calcul tranzacții”, formulele sunt acum exact cele cerute:
- R = P
- S = L − M − R
- T = ROUND(S × Q; 2)
- V = ROUND(T × U; 2)
- W = IF(G = "DA"; V; 0)
- Z = T + V − Y
- AA = S − T
- AB = L − M − P − T − V + W

## 2. Testele de acceptare A–E

Testele trec automat, atât în sistem cât și în foaia „Teste fiscale” din Excel (42 din 42 de teste trecute):

| Test | Vânzare | BR | RT | RA | TVA factură | Total |
|---|---|---|---|---|---|---|
| A | RM 99, PJ plătitor | 82,50 | 41,25 | 41,25 | 8,25 | 49,50 |
| B | RM 99, PJ neplătitor | 82,50 | 41,25 | 41,25 | — | 41,25 |
| C | export validat 99, plătitor | 99,00 | 49,50 | 49,50 | 9,90 | 59,40 |
| D | export validat 99, neplătitor | 99,00 | 49,50 | 49,50 | — | 49,50 |
| E | RM 99 prin App Store, deduceri 16,04 | 66,46 | 33,23 | 33,23 | 6,65 | 39,88 |

Testele verifică și **egalitatea economică**: pentru aceeași vânzare, plătitorul și neplătitorul de TVA au aceeași bază, aceeași remunerație și lasă Filmoteca aceeași parte. Excelul are o secțiune separată pentru asta (EQ1–EQ5).

## 3. DEMO, titularul T0001 (Studio Demo SRL): v3 → v4

| Indicator | v3 | v4 |
|---|---|---|
| Valoarea achizițiilor | 732,00 | 732,00 |
| Valoarea monetară netă (bani încasați) | 604,00 | 604,00 |
| Deduceri comerciale | 16,04 | 16,04 |
| TVA aferentă vânzărilor, scăzută din bază | 0,00 | 67,66 |
| Baza de repartizare | 587,96 | 520,30 |
| Remunerația fără TVA | 225,23 | **239,09** |
| TVA factură | 45,05 (inclusă) | 47,82 (adăugată) |
| Total de achitat | 270,28 | **286,91** |
| Disponibil pentru plată | 1.148,80 | 1.167,03 |

Titularul primește cu 13,86 MDL mai multă remunerație fără TVA.

Față de recalcularea voastră (239,08 / 286,90) apare o diferență de 1 ban. Sistemul și Excelul rotunjesc remunerația pe fiecare tranzacție, nu pe total, cum ați anticipat.

T0002 (130,42) și T0003 (119,12) nu se schimbă, iar T0004 rămâne nevalidat. La acești titulari rezultatul era deja identic, pentru că nu sunt plătitori de TVA.

## 4. Alte corecturi cerute

- **732 MDL nu mai apare ca bani încasați.** Pagina 1 arată separat „Valoarea achizițiilor 732,00” (care include bonusurile și achiziția rambursată) și „Bani încasați efectiv 604,00”.
- **Indicatorul „din fiecare 100 MDL”** se calculează acum pe banii încasați efectiv: (RT − impozit) / V × 100, adică 39,58 MDL în DEMO. Nu mai amestecă remunerația cu totalul facturii. TVA din factură este menționată separat.
- **Pagina 4 (închiriere sau cumpărare)**: achizițiile apar acum ca „Închiriere 2 zile”, la fel ca în lista vânzărilor. Înainte erau afișate greșit ca permanente.
- **Pagina 3 (soldul reportat)** ține cont de plățile efectiv executate. Înainte de plată, întreaga sumă rămâne în sold (1.206,91). Separat apar:
  - „Rest de plată” (1.167,03);
  - „Sold după plata integrală a disponibilului” (39,88).
  După ce plata este înregistrată, soldul scade.
- **Excel cu intervale dinamice.** Nu mai există limita de 200 de tranzacții, 30 de titulari și 60 de filme:
  - foile se dimensionează după datele raportului;
  - totalurile citesc coloane întregi, deci un rând adăugat dedesubt intră automat în calcul.
- **Spectatorii din străinătate nu mai sunt considerați automat export.** Regimul se configurează în Reguli fiscale: export (TVA 0%), ca în RM, sau nevalidat până la verificare. Implicit rămâne ca până acum (export), până la confirmarea contabilității.
- **App Store: TVA nu se scade de două ori.** O nouă regulă configurabilă spune dacă App Store achită el TVA. Dacă da, TVA respectivă este deja în comisionul reținut și nu se mai scade încă o dată (coloana AS din Excel). Implicit este NU, ca în testul E.

## 5. Ce rămâne de confirmat cu contabilitatea

- Tratamentul TVA al accesului online pentru spectatorii din străinătate (setarea „Spectator dintr-o țară străină”).
- Dacă App Store achită TVA pentru vânzările din Moldova (setarea „App Store achită el TVA”).
- Deductibilitatea parțială: în Excel se introduce suma efectiv deductibilă. Sistemul tratează deocamdată TVA ca integral deductibilă sau nedeductibilă.

---

### Note tehnice (pentru echipă, nu pentru client)

- Motorul de calcul este acum versiunea `v4` (`RightsReportingService::CALCULATION_VERSION`).
- Migrarea `2026_11_29_120000_add_foreign_regime_and_store_vat_to_reporting_settings` este aditivă: adaugă 2 coloane cu valori implicite care păstrează comportamentul actual.
- După deploy, vânzările deja calculate în v3 nu se schimbă singure. Pentru lunile deschise:
  - rulați întâi `php artisan reporting:recalculate-open --dry-run`, apoi fără `--dry-run`;
  - lunile închise rămân înghețate (eventualele corecții se fac prin regularizări).
- DEMO-ul se regenerează cu `docs/exemple-raport-titular/genereaza-demo-din-sistem.sh v4`.
