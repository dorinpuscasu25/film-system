/**
 * Finance report for people who are not accountants: management, rights
 * holders, partners. Same approach as the ad report — every amount has a
 * plain-language label, a short summary states the conclusions, and the money
 * is followed from what viewers paid to who it ends up with.
 *
 * Figures come from the auditable reporting ledger (frozen calculations), so
 * the document matches what holders are paid. Buyer identity is never included;
 * the accounting Excel remains the place for that.
 */
import type { FinanceDimensionRow, FinanceReportResponse } from "./api";
import { countryName } from "./adReport";
import { REPORT_ISSUER } from "./reportBranding";

type Report = FinanceReportResponse;

const BRAND = "B91C1C";
const INK = "1F2937";
const MUTED = "6B7280";
const ZEBRA = "F9FAFB";
const LINE = "E5E7EB";
const GREEN = "047857";
const AMBER = "B45309";

/** What each amount means, in words a non-accountant would use. */
const GLOSSARY: Array<[string, string]> = [
  ["Valoarea achizițiilor", "Prețul tuturor cumpărărilor de filme din perioadă, cu TVA inclus, inclusiv partea plătită cu bonus și cumpărările rambursate. Nu sunt bani încasați."],
  ["Cumpărări", "De câte ori a fost cumpărat sau închiriat un film. Un spectator poate face mai multe cumpărări."],
  ["Spectatori plătitori", "Câte persoane diferite au cumpărat cel puțin un film."],
  ["TVA", "Partea din preț care se datorează statului ca taxă pe valoarea adăugată. Se aplică vânzărilor din Moldova; doar vânzările validate ca export nu au TVA (un spectator din străinătate nu înseamnă automat export)."],
  ["Venit fără TVA", "Banii încasați efectiv minus deducerile admise și TVA aferentă vânzărilor (baza de repartizare) — se împart între titulari și platformă."],
  ["Partea titularilor", "Remunerația deținătorilor drepturilor de autor, fără TVA: baza de repartizare × procentul din contract, înainte de impozitul reținut."],
  ["Impozit reținut", "Impozitul pe care platforma îl reține din partea titularilor persoane fizice și îl achită la stat în numele lor."],
  ["De plătit titularilor", "Suma care trebuie virată efectiv titularilor: remunerația plus TVA din factura lor (dacă sunt plătitori TVA), minus impozitul reținut."],
  ["Partea platformei", "Ce rămâne la Filmoteca.md din venitul fără TVA după partea titularilor."],
  ["Rambursări", "Bani returnați spectatorilor pentru cumpărări anulate."],
  ["Bonus de bun venit", "Credit oferit gratuit de Filmoteca.md la înregistrare. Spectatorul îl poate folosi la cumpărări, dar nu sunt bani încasați, de aceea nu se împart."],
  ["Comision Apple (App Store)", "Comisionul efectiv reținut de Apple din cumpărările făcute cu credite cumpărate în aplicația iOS (până la decontarea Apple: estimat). Se scade înainte de împărțire, conform contractului."],
  ["Valoarea monetară netă", "Valoarea achizițiilor minus bonusurile și rambursările: banii încasați efectiv (V = P − B − R)."],
  ["TVA aferentă vânzărilor", "TVA inclusă în prețul vânzărilor în Moldova (20/120 din preț); la exportul validat 0. Se scade din baza de repartizare pentru toți titularii. Dacă App Store a achitat el TVA, aceasta e deja în comisionul lui și nu se scade de două ori."],
  ["Baza de repartizare", "Valoarea monetară netă minus deducerile admise și TVA aferentă vânzărilor: venitul net fără TVA. Este aceeași pentru toți titularii și se împarte după procentul din contract."],
  ["Remunerația titularului", "Baza de repartizare × procentul din contract, fără TVA. Statutul TVA al titularului nu o modifică."],
  ["TVA factură titular", "Pentru titularul plătitor de TVA: remunerația × cota TVA, adăugată peste remunerație. Pentru neplătitori: 0."],
  ["Total factură", "Remunerația + TVA factură: suma de pe factura titularului."],
  ["Total de achitat", "Total factură minus impozitul reținut la sursă (doar persoanele fizice; impozitul se calculează pe remunerație)."],
  ["Disponibil pentru plată", "Suma care se poate vira: sold precedent + suma de achitat a perioadei − plăți efectuate − sume în curs de decontare, dacă depășește pragul minim (1.000 MDL)."],
  ["Sold reportat", "Sume reportate pentru perioadele următoare: suma cuvenită care nu a fost încă plătită efectiv (sub prag, nedecontată de intermediari sau neplătită încă). Rămâne în evidență până la plată și scade doar după executarea ei."],
  ["În curs de decontare", "Sume din vânzările prin App Store / Google Play pe care magazinul nu le-a decontat încă. Rămân în evidență până la decontarea efectivă și nu intră în suma disponibilă pentru plată înainte de ea; nu există o lună garantată."],
  ["Partea contractuală a platformei", "Informativ: partea din baza de repartizare care revine FILMOTECA.md după contract (ex. bază 100 MDL, contract 50/50: 50 titularului, 50 FILMOTECA.md), indiferent de TVA sau impozit."],
  ["Spectator (pseudonim)", "Cod permanent al unui spectator în rapoartele tale (S000001, S000002…), numerotat separat pentru fiecare titular: nu identifică persoana și nu poate fi legat de codurile altui titular."],
  ["Nevalidat", "Tranzacție la care lipsesc date fiscale ale titularului: nu se calculează și nu se plătește până la completare."],
  ["Comision bancă", "Comisionul pentru plățile cu cardul, Apple Pay, Google Pay și MIA. Îl plătește Filmoteca.md; nu se scade din partea titularilor."],
  ["Procent din contract", "Cota titularului din suma de împărțit, așa cum e scrisă în contractul pentru fiecare film."],
  ["Bani depuși în conturi", "Alimentările de cont (card, Apple Pay / Google Pay, MIA). Banii devin vânzări abia când spectatorul cumpără un film, de aceea suma poate fi diferită de vânzări."],
  ["Alimentări rambursate", "Bani returnați clienților din alimentări (pe card sau prin bancă), inclusiv rambursările parțiale, după data rambursării."],
  ["Costuri tehnice", "Ce plătim furnizorului video: stocarea filmelor, traficul (livrarea către spectatori) și licențele de protecție DRM. Sunt în dolari (USD)."],
  ["Vizionări", "De câte ori a fost pornit un film, raportat de furnizorul video."],
];


