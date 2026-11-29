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
  ["Vânzări (încasări)", "Totalul plătit de spectatori pentru filme în perioada aleasă, cu TVA inclus."],
  ["Cumpărări", "De câte ori a fost cumpărat sau închiriat un film. Un spectator poate face mai multe cumpărări."],
  ["Spectatori plătitori", "Câte persoane diferite au cumpărat cel puțin un film."],
  ["TVA", "Partea din preț care se datorează statului ca taxă pe valoarea adăugată. Se aplică vânzărilor din Moldova; vânzările în străinătate nu au TVA."],
  ["Venit fără TVA", "Vânzările minus TVA — banii care se împart între titulari și platformă."],
  ["Partea titularilor", "Suma cuvenită deținătorilor drepturilor de autor, după procentul din contract, înainte de impozitul reținut."],
  ["Impozit reținut", "Impozitul pe care platforma îl reține din partea titularilor persoane fizice și îl achită la stat în numele lor."],
  ["De plătit titularilor", "Suma care trebuie virată efectiv titularilor: partea lor minus impozitul reținut."],
  ["Partea platformei", "Ce rămâne la Filmoteca.md din venitul fără TVA după partea titularilor."],
  ["Rambursări", "Bani returnați spectatorilor pentru cumpărări anulate."],
  ["Bonus de bun venit", "Credit oferit gratuit de Filmoteca.md la înregistrare. Spectatorul îl poate folosi la cumpărări, dar nu sunt bani încasați, de aceea nu se împart."],
  ["Comision Apple (App Store)", "Comisionul efectiv reținut de Apple din cumpărările făcute cu credite cumpărate în aplicația iOS (până la decontarea Apple: estimat). Se scade înainte de împărțire, conform contractului."],
  ["Valoarea monetară netă", "Prețul achizițiilor minus bonusurile și rambursările: banii încasați efectiv (V = P − B − R)."],
  ["TVA colectată", "TVA inclusă în prețul vânzărilor livrate în Moldova (20/120 din preț); la export 0. Se afișează informativ."],
  ["TVA exclusă din baza de repartizare", "Pentru titularul plătitor de TVA cu TVA deductibilă pentru Filmoteca: 0. Pentru ceilalți titulari: egală cu TVA colectată."],
  ["Baza de repartizare", "Valoarea monetară netă minus deducerile admise și TVA exclusă. Se împarte între titular și Filmoteca după procentul din contract."],
  ["Remunerația titularului", "Baza de repartizare × procentul din contract. Pentru plătitorul de TVA include TVA din factura lui (nu se adaugă peste)."],
  ["Disponibil pentru plată", "Suma care se virează acum: sold precedent + suma netă a perioadei − plăți efectuate − sume în curs de decontare, dacă depășește pragul minim (1.000 MDL)."],
  ["Sold reportat", "Suma cuvenită care nu se plătește încă (sub prag sau nedecontată de intermediari) și se adaugă la luna următoare."],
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