const numberFormat = new Intl.NumberFormat("ro-RO");
const moneyFormat = new Intl.NumberFormat("ro-RO", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const percentFormat = new Intl.NumberFormat("ro-RO", { maximumFractionDigits: 1, minimumFractionDigits: 1 });
const dateFormat = new Intl.DateTimeFormat("ro-RO", { day: "2-digit", month: "long", year: "numeric" });
const shortDateFormat = new Intl.DateTimeFormat("ro-RO", { day: "2-digit", month: "2-digit", year: "numeric" });
const dateTimeFormat = new Intl.DateTimeFormat("ro-RO", { day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit" });
const weekdayFormat = new Intl.DateTimeFormat("ro-RO", { weekday: "long" });
const monthFormat = new Intl.DateTimeFormat("ro-RO", { month: "long", year: "numeric" });

/** Parses a `YYYY-MM-DD` as a local date so it never shifts by a day. */
function day(value: string): Date {
  const [y, m, d] = value.slice(0, 10).split("-").map(Number);
  return new Date(y, (m ?? 1) - 1, d ?? 1);
}

const n = (value: number) => numberFormat.format(Math.round(value));
const pct = (value: number) => `${percentFormat.format(value)}%`;
const share = (part: number, total: number) => (total > 0 ? (part / total) * 100 : 0);

function periodLabel(report: Report): string {
  return `${dateFormat.format(day(report.period.from))} – ${dateFormat.format(day(report.period.to))}`;
}


function durationLabel(value: string): string {
  if (value === "permanent") return "Cumpărare permanentă";
  if (value === "rental") return "Închiriere (durată nespecificată)";
  if (/^\d+h$/.test(value)) {
    const hours = parseInt(value, 10);
    return `Închiriere ${hours} ${hours === 1 ? "oră" : "ore"}`;
  }
  const days = Number(value);
  return Number.isFinite(days) ? `Închiriere ${days} ${days === 1 ? "zi" : "zile"}` : value;
}

function personLabel(type: string | null, vat: boolean): string {
  const person = type === "PJ" ? "Companie (PJ)" : type === "PF" ? "Persoană fizică (PF)" : "Nespecificat";
  return vat ? `${person}, plătitor TVA` : person;
}

function monthLabel(value: string): string {
  return monthFormat.format(day(`${value}-01`));
}

function statusLabel(value: string): string {
  return value === "calculated" ? "Calculat" : value === "missing_contract" ? "Fără contract" : value === "missing_fiscal_profile" ? "Fără profil fiscal" : value;
}

function fileBase(report: Report): string {
  return `raport-financiar-${report.period.from}-${report.period.to}`;
}

/** "XX" is how a purchase declared outside Moldova (country unknown) is stored. */
function countryLabel(code: string | null | undefined): string {
  if (!code || code === "N/A") return "Necunoscută";
  if (code === "XX") return "În afara Moldovei (țară nedeclarată)";
  return countryName(code);
}

const plural = (count: number, one: string, many: string) => `${n(count)} ${count === 1 ? one : many}`;

/** Holder glossary leaves out what only the platform deals with. */
const PLATFORM_ONLY_TERMS = new Set(["Partea platformei", "Bani depuși în conturi", "Alimentări rambursate", "Costuri tehnice", "Vizionări"]);
function glossaryFor(report: Report): Array<[string, string]> {
  return report.scope.is_holder ? GLOSSARY.filter(([term]) => !PLATFORM_ONLY_TERMS.has(term)) : GLOSSARY;
}

type FlowStep = { label: string; value: number; hint: string; kind: "start" | "minus" | "plus" | "subtotal" | "result" | "info" };

/** "Carbon 50% · Teambuilding 40%" — the contract share of each film in the report. */
function contractShares(report: Report): string {
  return report.by_film
    .filter((film) => (film.share_percents ?? []).length > 0)
    .map((film) => `${film.title ?? "Fără titlu"} ${(film.share_percents ?? []).map((p) => `${percentFormat.format(p).replace(/,0$/, "")}%`).join(" / ")}`)
    .join(" · ");
}

/**
 * The money waterfall, from what viewers paid to what the holder receives: returned purchases,
 * promotional credit, Apple's commission, bank fees (carried by the platform), VAT, contract share.
 */
function recoveryFlow(report: Report): FlowStep[] {
  const r = report.recovery!;
  const w = r.waterfall;
  const holder = report.scope.is_holder;
  const cur = report.summary.currency;
  const m = (value: number) => `${moneyFormat.format(value)} ${cur}`;
  const shares = contractShares(report);
  const steps: FlowStep[] = [];
  if (w.export_amount > 0 || w.unclassified_amount > 0) {
    steps.push({ label: "Vânzări în Republica Moldova", value: w.domestic_amount, hint: "informativ: livrate în RM, cu TVA inclusă", kind: "info" });
    steps.push({ label: "Vânzări clasificate fiscal ca export", value: w.export_amount, hint: "informativ: livrate în afara RM, TVA 0%", kind: "info" });
  }
  steps.push({ label: "1. Valoarea totală a achizițiilor", value: w.price, hint: "prețul tuturor cumpărărilor, inclusiv partea plătită cu bonus și cumpărările rambursate — nu sunt bani încasați", kind: "start" });
  steps.push({ label: "2. Bonusuri promoționale utilizate", value: -w.bonus, hint: "credit gratuit oferit de Filmoteca.md; nu sunt bani încasați", kind: "minus" });
  steps.push({ label: "3. Rambursări monetare", value: -w.refund, hint: "bani întorși spectatorilor pentru cumpărări anulate", kind: "minus" });
  steps.push({ label: "4. Valoarea monetară netă (bani încasați efectiv)", value: w.monetary_net, hint: "V = P − B − R", kind: "subtotal" });
  steps.push({ label: "5. Deduceri comerciale admise", value: -w.deductions, hint: w.deductions > 0 ? `comision App Store ${m(w.store_commission)} · conversie ${m(w.fx_cost)}${w.other_deductions > 0 ? ` · alte ${m(w.other_deductions)}` : ""}${(w.store_vat ?? 0) > 0 ? ` · include TVA ${m(w.store_vat)} achitată de magazin` : ""}` : "comision App Store / Google Play și conversie; aici nu au fost", kind: "minus" });
  steps.push({ label: "   Comision bancă (card, Apple Pay, Google Pay, MIA)", value: 0, hint: "îl plătește Filmoteca.md; nu se scade din partea titularilor", kind: "info" });
  steps.push({ label: "6. TVA aferentă vânzărilor", value: -w.vat_collected, hint: (w.store_vat ?? 0) > 0 ? "TVA datorată statului din vânzările în RM; TVA achitată deja de App Store nu se mai scade o dată" : "TVA datorată statului din vânzările în RM; se scade pentru toți titularii (la export validat: 0)", kind: "minus" });
  steps.push({ label: "7. Baza de repartizare (venit net fără TVA)", value: w.distribution_base, hint: "BR = V − D − TVA vânzări; aceeași pentru toți titularii, se împarte după contract", kind: "subtotal" });
  steps.push({ label: holder ? "9. Remunerația ta fără TVA (8. cota din contract)" : "9. Remunerația titularilor fără TVA (8. cota din contract)", value: w.remuneration, hint: shares ? `procent din contract: ${shares}` : "baza × procentul din contract", kind: "subtotal" });
  steps.push({ label: "10. TVA factură titular, adăugată", value: w.invoice_vat, hint: w.invoice_vat > 0 ? "remunerația × cota TVA, adăugată peste remunerație (titular plătitor de TVA)" : "0: titularul nu este plătitor de TVA", kind: w.invoice_vat > 0 ? "plus" : "info" });
  steps.push({ label: "11. Total factură", value: w.invoice_total ?? w.remuneration + w.invoice_vat, hint: "remunerația + TVA factură", kind: "subtotal" });
  steps.push({ label: "12. Impozit reținut la sursă", value: -w.withholding, hint: "12% pentru persoane fizice, calculat pe remunerație; achitat la stat în numele titularului", kind: "minus" });
  steps.push({ label: holder ? "13. Total de achitat ție" : "13. Total de achitat titularilor", value: w.net, hint: w.unvalidated > 0 ? `fără ${plural(w.unvalidated, "tranzacție nevalidată", "tranzacții nevalidate")} (date fiscale lipsă)` : "total factură − impozit reținut", kind: "result" });
  if (!holder && w.vat_deductible > 0) steps.push({ label: "TVA deductibilă pentru Filmoteca", value: w.vat_deductible, hint: "se evidențiază separat; nu modifică baza de repartizare", kind: "info" });
  if (w.adjustments_net !== 0) steps.push({ label: "Regularizări din lunile închise", value: w.adjustments_net, hint: "ex. cumpărări returnate după închiderea lunii", kind: "info" });
  if (holder && w.platform_contract_share !== undefined) steps.push({ label: "Partea contractuală a FILMOTECA.md (informativ)", value: w.platform_contract_share, hint: `baza de repartizare − remunerația ta, după contract${shares ? ` (${shares})` : ""}; independentă de TVA sau impozit`, kind: "info" });
  if (!holder && w.aggregator_share !== null) steps.push({ label: "Partea contractuală a Filmoteca.md", value: w.aggregator_share, hint: "baza de repartizare − remunerația titularilor; nu e profit net", kind: "info" });
  return steps;
}

function moneyFlow(report: Report): FlowStep[] {
  if (report.recovery) return recoveryFlow(report);
  const s = report.summary;
  const f = report.money_flow;
  const cur = s.currency;
  const m = (value: number) => `${moneyFormat.format(value)} ${cur}`;
  const holder = report.scope.is_holder;

  if (!f) {
    const rows: FlowStep[] = [
      { label: "Plătit de spectatori", value: s.gross_amount, hint: "totalul vânzărilor, cu TVA", kind: "start" },
      { label: "TVA datorat statului", value: -s.vat_amount, hint: "din vânzările în Moldova", kind: "minus" },
      { label: "Impozit reținut pentru titulari", value: -s.withholding_amount, hint: "achitat la stat în numele lor", kind: "minus" },
      { label: "De plătit titularilor", value: s.holder_net_amount, hint: "virat către deținătorii drepturilor", kind: "result" },
    ];
    if (!holder) rows.push({ label: "Rămâne platformei", value: s.platform_share_amount, hint: "venitul Filmoteca.md", kind: "info" });
    return rows;
  }

  const steps: FlowStep[] = [{ label: "Plătit de spectatori", value: f.gross_amount, hint: "prețul tuturor cumpărărilor din perioadă, cu TVA", kind: "start" }];
  if (f.returned_amount > 0) {
    steps.push({ label: "Cumpărări returnate", value: -f.returned_amount, hint: `${plural(f.returned_count, "cumpărare anulată", "cumpărări anulate")}; banii s-au întors la spectator`, kind: "minus" });
  }
  if (f.promo_amount > 0) {
    steps.push({ label: "Plătit cu bonus de bun venit", value: -f.promo_amount, hint: "credit oferit gratuit de Filmoteca.md; nu sunt bani încasați", kind: "minus" });
  }
  steps.push({
    label: "Bani încasați efectiv",
    value: f.paid_amount,
    hint: `card / Apple Pay / Google Pay / MIA: ${m(f.bank_amount)}${f.app_store_amount > 0 ? ` · App Store: ${m(f.app_store_amount)}` : ""}`,
    kind: "subtotal",
  });
  if (f.store_commission_amount > 0) {
    steps.push({ label: "Comision Apple (App Store)", value: -f.store_commission_amount, hint: "30% reținut de Apple din cumpărările făcute cu credite App Store", kind: "minus" });
  }
  if (f.fx_cost_amount > 0) {
    steps.push({ label: "Cost de conversie App Store", value: -f.fx_cost_amount, hint: "diferența de curs la încasarea banilor de la Apple", kind: "minus" });
  }
  steps.push({ label: "Comision bancă (card, Apple Pay, Google Pay, MIA)", value: -f.bank_fees_amount, hint: "îl plătește Filmoteca.md; nu se scade din partea titularilor", kind: "info" });
  steps.push({ label: "TVA", value: -f.vat_amount, hint: "din banii încasați în Moldova; vânzările din străinătate nu au TVA", kind: "minus" });
  steps.push({ label: "Suma de împărțit", value: f.distribution_base_amount, hint: "se împarte între titular și platformă după contract", kind: "subtotal" });
  const shares = contractShares(report);
  steps.push({
    label: holder ? "Partea ta după contract" : "Partea titularilor după contract",
    value: f.holder_gross_amount,
    hint: shares ? `procent din contract: ${shares}` : "procentul din contract",
    kind: "subtotal",
  });
  if (f.withholding_amount > 0) {
    steps.push({ label: "Impozit reținut la sursă", value: -f.withholding_amount, hint: "achitat la stat în numele titularilor persoane fizice", kind: "minus" });
  }
  steps.push({ label: holder ? "De plătit ție" : "De plătit titularilor", value: f.holder_net_amount, hint: "suma virată în contul bancar", kind: "result" });
  if (!holder && f.platform_share_amount !== null) {
    steps.push({ label: "Rămâne platformei", value: f.platform_share_amount, hint: "din suma de împărțit", kind: "info" });
  }
  return steps;
}

function signedMoney(step: FlowStep, cur: string): string {
  const text = `${moneyFormat.format(Math.abs(step.value))} ${cur}`;
  return step.value < 0 ? `− ${text}` : step.kind === "plus" && step.value > 0 ? `+ ${text}` : text;
}

/** Plain sentences a reader can repeat in a meeting without interpreting tables. */
export function financeHighlights(report: Report): string[] {
  const s = report.summary;
  const cur = s.currency;
  const lines: string[] = [];

  const w = report.recovery?.waterfall;
  if (s.purchases === 0) {
    lines.push(`În perioada ${periodLabel(report)} nu a fost vândut niciun film.`);
  } else {
    lines.push(
      `În perioada ${periodLabel(report)} spectatorii au cumpărat filme de ${n(s.purchases)} ${s.purchases === 1 ? "dată" : "ori"}, ${s.buyers === 1 ? "o singură persoană" : `${n(s.buyers)} persoane diferite`}; valoarea achizițiilor este ${moneyFormat.format(s.gross_amount)} ${cur}.`,
    );
    if (w && (w.bonus > 0 || w.refund > 0)) {
      lines.push(
        `Valoarea achizițiilor nu înseamnă bani încasați: include ${[w.bonus > 0 ? `${moneyFormat.format(w.bonus)} ${cur} plătiți cu bonus promoțional` : null, w.refund > 0 ? `${moneyFormat.format(w.refund)} ${cur} rambursați` : null].filter(Boolean).join(" și ")}. Banii încasați efectiv (valoarea monetară netă) sunt ${moneyFormat.format(w.monetary_net)} ${cur}.`,
      );
    }
    lines.push(`În medie, o cumpărare a costat ${moneyFormat.format(s.gross_amount / s.purchases)} ${cur}.`);

    const top = report.by_film[0];
    if (top && top.gross_amount > 0) {
      lines.push(
        `Cel mai vândut film: „${top.title ?? "Fără titlu"}” — ${plural(top.purchases, "cumpărare", "cumpărări")}, ${moneyFormat.format(top.gross_amount)} ${cur} (${pct(share(top.gross_amount, s.gross_amount))} din vânzări).`,
      );
    }

    if (w && w.monetary_net > 0) {
      // Per 100 MDL actually collected, the remuneration without VAT after withholding — never the invoice total.
      const per100 = (value: number) => moneyFormat.format(share(value, w.monetary_net));
      lines.push(
        report.scope.is_holder
          ? `Din fiecare 100 ${cur} încasați efectiv pentru filmele tale, îți revin ${per100(w.remuneration - w.withholding)} ${cur} ca remunerație fără TVA${w.withholding > 0 ? ", după impozitul reținut" : ""}. Restul înseamnă TVA aferentă vânzărilor, comisioanele magazinelor și partea platformei — pașii sunt în tabelul „De la vânzări la suma de achitat”.` +
            (w.invoice_vat > 0 ? ` Pe lângă remunerație, pe factura ta se adaugă TVA de ${moneyFormat.format(w.invoice_vat)} ${cur}, pe care o datorezi statului.` : "")
          : `Din fiecare 100 ${cur} încasați efectiv: ${per100(w.vat_collected)} ${cur} sunt TVA aferentă vânzărilor, ${per100(w.deductions)} ${cur} deduceri ale magazinelor, ${per100(w.remuneration)} ${cur} remunerația titularilor (fără TVA) și ${per100(w.aggregator_share ?? 0)} ${cur} partea contractuală a platformei.`,
      );
    } else if (s.gross_amount > 0) {
      const per100 = (value: number) => moneyFormat.format(share(value, s.gross_amount));
      lines.push(
        report.scope.is_holder
          ? `Din fiecare 100 ${cur} plătiți de spectatori pentru filmele tale, ${per100(s.holder_gross_amount - s.withholding_amount)} ${cur} îți revin ca remunerație după impozit.`
          : `Din fiecare 100 ${cur} plătiți de spectatori: ${per100(s.vat_amount)} ${cur} sunt TVA, ${per100(s.holder_gross_amount)} ${cur} revin titularilor și ${per100(s.platform_share_amount)} ${cur} rămân platformei.`,
      );
    }

    if (w && w.remuneration > 0) {
      lines.push(
        `${report.scope.is_holder ? "Ți se datorează" : "Titularilor li se datorează"} ${moneyFormat.format(w.net)} ${cur}: remunerația fără TVA ${moneyFormat.format(w.remuneration)} ${cur}` +
          (w.invoice_vat > 0 ? ` + TVA factură ${moneyFormat.format(w.invoice_vat)} ${cur}` : "") +
          (w.withholding > 0 ? ` − impozit reținut ${moneyFormat.format(w.withholding)} ${cur}, achitat la stat de platformă` : "") + ".",
      );
    } else if (s.holder_gross_amount > 0) {
      lines.push(
        `Titularilor li se datorează ${moneyFormat.format(s.holder_net_amount)} ${cur}` +
          (s.withholding_amount > 0 ? `, după ce platforma reține și achită la stat impozit de ${moneyFormat.format(s.withholding_amount)} ${cur}.` : "."),
      );
    }

    if (s.export_amount > 0) {
      lines.push(`${pct(share(s.export_amount, s.gross_amount))} din valoarea achizițiilor (${moneyFormat.format(s.export_amount)} ${cur}) sunt vânzări în afara Moldovei clasificate fiscal ca export, fără TVA.`);
    }

    const bestDay = [...report.timeline].sort((a, b) => b.amount - a.amount)[0];
    if (bestDay && bestDay.amount > 0 && bestDay.label !== "N/A") {
      lines.push(`Cea mai bună zi a fost ${weekdayFormat.format(day(bestDay.label))}, ${dateFormat.format(day(bestDay.label))}: ${plural(bestDay.purchases, "cumpărare", "cumpărări")}, ${moneyFormat.format(bestDay.amount)} ${cur}.`);
    }
  }

  if (report.top_ups && report.top_ups.count > 0) {
    lines.push(`Spectatorii și-au alimentat contul de ${n(report.top_ups.count)} ori, cu ${moneyFormat.format(report.top_ups.amount)} ${report.top_ups.currency} în total.`);
  }

  if (report.top_ups && report.top_ups.refunded_count > 0) {
    lines.push(`Au fost returnați pe card / în bancă ${moneyFormat.format(report.top_ups.refunded_amount)} ${report.top_ups.currency} (${n(report.top_ups.refunded_count)} rambursări de alimentări).`);
  }

  const flow = report.money_flow;
  if (flow && flow.returned_count > 0) {
    lines.push(
      `${flow.returned_count === 1 ? "A fost returnată o cumpărare" : `Au fost returnate ${n(flow.returned_count)} cumpărări`} (${moneyFormat.format(flow.returned_amount)} ${cur}); banii s-au întors la spectator și nu intră în suma de plată.`,
    );
  } else if (s.refunds > 0) {
    lines.push(`Au fost rambursate ${plural(s.refunds, "cumpărare", "cumpărări")}, în valoare de ${moneyFormat.format(s.refund_amount)} ${cur}.`);
  }

  if (w && w.unvalidated > 0) {
    lines.push(`Atenție: ${plural(w.unvalidated, "tranzacție nu este validată", "tranzacții nu sunt validate")} — lipsesc date fiscale ale titularului. Ele nu se calculează și nu se plătesc până la completarea datelor.`);
  }
  if (s.without_holder > 0) {
    lines.push(
      `Atenție: ${n(s.without_holder)} ${s.without_holder === 1 ? "vânzare nu are" : "vânzări nu au"} titular cu contract și profil fiscal configurat. Partea titularului nu a putut fi calculată și apare momentan la platformă — completați datele în „Raportare și drepturi”.`,
    );
  }

  return lines;
}

function costTotals(report: Report) {
  const items = report.costs.items;
  const sum = (key: keyof (typeof items)[number]) => items.reduce((total, item) => total + Number(item[key] ?? 0), 0);
  return {
    views: sum("views"),
    watch_hours: sum("watch_hours"),
    storage: sum("storage_cost_usd"),
    delivery: sum("delivery_cost_usd"),
    drm: sum("drm_cost_usd"),
    total: sum("storage_cost_usd") + sum("delivery_cost_usd") + sum("drm_cost_usd"),
  };
}

// ---------------------------------------------------------------------------
// Excel
// ---------------------------------------------------------------------------

/**
 * The holder report Excel: the recovery-schema workbook with live formulas (spec §12–§13), the same
 * structure as the validated DEMO — Rezumat, Pe filme, Titulari, Pe zile, Cum s-a vândut, Lista
 * vânzărilor, Explicații, Parametri fiscali, Calcul tranzacții, Teste fiscale.
 */
export async function downloadFinanceReportExcel(report: Report): Promise<void> {
  const { downloadHolderReportWorkbook } = await import("./holderReportWorkbook");
  await downloadHolderReportWorkbook(report);
}

export type ChartGranularity = "day" | "week" | "month" | "year";
export type ChartBucket = { key: string; label: string; from: string; to: string; purchases: number; amount: number };

/** ≤31 days by day, ≤90 by week, up to 3 years by month, longer by year. */
export function autoGranularity(from: string, to: string): ChartGranularity {
  const days = Math.round((day(to).getTime() - day(from).getTime()) / 86_400_000) + 1;
  return days <= 31 ? "day" : days <= 90 ? "week" : days <= 1096 ? "month" : "year";
}

const iso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;

/**
 * Sales of the period grouped for the chart: every day (week, month, year) of the period, empty ones
 * included, with the number of purchases and their value (price with VAT, bonus included) in MDL.
 */
export function salesBuckets(report: Report, granularity: ChartGranularity = autoGranularity(report.period.from, report.period.to)): ChartBucket[] {
  const days = fillDays(report);
  const buckets = new Map<string, ChartBucket>();
  const dm = new Intl.DateTimeFormat("ro-RO", { day: "2-digit", month: "2-digit" });
  const mo = new Intl.DateTimeFormat("ro-RO", { month: "short", year: "2-digit" });
  days.forEach((row) => {
    const d = day(row.label);
    let start = d;
    let label: string;
    if (granularity === "week") {
      start = new Date(d); start.setDate(d.getDate() - ((d.getDay() + 6) % 7));
      label = dm.format(start < day(report.period.from) ? day(report.period.from) : start);
    } else if (granularity === "month") {
      start = new Date(d.getFullYear(), d.getMonth(), 1);
      label = mo.format(start);
    } else if (granularity === "year") {
      start = new Date(d.getFullYear(), 0, 1);
      label = String(d.getFullYear());
    } else {
      label = String(d.getDate());
    }
    const key = iso(start);
    const bucket = buckets.get(key) ?? { key, label, from: row.label, to: row.label, purchases: 0, amount: 0 };
    bucket.to = row.label; bucket.purchases += row.purchases; bucket.amount = Math.round((bucket.amount + row.amount) * 100) / 100;
    buckets.set(key, bucket);
  });
  return [...buckets.values()];
}

/** A round axis maximum (1, 2, 2.5, 5 × 10ⁿ) at or above the value. */
export function niceMax(value: number): number {
  if (value <= 0) return 1;
  const magnitude = 10 ** Math.floor(Math.log10(value));
  return ([1, 2, 2.5, 5, 10].find((step) => step * magnitude >= value) ?? 10) * magnitude;
}

function fillDays(report: Report): FinanceDimensionRow[] {
  const byDay = new Map(report.timeline.map((row) => [row.label, row]));
  const rows: FinanceDimensionRow[] = [];
  const end = day(report.period.to);
  for (const cursor = day(report.period.from); cursor <= end; cursor.setDate(cursor.getDate() + 1)) {
    const key = `${cursor.getFullYear()}-${String(cursor.getMonth() + 1).padStart(2, "0")}-${String(cursor.getDate()).padStart(2, "0")}`;
    rows.push(byDay.get(key) ?? { label: key, purchases: 0, amount: 0 });
  }
  return rows;
}

// ---------------------------------------------------------------------------
// PDF
// ---------------------------------------------------------------------------

/* eslint-disable @typescript-eslint/no-explicit-any -- pdfmake's document model is loosely typed. */
export async function downloadFinanceReportPdf(report: Report): Promise<void> {
  const pdf = await createFinanceReportPdf(report);
  await pdf.download(`${fileBase(report)}.pdf`);
}

/** The pdfmake document of the report (download in the browser, or getBuffer elsewhere). */
export async function createFinanceReportPdf(report: Report): Promise<any> {
  const [{ default: pdfMake }, { default: vfs }] = await Promise.all([
    import("pdfmake/build/pdfmake") as Promise<any>,
    import("pdfmake/build/vfs_fonts") as Promise<any>,
  ]);
  // Roboto from pdfmake's bundle covers ă â î ș ț, which the PDF standard fonts do not.
  pdfMake.addVirtualFileSystem(vfs);

  const s = report.summary;
  const cur = s.currency;
  const m = (value: number) => `${moneyFormat.format(value)} ${cur}`;
  const usd = (value: number) => `${moneyFormat.format(value)} $`;
  const generatedAt = new Date();
  const color = (hex: string) => `#${hex}`;
  const PDF_TRANSACTION_LIMIT = 300;

  const kpi = (label: string, value: string, hint: string, tone = BRAND) => ({
    stack: [
      { text: label.toUpperCase(), fontSize: 7.5, color: color(MUTED), bold: true, characterSpacing: 0.5 },
      { text: value, fontSize: 17, bold: true, color: color(tone), margin: [0, 3, 0, 2] },
      { text: hint, fontSize: 7.5, color: color(MUTED) },
    ],
    margin: [8, 8, 8, 8],
  });

  const tableLayout = {
    hLineWidth: (i: number, node: any) => (i === 0 || i === node.table.body.length ? 0 : 0.5),
    vLineWidth: () => 0,
    hLineColor: () => color(LINE),
    fillColor: (rowIndex: number) => (rowIndex === 0 ? color(INK) : rowIndex % 2 === 0 ? color(ZEBRA) : null),
    paddingTop: () => 5,
    paddingBottom: () => 5,
  };
  const headerCell = (text: string, alignment: "left" | "right" = "right") => ({ text, bold: true, color: "#FFFFFF", fontSize: 8, alignment });
  const cell = (text: string, alignment: "left" | "right" = "right", extra: Record<string, unknown> = {}) => ({ text, fontSize: 8, alignment, ...extra });
  const totalCell = (text: string, alignment: "left" | "right" = "right") => ({ text, fontSize: 8, bold: true, alignment, fillColor: "#F3F4F6" });
  const empty = (text = "Nu există date pentru această perioadă.") => ({ text, italics: true, color: color(MUTED), fontSize: 9 });
  const sectionTitle = (text: string, lead?: string) => [
    { text, style: "section" },
    ...(lead ? [{ text: lead, style: "lead" }] : []),
  ];

  /** Horizontal bar drawn with vectors, so it prints crisply. */
  const bar = (value: number, max: number, width = 150, fill = BRAND) => ({
    canvas: [
      { type: "rect", x: 0, y: 2, w: width, h: 8, r: 2, color: "#F3F4F6" },
      { type: "rect", x: 0, y: 2, w: max > 0 ? Math.max(value > 0 ? 1 : 0, (value / max) * width) : 0, h: 8, r: 2, color: color(fill) },
    ],
  });

  /**
   * Sales over the period as a column chart: X = every day (week, month) of the period, empty ones
   * included; Y = value of the purchases in MDL, with a scale.
   */
  const granularity = autoGranularity(report.period.from, report.period.to);
  const GRANULARITY_LABEL: Record<ChartGranularity, string> = { day: "pe zile", week: "pe săptămâni", month: "pe luni", year: "pe ani" };
  const salesChart = () => {
    const gutter = 46;
    const width = 515 - gutter;
    const height = 120;
    const buckets = salesBuckets(report, granularity);
    const top = niceMax(Math.max(0, ...buckets.map((b) => b.amount)));
    const slot = width / Math.max(1, buckets.length);
    const barWidth = Math.max(1, slot * 0.68);
    const ticks = [top, top / 2, 0];
    const shapes: any[] = ticks.map((t) => {
      const y = height - (t / top) * height;
      return { type: "line", x1: 0, y1: y, x2: width, y2: y, lineWidth: t === 0 ? 0.7 : 0.4, lineColor: color(t === 0 ? MUTED : LINE), dash: t === 0 ? undefined : { length: 2 } };
    });
    buckets.forEach((b, i) => {
      const h = (b.amount / top) * height;
      if (h > 0) shapes.push({ type: "rect", x: i * slot + (slot - barWidth) / 2, y: height - h, w: barWidth, h, color: color(BRAND) });
    });
    const axisFont = buckets.length > 20 ? 5.5 : 6.5;
    return [
      {
        columns: [
          {
            width: gutter,
            stack: ticks.map((t, i) => ({ text: `${n(t)} ${cur}`, fontSize: 6, color: color(MUTED), alignment: "right", margin: [0, i === 0 ? -3 : 0, 4, i < 2 ? height / 2 - 8 : 0] })),
          },
          { width, canvas: shapes },
        ],
        columnGap: 0,
      },
      {
        columns: [{ width: gutter, text: "" }, ...buckets.map((b) => ({ width: slot, text: b.label, fontSize: axisFont, color: color(MUTED), alignment: "center" }))],
        columnGap: 0,
        margin: [0, 2, 0, 0],
      },
      {
        text: `Axa orizontală: ${granularity === "day" ? "zilele perioadei (inclusiv cele fără vânzări)" : granularity === "week" ? "săptămânile perioadei (data de început)" : granularity === "month" ? "lunile perioadei" : "anii perioadei"} · axa verticală: valoarea achizițiilor în ${cur}. ` +
          `Maxim: ${m(Math.max(0, ...buckets.map((b) => b.amount)))} ${granularity === "day" ? "într-o zi" : granularity === "week" ? "într-o săptămână" : granularity === "month" ? "într-o lună" : "într-un an"}.`,
        fontSize: 6.5, color: color(MUTED), margin: [gutter, 4, 0, 0],
      },
    ];
  };

  const breakdownTable = (firstColumn: string, rows: FinanceDimensionRow[], label: (value: string) => string) => {
    if (rows.length === 0) return empty();
    const max = Math.max(1, ...rows.map((r) => r.amount));
    return {
      table: {
        headerRows: 1,
        widths: ["*", 150, 50, 75, 45],
        body: [
          [headerCell(firstColumn, "left"), headerCell(""), headerCell("Cumpărări"), headerCell(report.recovery ? "Valoare achiziții" : "Vânzări"), headerCell("%")],
          ...rows.map((r) => [
            cell(label(r.label), "left"),
            { ...bar(r.amount, max, 140), margin: [4, 0, 0, 0] },
            cell(n(r.purchases)),
            cell(m(r.amount)),
            cell(pct(share(r.amount, s.gross_amount))),
          ]),
        ],
      },
      layout: tableLayout,
    };
  };

  const flow = moneyFlow(report);
  const recovery = report.recovery;
  /** The invoice VAT added on top of a holder's remuneration (to pay = remuneration + VAT − withholding). */
  const invoiceVatOf = (h: { gross_share_amount: number; withholding_amount: number; net_payable_amount: number }) =>
    Math.max(0, Math.round((h.net_payable_amount - h.gross_share_amount + h.withholding_amount) * 100) / 100);
  const VAT_LABEL: Record<string, string> = { payer: "Plătitor TVA", non_payer: "Neplătitor TVA", not_applicable: "Neaplicabil (persoană fizică)" };
  const holderInfo = (h: NonNullable<typeof recovery>["holders"][number]) => [
    ["Titular", h.name],
    ["Titular ID", h.code ?? `T${String(h.id).padStart(4, "0")}`],
    ["Tip persoană", h.person_type === "PJ" ? "Persoană juridică (PJ)" : h.person_type === "PF" ? "Persoană fizică (PF)" : "Necompletat"],
    ["Rezidență fiscală", !h.tax_residency ? "Necompletată" : h.tax_residency.toUpperCase() === "MD" ? "Republica Moldova" : `${countryLabel(h.tax_residency)} (nerezident)`],
    ["Statut TVA", h.vat_status ? `${VAT_LABEL[h.vat_status]}${h.vat_status === "payer" ? (h.vat_deductible == null ? " · deductibilitate necompletată" : h.vat_deductible ? " · TVA deductibilă pentru Filmoteca" : " · TVA nedeductibilă pentru Filmoteca") : ""}` : "Necompletat — calcul nevalidat"],
  ];
  const showHolders = recovery ? (report.scope.is_holder || recovery.holders.length === 1) && recovery.holders.length > 0 : false;
  const settlements = recovery?.settlements ?? [];
  const sumOf = (key: "available" | "carried_over" | "pending_settlement") => settlements.reduce((t, st) => t + st[key], 0);
  /** One row per channel, from the calculation rows (a sale counted once). */
  const channelRows = (() => {
    if (!recovery) return [];
    const seen = new Set<string>();
    const map = new Map<string, { label: string; purchases: number; amount: number; bonus: number; fees: number; counted: number }>();
    recovery.rows.forEach((row) => {
      if (seen.has(row.transaction_id)) return;
      seen.add(row.transaction_id);
      const label = row.channel ?? "Nespecificat";
      const item = map.get(label) ?? { label, purchases: 0, amount: 0, bonus: 0, fees: 0, counted: 0 };
      item.purchases += 1; item.amount += row.price; item.bonus += row.bonus;
      item.fees += row.store_commission + row.fx_cost + row.other_deductions;
      item.counted += row.price - row.bonus - row.refund - (row.store_commission + row.fx_cost + row.other_deductions);
      map.set(label, item);
    });
    return [...map.values()].sort((a, b) => b.amount - a.amount);
  })();
  const filmMax = Math.max(1, ...report.by_film.map((f) => f.gross_amount));
  const costs = costTotals(report);
  const transactions = report.transactions.slice(0, PDF_TRANSACTION_LIMIT);

  const kpiRows = [
    [
      recovery
        ? kpi("Valoarea achizițiilor", m(s.gross_amount), recovery.waterfall.bonus + recovery.waterfall.refund > 0 ? "nu sunt bani încasați: include bonusuri și rambursări" : "prețul cumpărărilor, cu TVA")
        : kpi("Vânzări", m(s.gross_amount), "plătit de spectatori, cu TVA"),
      ...(recovery ? [kpi("Bani încasați efectiv", m(recovery.waterfall.monetary_net), `valoarea achizițiilor − bonusuri ${m(recovery.waterfall.bonus)} − rambursări ${m(recovery.waterfall.refund)}`, INK)] : []),
      kpi(
        "Cumpărări",
        n(s.purchases),
        `${s.buyers === 1 ? "de la un singur spectator" : `de la ${n(s.buyers)} spectatori`}${recovery ? ` · ${plural(s.films_sold, "film", "filme")}` : ""}${report.money_flow?.returned_count ? ` · ${plural(report.money_flow.returned_count, "returnată", "returnate")}` : ""}`,
      ),
      ...(recovery ? [] : [kpi("Filme vândute", n(s.films_sold), "titluri cu cel puțin o cumpărare")]),
    ],
    recovery ? [
      kpi(report.scope.is_holder ? "Remunerația ta fără TVA" : "Remunerația titularilor fără TVA", m(recovery.waterfall.remuneration), recovery.waterfall.invoice_vat > 0 ? `+ TVA factură ${m(recovery.waterfall.invoice_vat)} = total factură ${m(recovery.waterfall.invoice_total ?? recovery.waterfall.remuneration + recovery.waterfall.invoice_vat)}` : "după procentul din contract", INK),
      kpi("Total de achitat", m(recovery.waterfall.net), recovery.waterfall.withholding > 0 ? `după impozit reținut ${m(recovery.waterfall.withholding)}` : recovery.waterfall.invoice_vat > 0 ? "remunerație + TVA factură" : "fără impozit reținut", GREEN),
      settlements.length
        ? kpi("Disponibil pentru plată", m(sumOf("available")), `sold reportat după plățile executate ${m(sumOf("carried_over"))}`, GREEN)
        : kpi("Spectatori unici", n(recovery.waterfall.viewers), `din care ${n(recovery.waterfall.paying_viewers)} plătitori`, INK),
    ] : [
      kpi("De plătit titularilor", m(s.holder_net_amount), "după impozitul reținut", GREEN),
      report.scope.is_holder
        ? kpi("Impozit reținut", m(s.withholding_amount), "achitat la stat pentru tine", INK)
        : kpi("Rămâne platformei", m(s.platform_share_amount), "venitul Filmoteca.md", INK),
      report.top_ups
        ? kpi("Bani depuși în conturi", `${moneyFormat.format(report.top_ups.amount)} ${report.top_ups.currency}`, `${n(report.top_ups.count)} alimentări${report.top_ups.refunded_amount > 0 ? `, −${moneyFormat.format(report.top_ups.refunded_amount)} rambursat` : ''}`, INK)
        : kpi("TVA", m(report.money_flow?.vat_amount ?? s.vat_amount), "din banii încasați în Moldova", INK),
    ],
  ];

  const docDefinition: any = {
    pageSize: "A4",
    pageMargins: [40, 50, 40, 56],
    info: { title: `Raport financiar ${periodLabel(report)}`, author: "Filmoteca.md" },
    defaultStyle: { font: "Roboto", fontSize: 10, color: color(INK), lineHeight: 1.2 },
    styles: {
      section: { fontSize: 13, bold: true, color: color(INK), margin: [0, 18, 0, 4] },
      lead: { fontSize: 8.5, color: color(MUTED), margin: [0, 0, 0, 8] },
    },
    footer: (current: number, count: number) => ({
      stack: [
        { text: REPORT_ISSUER, fontSize: 7, color: color(MUTED) },
        {
          columns: [
            { text: `Generat la ${dateTimeFormat.format(generatedAt)} · Perioada raportată: ${shortDateFormat.format(day(report.period.from))} – ${shortDateFormat.format(day(report.period.to))}`, fontSize: 7, color: color(MUTED) },
            { text: `Pagina ${current} din ${count}`, fontSize: 7, color: color(MUTED), alignment: "right", width: 80 },
          ],
          margin: [0, 2, 0, 0],
        },
      ],
      margin: [40, 12, 40, 0],
    }),
    content: [
      {
        columns: [
          { text: [{ text: "FILMOTECA", bold: true, color: color(INK) }, { text: ".md", bold: true, color: color(BRAND) }], fontSize: 16, width: "auto" },
          { text: report.scope.is_holder ? "RAPORTUL FILMELOR TALE" : "RAPORT FINANCIAR", fontSize: 8.5, bold: true, color: color(BRAND), characterSpacing: 1, alignment: "right", margin: [0, 6, 0, 0] },
        ],
        margin: [0, 0, 0, 10],
      },
      { text: periodLabel(report), fontSize: 22, bold: true, margin: [0, 2, 0, 8] },
      {
        table: {
          widths: [110, "*"],
          body: [
            ["Monedă", cur === "MDL" ? "Lei moldovenești (MDL)" : cur],
            ["Generat de", report.generated_by ?? "—"],
          ].map(([k, v]) => [{ text: k, color: color(MUTED), fontSize: 9 }, { text: v, bold: true, fontSize: 9 }]),
        },
        layout: "noBorders",
      },
      { canvas: [{ type: "line", x1: 0, y1: 8, x2: 515, y2: 8, lineWidth: 1, lineColor: color(BRAND) }], margin: [0, 0, 0, 10] },
      ...(showHolders && recovery ? recovery.holders.map((h) => ({
        table: { widths: [110, "*"], body: holderInfo(h).map(([k, v]) => [{ text: k, color: color(MUTED), fontSize: 9 }, { text: v, bold: true, fontSize: 9, color: v.startsWith("Necompletat") ? color(AMBER) : color(INK) }]) },
        layout: "noBorders", margin: [0, 0, 0, 10],
      })) : []),

      {
        table: { widths: ["*", "*", "*"], body: kpiRows },
        layout: {
          hLineWidth: () => 0.5,
          vLineWidth: () => 0.5,
          hLineColor: () => color(LINE),
          vLineColor: () => color(LINE),
          fillColor: () => "#FCFCFD",
        },
      },

      ...(recovery ? [
        ...sectionTitle("Spectatori și achiziții", "Spectatorii sunt numărați după pseudonimul lor permanent; un spectator poate face mai multe achiziții."),
        {
          table: {
            widths: ["*", "*", "*", "*", "*"],
            body: [
              [headerCell("Spectatori unici"), headerCell("Spectatori plătitori unici"), headerCell("Achiziții totale"), headerCell("Achiziții rambursate"), headerCell("Plătite doar cu bonus")],
              [cell(n(recovery.waterfall.viewers)), cell(n(recovery.waterfall.paying_viewers)), cell(n(recovery.waterfall.purchases)), cell(n(recovery.waterfall.refunded_purchases)), cell(n(recovery.waterfall.bonus_only_purchases))],
            ],
          },
          layout: tableLayout,
        },
      ] : []),

      ...(showHolders && recovery ? recovery.holders.filter((h) => (h.fiscal_periods ?? []).length > 1).flatMap((h) => [
        ...sectionTitle(
          `Perioade fiscale${recovery.holders.length > 1 ? ` — ${h.name}` : ""}`,
          "În perioada raportată s-a schimbat statutul fiscal, procentul din contract sau un parametru legal. Fiecare perioadă se calculează cu datele în vigoare atunci; tranzacțiile nu se recalculează retroactiv.",
        ),
        {
          table: {
            headerRows: 1,
            widths: [78, "*", 48, 40, 36, 38, 56, 56],
            body: [
              [headerCell("Perioada", "left"), headerCell("Statut fiscal și contract", "left"), headerCell("TVA vânzări"), headerCell("TVA factură"), headerCell("Impozit"), headerCell("Achiziții"), headerCell("Remunerație fără TVA"), headerCell("De achitat")],
              ...(h.fiscal_periods ?? []).map((fp) => [
                cell(`${shortDateFormat.format(day(fp.from))} – ${shortDateFormat.format(day(fp.to))}`, "left"),
                cell([
                  fp.person_type ?? "Necompletat",
                  fp.vat_status ? VAT_LABEL[fp.vat_status] : "statut TVA necompletat",
                  fp.shares.map((sh) => `${sh.contract_code ?? ""} ${sh.film ?? ""} ${percentFormat.format(sh.share * 100).replace(/,0$/, "")}%`.trim()).join("; "),
                ].filter(Boolean).join(" · "), "left", { fontSize: 7 }),
                cell(pct(fp.domestic_vat_rate * 100)),
                cell(pct(fp.invoice_vat_rate * 100)),
                cell(pct(fp.withholding_rate * 100)),
                cell(n(fp.purchases)),
                cell(m(fp.remuneration)),
                cell(m(fp.net), "right", { bold: true }),
              ]),
            ],
          },
          layout: tableLayout,
        },
      ]) : []),

      ...sectionTitle("Pe scurt"),
      { ul: financeHighlights(report), fontSize: 9.5, margin: [0, 2, 0, 0], lineHeight: 1.35 },

      {
        stack: [
          ...sectionTitle(
            "De la vânzări la suma de achitat",
            recovery
              ? "Aceeași regulă pentru toți titularii: procentul din contract se aplică venitului net fără TVA; TVA din factura titularului se adaugă peste remunerație."
              : "Pas cu pas: ce se scade din prețul plătit de spectatori până la suma virată titularului.",
          ),
          {
            table: {
              widths: ["*", 110],
              body: [
                [headerCell("", "left"), headerCell("Suma")],
                ...flow.map((step) => {
                  const strong = step.kind !== "minus" && step.kind !== "plus" && step.kind !== "info";
                  const tone = step.kind === "result" ? color(GREEN) : step.kind === "minus" ? color(BRAND) : step.kind === "info" ? color(MUTED) : color(INK);
                  const fill = step.kind === "subtotal" || step.kind === "result" ? color(ZEBRA) : undefined;
                  return [
                    {
                      stack: [
                        { text: step.label, fontSize: step.kind === "result" ? 10 : 8.5, bold: strong },
                        { text: step.hint, fontSize: 7, color: color(MUTED) },
                      ],
                      fillColor: fill,
                    },
                    cell(signedMoney(step, cur), "right", {
                      margin: [0, 3, 0, 0],
                      bold: strong,
                      color: tone,
                      fontSize: step.kind === "result" ? 11 : 9,
                      fillColor: fill,
                    }),
                  ];
                }),
              ],
            },
            layout: tableLayout,
          },
        ],
        unbreakable: true,
      },

      ...(settlements.length === 0 ? [] : [{
        stack: [
          ...sectionTitle("Situația decontărilor", "Suma calculată nu este întotdeauna egală cu suma virată acum: se ține cont de soldul din lunile trecute, de plățile făcute, de banii încă neîncasați de la Apple și de pragul minim de plată. Soldul reportat scade doar după ce plata e executată efectiv."),
          {
            table: {
              headerRows: 1,
              widths: settlements.length === 1 ? ["*", 110] : ["*", 56, 56, 46, 50, 56, 50, 56],
              body: settlements.length === 1
                ? [
                    [headerCell("", "left"), headerCell("Suma")],
                    ...([
                      ["Sold reportat din perioadele precedente", settlements[0].previous_balance, false],
                      ["Suma de achitat aferentă perioadei", settlements[0].current_net, false],
                      ["Plăți efectuate în perioadă", -settlements[0].paid_in_month, false],
                      ["Total acumulat", settlements[0].total, true],
                      ["din care în curs de decontare (nedecontate încă de magazin)", -settlements[0].pending_settlement, false],
                      [`Prag minim de plată${settlements[0].contract_ended ? " (contract încetat — nu se aplică)" : ""}`, settlements[0].min_payout, false],
                      ["DISPONIBIL PENTRU PLATĂ", settlements[0].available, true],
                      ["Plăți executate pentru această lună", -(settlements[0].paid_for_month ?? 0), false],
                      ["Rest de plată", settlements[0].remaining_to_pay ?? settlements[0].available, true],
                      ["Sume reportate pentru perioadele următoare (după plățile executate)", settlements[0].carried_over, true],
                      ["Sold reportat după plata integrală a sumei disponibile", settlements[0].carried_over_after_payment ?? settlements[0].carried_over, false],
                    ] as Array<[string, number, boolean]>).map(([label, value, strong]) => [
                      { text: label, fontSize: 8.5, bold: strong },
                      cell(`${value < 0 ? "− " : ""}${m(Math.abs(value))}`, "right", { bold: strong, color: label.startsWith("DISPONIBIL") ? color(GREEN) : color(INK) }),
                    ]),
                  ]
                : [
                    [headerCell("Titular", "left"), headerCell("Sold precedent"), headerCell("De achitat perioadă"), headerCell("Plăți"), headerCell("În curs"), headerCell("Disponibil"), headerCell("Plătit pt. lună"), headerCell("Reportat")],
                    ...settlements.map((st) => [cell(st.holder.name, "left"), cell(m(st.previous_balance)), cell(m(st.current_net)), cell(m(st.paid_in_month)), cell(m(st.pending_settlement)), cell(m(st.available), "right", { bold: true, color: color(GREEN) }), cell(m(st.paid_for_month ?? 0)), cell(m(st.carried_over))]),
                  ],
            },
            layout: tableLayout,
          },
          ...(settlements.some((st) => st.unvalidated_sales > 0) ? [{ text: "Plata este blocată pentru titularii cu tranzacții nevalidate (date fiscale lipsă) până la completarea datelor.", fontSize: 7.5, color: color(AMBER), margin: [0, 4, 0, 0] }] : []),
          { text: "Raportul se transmite lunar, până la data de 8; plata se face până la data de 20 a lunii următoare, după primirea documentelor fiscale. Până la executarea plății, suma disponibilă rămâne în soldul reportat.", fontSize: 7, color: color(MUTED), margin: [0, 4, 0, 0] },
        ],
        unbreakable: true,
      }]),

      ...(recovery && recovery.adjustments.length > 0 ? [
        ...sectionTitle("Regularizări", "Corecții ale unor luni deja raportate (de exemplu o cumpărare returnată după închiderea lunii). Raportul lunii respective rămâne neschimbat."),
        {
          table: {
            headerRows: 1, widths: ["*", 60, "*", 70],
            body: [
              [headerCell("Film", "left"), headerCell("Luna corectată", "left"), headerCell("Motiv", "left"), headerCell("Suma netă")],
              ...recovery.adjustments.map((a) => [cell(a.film ?? "—", "left"), cell(a.original_month ? monthLabel(a.original_month) : "—", "left"), cell(a.reason ?? a.kind, "left"), cell(m(a.net), "right", { color: a.net < 0 ? color(BRAND) : color(INK) })]),
            ],
          },
          layout: tableLayout,
        },
      ] : []),

      ...(channelRows.length > 0 ? [{
        stack: [
          ...sectionTitle("Cum au plătit spectatorii", "Ce s-a plătit prin fiecare canal. Comisionul băncii (card, Apple Pay, Google Pay, MIA) îl plătește Filmoteca.md; comisionul App Store se scade la valoarea efectivă."),
          {
            table: {
              headerRows: 1,
              widths: ["*", 44, 66, 60, 66, 74],
              body: [
                [headerCell("Canal", "left"), headerCell("Cumpărări"), headerCell("Plătit"), headerCell("Bonus"), headerCell("Comision magazin"), headerCell("Contează*")],
                ...channelRows.map((row) => [
                  { text: row.label, fontSize: 8.5 }, cell(n(row.purchases)), cell(m(row.amount)),
                  cell(row.bonus > 0 ? `− ${m(row.bonus)}` : "—", "right", { color: color(row.bonus > 0 ? BRAND : MUTED) }),
                  cell(row.fees > 0 ? `− ${m(row.fees)}` : "—", "right", { color: color(row.fees > 0 ? BRAND : MUTED) }),
                  cell(m(row.counted), "right", { bold: true }),
                ]),
              ],
            },
            layout: tableLayout,
          },
          { text: "* Valoarea monetară netă după deducerile admise, înainte de TVA: bonusul nu e bani încasați, iar rambursările se scad.", fontSize: 7, color: color(MUTED), margin: [0, 4, 0, 0] },
        ],
        unbreakable: true,
      }] : []),

      ...(recovery || (report.by_channel ?? []).length === 0
        ? []
        : [
            {
              stack: [
                ...sectionTitle(
                  "Cum au plătit spectatorii",
                  "Ce s-a plătit prin fiecare canal și ce comision s-a dus la Apple sau la bancă. Comisionul băncii îl plătește Filmoteca.md.",
                ),
                {
                  table: {
                    headerRows: 1,
                    widths: ["*", 44, 66, 66, 66, 74],
                    body: [
                      [headerCell("Canal", "left"), headerCell("Cumpărări"), headerCell("Plătit"), headerCell("Comision Apple"), headerCell("Comision bancă"), headerCell("Contează*")],
                      ...(report.by_channel ?? []).map((channel) => [
                        { text: channel.label, fontSize: 8.5 },
                        cell(n(channel.purchases), "right"),
                        cell(m(channel.amount), "right"),
                        cell(channel.store_fees_amount > 0 ? `− ${m(channel.store_fees_amount)}` : "—", "right", channel.store_fees_amount > 0 ? { color: color(BRAND) } : { color: color(MUTED) }),
                        cell(channel.channel === "bonus" || channel.channel === "app_store" ? "—" : "0,00 (Filmoteca)", "right", { color: color(MUTED) }),
                        cell(channel.channel === "bonus" ? "nu se împarte" : m(channel.counted_amount), "right", channel.channel === "bonus" ? { color: color(MUTED) } : { bold: true }),
                      ]),
                    ],
                  },
                  layout: tableLayout,
                },
                {
                  text: "* Suma care intră în calcul înainte de TVA. Bonusul de bun venit nu e bani încasați, deci nu se împarte; o cumpărare poate fi plătită parțial cu bonus și parțial cu bani.",
                  fontSize: 7,
                  color: color(MUTED),
                  margin: [0, 4, 0, 0],
                },
              ],
              unbreakable: true,
            },
          ]),

      // Kept together so the heading never ends a page without its chart.
      { stack: [...sectionTitle(`Vânzări ${GRANULARITY_LABEL[granularity]}`, `Valoarea achizițiilor (prețul cu TVA, inclusiv partea plătită cu bonus) ${GRANULARITY_LABEL[granularity]}, în ${cur}. Nu este suma de plată: aceasta se calculează mai sus.`), ...salesChart()], unbreakable: true },

      ...sectionTitle("Vânzări pe filme", recovery ? "Ce a adus fiecare film și cât din asta revine titularilor. TVA factură se adaugă peste remunerație doar pentru titularii plătitori de TVA." : "Ce a adus fiecare film și cât din asta revine titularilor."),
      recovery ? (recovery.films.length === 0 ? empty() : {
        table: {
          headerRows: 1,
          widths: ["*", 34, 42, 52, 52, 52, 46, 40, 54],
          body: [
            [headerCell("Film", "left"), headerCell("Contract"), headerCell("Cumpărări"), headerCell("Achiziții"), headerCell("Baza"), headerCell("Remunerație fără TVA"), headerCell("TVA factură"), headerCell("Impozit"), headerCell("De achitat")],
            ...recovery.films.map((f) => [
              { stack: [
                { text: f.title ?? "Fără titlu", fontSize: 8.5, bold: true },
                { text: [f.holders.join(", ") || "Fără titular configurat", f.export_amount > 0 ? `RM ${m(f.domestic_amount)} · export ${m(f.export_amount)}` : null, f.bonus_amount + f.refund_amount > 0 ? `bonus și rambursări ${m(f.bonus_amount + f.refund_amount)}` : null, f.deductions_amount > 0 ? `deduceri ${m(f.deductions_amount)}` : null, f.unvalidated ? `${plural(f.unvalidated, "nevalidată", "nevalidate")}` : null, f.returned ? plural(f.returned, "returnată", "returnate") : null].filter(Boolean).join(" · "), fontSize: 6.5, color: color(f.unvalidated ? AMBER : MUTED) },
              ] },
              cell(f.share_percents.length ? f.share_percents.map((p) => `${percentFormat.format(p).replace(/,0$/, "")}%`).join(" / ") : "—", "right", { margin: [0, 3, 0, 0] }),
              cell(n(f.purchases), "right", { margin: [0, 3, 0, 0] }),
              cell(m(f.gross_amount), "right", { margin: [0, 3, 0, 0] }),
              cell(m(f.distribution_base_amount), "right", { margin: [0, 3, 0, 0] }),
              cell(m(f.remuneration_amount), "right", { margin: [0, 3, 0, 0] }),
              cell(f.invoice_vat_amount > 0 ? `+ ${m(f.invoice_vat_amount)}` : "—", "right", { margin: [0, 3, 0, 0], color: color(f.invoice_vat_amount > 0 ? INK : MUTED) }),
              cell(m(f.withholding_amount), "right", { margin: [0, 3, 0, 0] }),
              cell(m(f.net_amount), "right", { margin: [0, 3, 0, 0], bold: true, color: color(GREEN) }),
            ]),
            [totalCell("TOTAL", "left"), totalCell(""), totalCell(n(recovery.films.reduce((t, f) => t + f.purchases, 0))), totalCell(m(recovery.waterfall.price)), totalCell(m(recovery.waterfall.distribution_base)), totalCell(m(recovery.waterfall.remuneration)), totalCell(m(recovery.waterfall.invoice_vat)), totalCell(m(recovery.waterfall.withholding)), totalCell(m(recovery.waterfall.net))],
          ],
        },
        layout: tableLayout,
      }) : report.by_film.length === 0
        ? empty()
        : {
            table: {
              headerRows: 1,
              widths: ["*", 60, 42, 42, 62, 62, 62],
              body: [
                [headerCell("Film", "left"), headerCell(""), headerCell("Contract"), headerCell("Cumpărări"), headerCell("Vânzări"), headerCell("Titularilor"), headerCell("De plătit")],
                ...report.by_film.map((f) => [
                  {
                    stack: [
                      { text: f.title ?? "Fără titlu", fontSize: 8.5, bold: true },
                      {
                        text: `${f.holders.length ? f.holders.join(", ") : "Fără titular configurat"}${f.returned ? ` · ${plural(f.returned, "returnată", "returnate")}` : ""}`,
                        fontSize: 7,
                        color: color(f.holders.length ? MUTED : AMBER),
                      },
                    ],
                  },
                  { ...bar(f.gross_amount, filmMax, 55), margin: [4, 4, 0, 0] },
                  cell((f.share_percents ?? []).length ? (f.share_percents ?? []).map((p) => `${percentFormat.format(p).replace(/,0$/, "")}%`).join(" / ") : "—", "right", { margin: [0, 3, 0, 0] }),
                  cell(n(f.purchases), "right", { margin: [0, 3, 0, 0] }),
                  cell(m(f.gross_amount), "right", { margin: [0, 3, 0, 0] }),
                  cell(m(f.holder_gross_amount), "right", { margin: [0, 3, 0, 0] }),
                  cell(m(f.net_payable_amount), "right", { margin: [0, 3, 0, 0], bold: true, color: color(GREEN) }),
                ]),
                [totalCell("TOTAL", "left"), totalCell(""), totalCell(""), totalCell(n(s.purchases)), totalCell(m(s.gross_amount)), totalCell(m(s.holder_gross_amount)), totalCell(m(s.holder_net_amount))],
              ],
            },
            layout: tableLayout,
          },

      ...sectionTitle("Cât se datorează fiecărui titular", "Suma „De plătit” este cea care se virează titularului: remunerația fără TVA, plus TVA din factură (plătitori TVA), minus impozitul reținut, care se achită la stat în numele lui."),
      report.by_holder.length === 0
        ? empty("Nicio vânzare din această perioadă nu are titular configurat.")
        : {
            table: {
              headerRows: 1,
              widths: ["*", 42, 66, 56, 52, 66],
              body: [
                [headerCell("Titular", "left"), headerCell("Cumpărări"), headerCell("Remunerație fără TVA"), headerCell("TVA factură"), headerCell("Impozit"), headerCell("De plătit")],
                ...report.by_holder.map((h) => [
                  {
                    stack: [
                      { text: h.name ?? "—", fontSize: 8.5, bold: true },
                      { text: `${personLabel(h.person_type, h.is_vat_registered)} · ${h.films.join(", ")}`, fontSize: 7, color: color(MUTED) },
                    ],
                  },
                  cell(n(h.purchases), "right", { margin: [0, 3, 0, 0] }),
                  cell(m(h.gross_share_amount), "right", { margin: [0, 3, 0, 0] }),
                  cell(m(invoiceVatOf(h)), "right", { margin: [0, 3, 0, 0] }),
                  cell(m(h.withholding_amount), "right", { margin: [0, 3, 0, 0] }),
                  cell(m(h.net_payable_amount), "right", { margin: [0, 3, 0, 0], bold: true, color: color(GREEN) }),
                ]),
                [totalCell("TOTAL", "left"), totalCell(""), totalCell(m(s.holder_gross_amount)), totalCell(m(report.by_holder.reduce((t, h) => t + invoiceVatOf(h), 0))), totalCell(m(s.withholding_amount)), totalCell(m(s.holder_net_amount))],
              ],
            },
            layout: tableLayout,
          },

      { stack: [...sectionTitle("Unde se află spectatorii", recovery ? "Țara spectatorului nu decide singură regimul fiscal: o vânzare în afara Moldovei e export fără TVA doar dacă e validată astfel." : undefined), breakdownTable("Țara", report.countries, countryLabel)], unbreakable: true },

      { stack: [...sectionTitle("Închiriere sau cumpărare"), breakdownTable("Tip", report.durations, durationLabel)], unbreakable: true },

      { stack: [...sectionTitle("Calitatea video aleasă"), breakdownTable("Calitate", report.qualities, (value) => (value === "N/A" ? "Nespecificată" : value))], unbreakable: true },

      // What we pay the video provider: platform business, not shown to rights holders.
      ...(report.scope.is_holder
        ? []
        : [
          ...sectionTitle(
            "Costuri tehnice și vizionări",
            `Ce plătim furnizorului video pentru ${report.costs.months.map(monthLabel).join(", ")}. Sumele sunt în dolari (USD), pe luni întregi.`,
          ),
          report.costs.items.length === 0
            ? empty("Costurile pentru lunile din această perioadă nu au fost încă calculate.")
            : {
                table: {
                  headerRows: 1,
                  widths: ["*", 48, 48, 52, 52, 48, 55],
                  body: [
                    [headerCell("Film", "left"), headerCell("Vizionări"), headerCell("Ore"), headerCell("Stocare"), headerCell("Trafic"), headerCell("DRM"), headerCell("Total")],
                    ...report.costs.items.map((c) => [
                      { stack: [{ text: c.title, fontSize: 8.5 }, { text: `${monthLabel(c.month)}${c.quality ? ` · ${c.quality}` : ""}`, fontSize: 7, color: color(MUTED) }] },
                      cell(n(c.views)),
                      cell(moneyFormat.format(c.watch_hours).replace(/,00$/, "")),
                      cell(usd(c.storage_cost_usd)),
                      cell(usd(c.delivery_cost_usd)),
                      cell(usd(c.drm_cost_usd)),
                      cell(usd(c.storage_cost_usd + c.delivery_cost_usd + c.drm_cost_usd), "right", { bold: true }),
                    ]),
                    [totalCell("TOTAL", "left"), totalCell(n(costs.views)), totalCell(moneyFormat.format(costs.watch_hours)), totalCell(usd(costs.storage)), totalCell(usd(costs.delivery)), totalCell(usd(costs.drm)), totalCell(usd(costs.total))],
                  ],
                },
                layout: tableLayout,
              },
          ]),

      { text: "Lista vânzărilor", style: "section", pageBreak: "before" },
      {
        text:
          report.transactions.length > PDF_TRANSACTION_LIMIT
            ? `Cele mai recente ${PDF_TRANSACTION_LIMIT} din ${n(report.transactions.length)} vânzări. Lista completă este în raportul Excel. Fără date personale ale cumpărătorilor.`
            : "Toate vânzările din perioadă, de la cea mai recentă. Fără date personale ale cumpărătorilor.",
        style: "lead",
      },
      transactions.length === 0
        ? empty()
        : {
            table: {
              headerRows: 1,
              widths: [62, "*", 70, 55, 55, 60],
              body: [
                [headerCell("Data", "left"), headerCell("Film", "left"), headerCell("Țara", "left"), headerCell("Preț"), headerCell("TVA vânzare"), headerCell("Remunerație fără TVA")],
                ...transactions.map((t) => [
                  cell(t.purchased_at ? dateTimeFormat.format(new Date(t.purchased_at)) : "—", "left"),
                  { stack: [{ text: t.film ?? "—", fontSize: 8 }, { text: t.access_label ? `${t.access_type ?? ""} · ${t.access_label}`.replace(/^ · /, "") : [t.rental_hours ? `închiriere ${t.rental_hours} ${t.rental_hours === 1 ? "oră" : "ore"}` : t.rental_days ? `închiriere ${t.rental_days} ${t.rental_days === 1 ? "zi" : "zile"}` : null, t.quality].filter(Boolean).join(" · "), fontSize: 6.5, color: color(MUTED) }] },
                  cell(countryLabel(t.country_code), "left"),
                  cell(m(t.gross_amount)),
                  cell(m(t.vat_amount)),
                  t.returned
                    ? cell("Returnată", "right", { color: color(AMBER), bold: true })
                    : cell(t.calculation_status === "calculated" ? m(t.holder_share_amount) : statusLabel(t.calculation_status), "right", t.calculation_status === "calculated" ? {} : { color: color(AMBER) }),
                ]),
              ],
            },
            layout: tableLayout,
          },

      ...sectionTitle("Cum se citește raportul"),
      {
        table: {
          widths: [130, "*"],
          body: glossaryFor(report).map(([term, meaning]) => [{ text: term, bold: true, fontSize: 8.5 }, { text: meaning, fontSize: 8.5 }]),
        },
        layout: { ...tableLayout, fillColor: (rowIndex: number) => (rowIndex % 2 === 0 ? color(ZEBRA) : null) },
      },
    ],
  };

  return pdfMake.createPdf(docDefinition);
}
/* eslint-enable @typescript-eslint/no-explicit-any */