type FlowStep = { label: string; value: number; hint: string; kind: "start" | "minus" | "subtotal" | "result" | "info" };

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
  steps.push({ label: "1. Valoarea totală a achizițiilor", value: w.price, hint: "prețul tuturor cumpărărilor, inclusiv partea plătită cu bonus", kind: "start" });
  steps.push({ label: "2. Bonusuri promoționale utilizate", value: -w.bonus, hint: "credit gratuit oferit de Filmoteca.md; nu sunt bani încasați", kind: "minus" });
  steps.push({ label: "3. Rambursări monetare", value: -w.refund, hint: "bani întorși spectatorilor pentru cumpărări anulate", kind: "minus" });
  steps.push({ label: "4. Valoarea monetară netă", value: w.monetary_net, hint: "banii încasați efectiv (V = P − B − R)", kind: "subtotal" });
  steps.push({ label: "5. Deduceri comerciale admise", value: -w.deductions, hint: w.deductions > 0 ? `comision App Store ${m(w.store_commission)} · conversie ${m(w.fx_cost)}${w.other_deductions > 0 ? ` · alte ${m(w.other_deductions)}` : ""}` : "comision App Store / Google Play și conversie; aici nu au fost", kind: "minus" });
  steps.push({ label: "   Comision bancă (card, Apple Pay, Google Pay, MIA)", value: 0, hint: "îl plătește Filmoteca.md; nu se scade din partea titularilor", kind: "info" });
  steps.push({ label: "6. TVA colectată din vânzări (informativ)", value: w.vat_collected, hint: "TVA datorată statului din vânzările în Moldova", kind: "info" });
  steps.push({ label: "7. TVA exclusă din baza de repartizare", value: -w.vat_excluded, hint: w.vat_excluded === 0 && w.vat_collected > 0 ? "0: titular plătitor de TVA, cu TVA deductibilă pentru Filmoteca" : "se scade pentru titularii neplătitori de TVA și persoanele fizice", kind: "minus" });
  steps.push({ label: "8. Baza de repartizare", value: w.distribution_base, hint: "se împarte între titular și Filmoteca după contract", kind: "subtotal" });
  steps.push({ label: holder ? "10. Remunerația ta (9. cota din contract)" : "10. Remunerația titularilor (9. cota din contract)", value: w.remuneration, hint: shares ? `procent din contract: ${shares}` : "baza × procentul din contract", kind: "subtotal" });
  if (w.invoice_vat > 0) steps.push({ label: "11.    din care TVA aferentă facturii titularului", value: w.invoice_vat, hint: "inclusă în remunerație; nu se adaugă peste ea", kind: "info" });
  steps.push({ label: "12. Impozit reținut la sursă", value: -w.withholding, hint: "12% pentru persoane fizice; achitat la stat în numele titularului", kind: "minus" });
  steps.push({ label: holder ? "13. Suma netă cuvenită ție" : "13. Suma netă cuvenită titularilor", value: w.net, hint: w.unvalidated > 0 ? `fără ${plural(w.unvalidated, "tranzacție nevalidată", "tranzacții nevalidate")} (date fiscale lipsă)` : "remunerația minus impozitul reținut", kind: "result" });
  if (w.adjustments_net !== 0) steps.push({ label: "Regularizări din lunile închise", value: w.adjustments_net, hint: "ex. cumpărări returnate după închiderea lunii", kind: "info" });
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
  return step.value < 0 ? `− ${text}` : text;
}

/** Plain sentences a reader can repeat in a meeting without interpreting tables. */
export function financeHighlights(report: Report): string[] {
  const s = report.summary;
  const cur = s.currency;
  const lines: string[] = [];

  if (s.purchases === 0) {
    lines.push(`În perioada ${periodLabel(report)} nu a fost vândut niciun film.`);
  } else {
    lines.push(
      `În perioada ${periodLabel(report)} spectatorii au cumpărat filme de ${n(s.purchases)} ${s.purchases === 1 ? "dată" : "ori"}, în total ${moneyFormat.format(s.gross_amount)} ${cur}, ${s.buyers === 1 ? "de la o singură persoană" : `de la ${n(s.buyers)} persoane diferite`}.`,
    );
    lines.push(`În medie, o cumpărare a costat ${moneyFormat.format(s.gross_amount / s.purchases)} ${cur}.`);

    const top = report.by_film[0];
    if (top && top.gross_amount > 0) {
      lines.push(
        `Cel mai vândut film: „${top.title ?? "Fără titlu"}” — ${plural(top.purchases, "cumpărare", "cumpărări")}, ${moneyFormat.format(top.gross_amount)} ${cur} (${pct(share(top.gross_amount, s.gross_amount))} din vânzări).`,
      );
    }

    if (s.gross_amount > 0) {
      const per100 = (value: number) => moneyFormat.format(share(value, s.gross_amount));
      lines.push(
        report.scope.is_holder
          ? `Din fiecare 100 ${cur} plătiți de spectatori pentru filmele tale, ${per100(s.holder_net_amount)} ${cur} îți revin după impozit. Diferența înseamnă TVA, bonusuri, comisionul Apple și partea platformei — pașii sunt în tabelul „De la vânzări la suma de plată”.`
          : `Din fiecare 100 ${cur} plătiți de spectatori: ${per100(s.vat_amount)} ${cur} sunt TVA, ${per100(s.holder_gross_amount)} ${cur} revin titularilor și ${per100(s.platform_share_amount)} ${cur} rămân platformei.`,
      );
    }

    if (s.holder_gross_amount > 0) {
      lines.push(
        `Titularilor li se datorează ${moneyFormat.format(s.holder_net_amount)} ${cur}` +
          (s.withholding_amount > 0 ? `, după ce platforma reține și achită la stat impozit de ${moneyFormat.format(s.withholding_amount)} ${cur}.` : "."),
      );
    }

    if (s.export_amount > 0) {
      lines.push(`${pct(share(s.export_amount, s.gross_amount))} din vânzări au venit din afara Moldovei (${moneyFormat.format(s.export_amount)} ${cur}, fără TVA).`);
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

  const w = report.recovery?.waterfall;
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

  /** Daily sales as a column chart; empty days stay visible as gaps. */
  const dailyChart = () => {
    const width = 515;
    const height = 110;
    const days = fillDays(report);
    const max = Math.max(1, ...days.map((d) => d.amount));
    const slot = width / Math.max(1, days.length);
    const barWidth = Math.max(1, slot * 0.7);
    const shapes: any[] = [{ type: "line", x1: 0, y1: height, x2: width, y2: height, lineWidth: 0.5, lineColor: color(LINE) }];
    days.forEach((d, i) => {
      const h = (d.amount / max) * (height - 4);
      if (h > 0) shapes.push({ type: "rect", x: i * slot + (slot - barWidth) / 2, y: height - h, w: barWidth, h, color: color(BRAND) });
    });
    return [
      { canvas: shapes },
      {
        columns: [
          { text: shortDateFormat.format(day(report.period.from)), fontSize: 7, color: color(MUTED) },
          { text: `maxim ${m(max)} într-o zi`, fontSize: 7, color: color(MUTED), alignment: "center" },
          { text: shortDateFormat.format(day(report.period.to)), fontSize: 7, color: color(MUTED), alignment: "right" },
        ],
        margin: [0, 3, 0, 0],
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
          [headerCell(firstColumn, "left"), headerCell(""), headerCell("Cumpărări"), headerCell("Vânzări"), headerCell("%")],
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
      kpi("Vânzări", m(s.gross_amount), "plătit de spectatori, cu TVA"),
      kpi(
        "Cumpărări",
        n(s.purchases),
        `${s.buyers === 1 ? "de la un singur spectator" : `de la ${n(s.buyers)} spectatori`}${report.money_flow?.returned_count ? ` · ${plural(report.money_flow.returned_count, "returnată", "returnate")}` : ""}`,
      ),
      kpi("Filme vândute", n(s.films_sold), "titluri cu cel puțin o cumpărare"),
    ],
    recovery ? [
      kpi(report.scope.is_holder ? "Remunerația ta" : "Remunerația titularilor", m(recovery.waterfall.remuneration), recovery.waterfall.invoice_vat > 0 ? `din care TVA factură ${m(recovery.waterfall.invoice_vat)}` : "după procentul din contract", INK),
      kpi("Suma netă cuvenită", m(recovery.waterfall.net), recovery.waterfall.withholding > 0 ? `după impozit reținut ${m(recovery.waterfall.withholding)}` : "fără impozit reținut", GREEN),
      settlements.length
        ? kpi("Disponibil pentru plată", m(sumOf("available")), `sold reportat ${m(sumOf("carried_over"))}`, GREEN)
        : kpi("Spectatori", n(recovery.waterfall.viewers), "persoane diferite", INK),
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
    pageMargins: [40, 50, 40, 50],
    info: { title: `Raport financiar ${periodLabel(report)}`, author: "Filmoteca.md" },
    defaultStyle: { font: "Roboto", fontSize: 10, color: color(INK), lineHeight: 1.2 },
    styles: {
      section: { fontSize: 13, bold: true, color: color(INK), margin: [0, 18, 0, 4] },
      lead: { fontSize: 8.5, color: color(MUTED), margin: [0, 0, 0, 8] },
    },
    footer: (current: number, count: number) => ({
      columns: [
        { text: `Filmoteca.md · Raport generat la ${dateFormat.format(new Date())}`, fontSize: 7.5, color: color(MUTED) },
        { text: `Pagina ${current} din ${count}`, fontSize: 7.5, color: color(MUTED), alignment: "right" },
      ],
      margin: [40, 18, 40, 0],
    }),
    content: [
      { text: report.scope.is_holder ? "RAPORTUL FILMELOR TALE" : "RAPORT FINANCIAR", fontSize: 8.5, bold: true, color: color(BRAND), characterSpacing: 1 },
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

      ...sectionTitle("Pe scurt"),
      { ul: financeHighlights(report), fontSize: 9.5, margin: [0, 2, 0, 0], lineHeight: 1.35 },

      {
        stack: [
          ...sectionTitle(
            "De la vânzări la suma de plată",
            "Pas cu pas: ce se scade din prețul plătit de spectatori până la suma virată titularului.",
          ),
          {
            table: {
              widths: ["*", 110],
              body: [
                [headerCell("", "left"), headerCell("Suma")],
                ...flow.map((step) => {
                  const strong = step.kind !== "minus" && step.kind !== "info";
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
          ...sectionTitle("Situația decontărilor", "Suma calculată nu este întotdeauna egală cu suma virată acum: se ține cont de soldul din lunile trecute, de plățile făcute, de banii încă neîncasați de la Apple și de pragul minim de plată."),
          {
            table: {
              headerRows: 1,
              widths: settlements.length === 1 ? ["*", 110] : ["*", 62, 62, 52, 58, 58, 62],
              body: settlements.length === 1
                ? [
                    [headerCell("", "left"), headerCell("Suma")],
                    ...([
                      ["Sold reportat din perioadele precedente", settlements[0].previous_balance, false],
                      ["Remunerația netă a perioadei", settlements[0].current_net, false],
                      ["Plăți efectuate în perioadă", -settlements[0].paid_in_month, false],
                      ["Total acumulat", settlements[0].total, true],
                      ["din care în curs de decontare (App Store)", -settlements[0].pending_settlement, false],
                      [`Prag minim de plată${settlements[0].contract_ended ? " (contract încetat — nu se aplică)" : ""}`, settlements[0].min_payout, false],
                      ["DISPONIBIL PENTRU PLATĂ", settlements[0].available, true],
                      ["Sold reportat în luna următoare", settlements[0].carried_over, false],
                    ] as Array<[string, number, boolean]>).map(([label, value, strong]) => [
                      { text: label, fontSize: 8.5, bold: strong },
                      cell(`${value < 0 ? "− " : ""}${m(Math.abs(value))}`, "right", { bold: strong, color: label.startsWith("DISPONIBIL") ? color(GREEN) : color(INK) }),
                    ]),
                  ]
                : [
                    [headerCell("Titular", "left"), headerCell("Sold precedent"), headerCell("Net perioadă"), headerCell("Plăți"), headerCell("În curs"), headerCell("Disponibil"), headerCell("Reportat")],
                    ...settlements.map((st) => [cell(st.holder.name, "left"), cell(m(st.previous_balance)), cell(m(st.current_net)), cell(m(st.paid_in_month)), cell(m(st.pending_settlement)), cell(m(st.available), "right", { bold: true, color: color(GREEN) }), cell(m(st.carried_over))]),
                  ],
            },
            layout: tableLayout,
          },
          ...(settlements.some((st) => st.unvalidated_sales > 0) ? [{ text: "Plata este blocată pentru titularii cu tranzacții nevalidate (date fiscale lipsă) până la completarea datelor.", fontSize: 7.5, color: color(AMBER), margin: [0, 4, 0, 0] }] : []),
          { text: "Raportul se transmite lunar, până la data de 8; plata se face până la data de 20 a lunii următoare, după primirea documentelor fiscale.", fontSize: 7, color: color(MUTED), margin: [0, 4, 0, 0] },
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
      { stack: [...sectionTitle("Vânzări pe zile"), ...dailyChart()], unbreakable: true },

      ...sectionTitle("Vânzări pe filme", "Ce a adus fiecare film și cât din asta revine titularilor."),
      recovery ? (recovery.films.length === 0 ? empty() : {
        table: {
          headerRows: 1,
          widths: ["*", 38, 34, 58, 58, 58, 52, 60],
          body: [
            [headerCell("Film", "left"), headerCell("Contract"), headerCell("Cumpărări"), headerCell("Vânzări"), headerCell("Baza"), headerCell("Remunerație"), headerCell("Impozit"), headerCell("Net")],
            ...recovery.films.map((f) => [
              { stack: [
                { text: f.title ?? "Fără titlu", fontSize: 8.5, bold: true },
                { text: [f.holders.join(", ") || "Fără titular configurat", f.export_amount > 0 ? `RM ${m(f.domestic_amount)} · export ${m(f.export_amount)}` : null, f.bonus_amount + f.refund_amount > 0 ? `bonus și rambursări ${m(f.bonus_amount + f.refund_amount)}` : null, f.deductions_amount > 0 ? `deduceri ${m(f.deductions_amount)}` : null, f.invoice_vat_amount > 0 ? `din care TVA factură ${m(f.invoice_vat_amount)}` : null, f.unvalidated ? `${plural(f.unvalidated, "nevalidată", "nevalidate")}` : null, f.returned ? plural(f.returned, "returnată", "returnate") : null].filter(Boolean).join(" · "), fontSize: 6.5, color: color(f.unvalidated ? AMBER : MUTED) },
              ] },
              cell(f.share_percents.length ? f.share_percents.map((p) => `${percentFormat.format(p).replace(/,0$/, "")}%`).join(" / ") : "—", "right", { margin: [0, 3, 0, 0] }),
              cell(n(f.purchases), "right", { margin: [0, 3, 0, 0] }),
              cell(m(f.gross_amount), "right", { margin: [0, 3, 0, 0] }),
              cell(m(f.distribution_base_amount), "right", { margin: [0, 3, 0, 0] }),
              cell(m(f.remuneration_amount), "right", { margin: [0, 3, 0, 0] }),
              cell(m(f.withholding_amount), "right", { margin: [0, 3, 0, 0] }),
              cell(m(f.net_amount), "right", { margin: [0, 3, 0, 0], bold: true, color: color(GREEN) }),
            ]),
            [totalCell("TOTAL", "left"), totalCell(""), totalCell(n(recovery.films.reduce((t, f) => t + f.purchases, 0))), totalCell(m(recovery.waterfall.price)), totalCell(m(recovery.waterfall.distribution_base)), totalCell(m(recovery.waterfall.remuneration)), totalCell(m(recovery.waterfall.withholding)), totalCell(m(recovery.waterfall.net))],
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

      ...sectionTitle("Cât se datorează fiecărui titular", "Suma „De plătit” este cea care se virează titularului; impozitul reținut se achită la stat în numele lui."),
      report.by_holder.length === 0
        ? empty("Nicio vânzare din această perioadă nu are titular configurat.")
        : {
            table: {
              headerRows: 1,
              widths: ["*", 42, 70, 62, 70],
              body: [
                [headerCell("Titular", "left"), headerCell("Cumpărări"), headerCell("Partea lui"), headerCell("Impozit"), headerCell("De plătit")],
                ...report.by_holder.map((h) => [
                  {
                    stack: [
                      { text: h.name ?? "—", fontSize: 8.5, bold: true },
                      { text: `${personLabel(h.person_type, h.is_vat_registered)} · ${h.films.join(", ")}`, fontSize: 7, color: color(MUTED) },
                    ],
                  },
                  cell(n(h.purchases), "right", { margin: [0, 3, 0, 0] }),
                  cell(m(h.gross_share_amount), "right", { margin: [0, 3, 0, 0] }),
                  cell(m(h.withholding_amount), "right", { margin: [0, 3, 0, 0] }),
                  cell(m(h.net_payable_amount), "right", { margin: [0, 3, 0, 0], bold: true, color: color(GREEN) }),
                ]),
                [totalCell("TOTAL", "left"), totalCell(""), totalCell(m(s.holder_gross_amount)), totalCell(m(s.withholding_amount)), totalCell(m(s.holder_net_amount))],
              ],
            },
            layout: tableLayout,
          },

      ...sectionTitle("Unde se află spectatorii"),
      breakdownTable("Țara", report.countries, countryLabel),

      ...sectionTitle("Închiriere sau cumpărare"),
      breakdownTable("Tip", report.durations, durationLabel),

      ...sectionTitle("Calitatea video aleasă"),
      breakdownTable("Calitate", report.qualities, (value) => (value === "N/A" ? "Nespecificată" : value)),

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
                [headerCell("Data", "left"), headerCell("Film", "left"), headerCell("Țara", "left"), headerCell("Vânzare"), headerCell("TVA"), headerCell("Titularilor")],
                ...transactions.map((t) => [
                  cell(t.purchased_at ? dateTimeFormat.format(new Date(t.purchased_at)) : "—", "left"),
                  { stack: [{ text: t.film ?? "—", fontSize: 8 }, { text: [t.offer, t.quality].filter(Boolean).join(" · "), fontSize: 6.5, color: color(MUTED) }] },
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
